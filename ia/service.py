"""API multi-boutique et webhook Messenger."""

import hashlib
import hmac
import json
import logging
import os
import re
import smtplib
import ssl
import sqlite3
import threading
import time
from contextlib import closing, contextmanager
from email.message import EmailMessage
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from assistant import Assistant, UpstreamError, normalise, reply_language, request_json


MAX_BODY = 2_000_000
IDENTIFIER = re.compile(r"[A-Za-z0-9_-]{1,100}")
SCHEMA = """
PRAGMA journal_mode=WAL;
CREATE TABLE IF NOT EXISTS knowledge (shop TEXT PRIMARY KEY, data TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS agents (shop TEXT PRIMARY KEY, name TEXT NOT NULL, instructions TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS shop_models (shop TEXT PRIMARY KEY, model TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS admin_settings (id INTEGER PRIMARY KEY CHECK(id=1), data TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS common_knowledge (id INTEGER PRIMARY KEY CHECK(id=1), data TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS handoff_topics (shop TEXT PRIMARY KEY, data TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS shop_alert_settings (shop TEXT PRIMARY KEY, data TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS messenger_pages (
    shop TEXT PRIMARY KEY, page_id TEXT NOT NULL UNIQUE, page_name TEXT NOT NULL, page_token TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS conversations (
    shop TEXT, channel TEXT, id TEXT, paused INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY(shop, channel, id)
);
CREATE TABLE IF NOT EXISTS messenger_admin_activity (
    shop TEXT, page_id TEXT, recipient TEXT, last_inbound REAL NOT NULL,
    PRIMARY KEY(shop, page_id, recipient)
);
CREATE TABLE IF NOT EXISTS messenger_admin_alerts (
    seq INTEGER PRIMARY KEY, shop TEXT, page_id TEXT, recipient TEXT,
    due REAL, attempts INTEGER NOT NULL DEFAULT 0, state TEXT NOT NULL DEFAULT 'pending'
);
CREATE TABLE IF NOT EXISTS handoff_alerts (
    seq INTEGER PRIMARY KEY, shop TEXT, conversation TEXT, page_id TEXT,
    due REAL, attempts INTEGER NOT NULL DEFAULT 0, state TEXT NOT NULL DEFAULT 'pending'
);
CREATE TABLE IF NOT EXISTS turns (
    seq INTEGER PRIMARY KEY, shop TEXT, channel TEXT, id TEXT, question TEXT, reply TEXT
);
CREATE INDEX IF NOT EXISTS turn_history ON turns(shop, channel, id, seq);
CREATE TABLE IF NOT EXISTS jobs (
    seq INTEGER PRIMARY KEY, shop TEXT, mid TEXT, sender TEXT, question TEXT,
    created REAL, due REAL, attempts INTEGER DEFAULT 0, state TEXT DEFAULT 'pending',
    reply TEXT, UNIQUE(shop, mid)
);
CREATE INDEX IF NOT EXISTS job_schedule ON jobs(state, due, seq);
CREATE INDEX IF NOT EXISTS job_conversation ON jobs(shop, sender, state, seq);
"""
ADMIN_FILES = {
    "/admin": ("index.html", "text/html"),
    "/admin/": ("index.html", "text/html"),
    "/admin/admin.css": ("admin.css", "text/css"),
    "/admin/admin.js": ("admin.js", "text/javascript"),
}
MESSENGER_WINDOW = 24 * 3600
HANDOFF = {
    "fr": "Je n’ai pas la réponse à votre demande. Je transmets la conversation à un responsable de la boutique.",
    "mg": "Tsy manana ny valiny aho. Ampitaiko amin’ny tompon’andraikitry ny fivarotana ny hafatrao.",
}
MANAGER_REPLY = {
    "fr": "Je transmets votre demande à un responsable de la boutique pour qu’il puisse vous répondre.",
    "mg": "Ampitaiko amin’ny tompon’andraikitry ny fivarotana ny fangatahanao mba hahafahany mamaly anao.",
}
PAUSED = {"reply": None, "language": None, "needs_human": True}


class Problem(Exception):
    def __init__(self, status, message):
        self.status = status
        self.message = message


def field(value, limit, optional=False):
    if optional and (value is None or value == ""):
        return ""
    if not isinstance(value, str) or not value.strip() or len(value) > limit:
        raise Problem(400, "Champ texte absent ou invalide")
    return value.strip()


def messenger_trigger(text):
    return " ".join(re.findall(r"[^\W_]+", normalise(text)))


DEFAULT_HANDOFF_TOPICS = (
    "Négociation du prix, remise, contre-offre",
    "Suivi, retard ou état d’une livraison en cours",
)
NEGOTIATION = re.compile(
    r"\b(?:negoci\w*|dernier prix|prix final|meilleur prix|trop cher|lafo loatra|"
    r"fihenam bidy|ahena(?:na)?(?: ve)?|rabais|ristourne|geste commercial|"
    r"(?:une|de la|faire|accorder|possible|avoir|veux|voudrais|souhaite|afaka) (?:.*? )?(?:remise|reduction)|"
    r"remise (?:possible|sv p|svp)|^remise$|baisser (?:le )?prix|"
    r"(?:je (?:vous )?(?:propose|donne|offre)|(?:vous )?(?:(?:me (?:le|la) )?(?:faites|laissez)|acceptez)|"
    r"je (?:le |la )?prends a) (?:a )?\d+|(?:\d+ ?(?:ar|mga)) (?:ca va|possible|mety))\b",
)
DELIVERY_STATUS = re.compile(
    r"\b(?:suivi (?:de |du |d |ma |mon )*(?:colis|livraison|commande)|"
    r"(?:colis|livraison|commande) (?:en retard|non recu|pas recu)|"
    r"(?:pas recu|toujours rien recu|livraison en retard|numero de suivi)|"
    r"(?:ou (?:en est|est|se trouve)|(?:statut|etat) (?:de|du)|"
    r"(?:quand|a quelle heure) (?:arrive|arrivera|est ce que .* arrive)|"
    r"(?:est il|est elle|a t il|a t elle) (?:expedie|expediee|livre|livree))"
    r"(?: .*?)?\b(?:colis|livraison|commande|livreur)\b|"
    r"(?:mon colis|ma livraison|ma commande|le livreur) .*?\b(?:arrive|arrivera|"
    r"expedie|expediee|livre|livree|en est|en retard)\b|"
    r"(?:aiza|rahoviana) (?:.*? )?(?:colis|commande|livraison|livreur)|"
    r"(?:colis|commande|livraison) .*?\b(?:tsy tonga|mbola tsy tonga))\b"
)


def needs_manager(question, topics):
    message = messenger_trigger(question)
    return bool(NEGOTIATION.search(message) or DELIVERY_STATUS.search(message)
                or any(" " + messenger_trigger(topic) + " " in " " + message + " " for topic in topics))


COMMON_FAQ_LIMIT = 500


def common_entries(entries, limit=COMMON_FAQ_LIMIT):
    """Valide des questions-réponses communes et refuse les doublons."""
    if not isinstance(entries, list) or len(entries) > limit:
        raise Problem(400, f"Prévoyez au maximum {limit} questions communes.")
    clean = {}
    for number, entry in enumerate(entries, 1):
        try:
            question = field(entry.get("question"), 200)
            answer = field(entry.get("answer"), 500)
        except (AttributeError, Problem):
            raise Problem(400, f"Vérifiez la question et la réponse de la ligne {number}.")
        key = messenger_trigger(question)
        if not key or key in clean:
            raise Problem(400, f"La question de la ligne {number} est vide ou en double.")
        clean[key] = {"question": question, "answer": answer}
    return clean


def catalog(payload):
    products = payload.get("products", [])
    faq = payload.get("faq", [])
    if not isinstance(products, list) or len(products) > 5000 or not isinstance(faq, list) or len(faq) > 300:
        raise Problem(400, "Catalogue ou FAQ invalide")
    clean = []
    seen = set()
    for row in products:
        if not isinstance(row, dict):
            raise Problem(400, "Produit invalide")
        sku = field(row.get("sku"), 80)
        currency = row.get("currency", "MGA")
        price = row.get("price")
        stock = row.get("stock")
        if (sku.casefold() in seen or not isinstance(currency, str) or not re.fullmatch(r"[A-Z]{3}", currency)
                or (price is not None and (type(price) not in (int, float) or not 0 <= price <= 10**12))
                or (stock is not None and (type(stock) is not int or not 0 <= stock <= 10**9))):
            raise Problem(400, "Référence, devise, prix ou stock invalide")
        seen.add(sku.casefold())
        clean.append({"sku": sku, "name": field(row.get("name"), 140),
                      "description": field(row.get("description"), 300, optional=True),
                      "currency": currency, "price": price, "stock": stock})
    entries = []
    used_triggers = set()
    for row in faq:
        if not isinstance(row, dict):
            raise Problem(400, "Entrée FAQ invalide")
        entry = {"question": field(row.get("question"), 200), "answer": field(row.get("answer"), 500)}
        triggers = row.get("messenger_triggers", [])
        if not isinstance(triggers, list) or len(triggers) > 12:
            raise Problem(400, "Prévoyez au maximum 12 déclencheurs par réponse Messenger.")
        if triggers:
            entry["language"] = row.get("language", "fr")
            if entry["language"] not in ("fr", "mg"):
                raise Problem(400, "Choisissez le français ou le malgache pour la réponse Messenger.")
            entry["messenger_triggers"] = []
            for item in triggers:
                text = field(item, 160)
                key = messenger_trigger(text)
                if not key or key in used_triggers:
                    raise Problem(400, "Un déclencheur Messenger est vide ou existe déjà.")
                used_triggers.add(key)
                entry["messenger_triggers"].append(text)
        entries.append(entry)
    return {"products": clean, "faq": entries}


class Service:
    def __init__(self, shops, db_path, assistant, secret="", verify_token="", graph_version="", meta_app_id="", smtp=None, admin_key=""):
        self.shops = shops
        self.db_path = db_path
        self.assistant = assistant
        self.secret = secret
        self.verify_token = verify_token
        self.graph_version = graph_version
        self.meta_app_id = meta_app_id
        self.smtp = smtp
        self.admin_key = admin_key
        self.webhook_ready = bool(secret and verify_token and re.fullmatch(r"v\d+\.\d+", graph_version))
        self.pages = {}
        self.page_lock = threading.Lock()
        self.locks = [threading.Lock() for _ in range(64)]
        self.inference = threading.BoundedSemaphore(1)
        if not shops:
            raise ValueError("Configurez au moins une boutique")
        keys = set()
        for shop_id, shop in shops.items():
            key = shop.get("api_key", "")
            if (not IDENTIFIER.fullmatch(shop_id) or len(key) < 32 or key.startswith("REMPLACER_")
                    or key in keys or key == admin_key or not shop.get("name")):
                raise ValueError("Vérifiez les identifiants, noms et clés distinctes des boutiques")
            keys.add(key)
            recipients = shop.get("handoff_emails", [])
            if (not isinstance(recipients, list) or len(recipients) > 10 or
                    any(not isinstance(email, str) or not re.fullmatch(r"[^@,<>\s]+@[^@,<>\s]+", email)
                        for email in recipients)):
                raise ValueError("Vérifiez les adresses de notification des responsables")
            admin_ids = shop.get("handoff_messenger_admins", [])
            if (not isinstance(admin_ids, list) or len(admin_ids) > 10 or
                    any(not isinstance(psid, str) or not re.fullmatch(r"[0-9]{1,30}", psid)
                        for psid in admin_ids)):
                raise ValueError("Vérifiez les identifiants Messenger des responsables")
            if shop.get("stock_api"):
                url = urlsplit(shop["stock_api"]["url"])
                if url.scheme not in {"http", "https"} or not url.hostname or url.username or url.password or url.query or url.fragment:
                    raise ValueError("URL de stock invalide")
            page = shop.get("messenger")
            if page:
                page_id = page["page_id"]
                if not re.fullmatch(r"[0-9]{1,30}", page_id) or page_id in self.pages or not page.get("page_token"):
                    raise ValueError("Configuration Messenger incomplète ou Page en double")
                self.pages[page_id] = shop_id
        with self.db() as db:
            db.executescript(SCHEMA)
            if "page_id" not in {row["name"] for row in db.execute("PRAGMA table_info(jobs)")}:
                db.execute("ALTER TABLE jobs ADD COLUMN page_id TEXT")
                for page_id, shop in self.pages.items():
                    db.execute("UPDATE jobs SET page_id=? WHERE shop=?", (page_id, shop))
            stored = db.execute("SELECT data FROM admin_settings WHERE id=1").fetchone()
            if stored:
                self.apply_settings(json.loads(stored["data"]))
            for page_id, shop in self.pages.items():
                page = self.shops[shop]["messenger"]
                if not db.execute("SELECT 1 FROM messenger_pages WHERE shop=?", (shop,)).fetchone():
                    db.execute("INSERT OR IGNORE INTO messenger_pages VALUES (?, ?, ?, ?)",
                               (shop, page_id, "", page["page_token"]))


    @contextmanager
    def db(self):
        with closing(sqlite3.connect(self.db_path, timeout=5)) as db, db:
            db.row_factory = sqlite3.Row
            yield db

    def authenticate(self, shop, header):
        conf = self.shops.get(shop)
        if conf is None or not hmac.compare_digest(header.encode(), ("Bearer " + conf["api_key"]).encode()):
            raise Problem(401, "Accès refusé")

    def lock(self, session):
        return self.locks[hash(session) % len(self.locks)]

    @staticmethod
    def agent(db, shop):
        row = db.execute("SELECT name, instructions FROM agents WHERE shop=?", (shop,)).fetchone()
        return dict(row) if row else None

    @staticmethod
    def model_for(db, shop):
        row = db.execute("SELECT model FROM shop_models WHERE shop=?", (shop,)).fetchone()
        return row["model"] if row else None

    @staticmethod
    def common_knowledge(db):
        row = db.execute("SELECT data FROM common_knowledge WHERE id=1").fetchone()
        return json.loads(row["data"]) if row else {"faq": []}

    def put_common_knowledge(self, data):
        entries = list(common_entries(data.get("faq") if isinstance(data, dict) else None).values())
        with self.db() as db:
            db.execute("INSERT OR REPLACE INTO common_knowledge VALUES (1, ?)", (json.dumps({"faq": entries}, ensure_ascii=False),))
        return {"faq": entries}

    def add_common_knowledge(self, entries):
        additions = common_entries(entries)
        if not additions:
            raise Problem(400, "Ajoutez au moins une question.")
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            current = {messenger_trigger(entry["question"]): entry for entry in self.common_knowledge(db)["faq"]}
            added = sum(1 for key in additions if key not in current)
            current.update(additions)
            if len(current) > COMMON_FAQ_LIMIT:
                raise Problem(400, f"Les connaissances communes sont limitées à {COMMON_FAQ_LIMIT} questions.")
            data = {"faq": list(current.values())}
            db.execute("INSERT OR REPLACE INTO common_knowledge VALUES (1, ?)", (json.dumps(data, ensure_ascii=False),))
        return {**data, "added": added, "updated": len(additions) - added}

    def answer(self, session, question):
        with self.inference:
            with self.db() as db:
                paused = db.execute("SELECT paused FROM conversations WHERE shop=? AND channel=? AND id=?", session).fetchone()
                if paused and paused["paused"]:
                    return dict(PAUSED)
                if needs_manager(question, self.handoff_topics(db, session[0])):
                    language = reply_language(question) or "fr"
                    return {"reply": MANAGER_REPLY[language], "language": language, "needs_human": True}
                source = db.execute("SELECT data FROM knowledge WHERE shop=?", session[:1]).fetchone()
                common = self.common_knowledge(db)["faq"]
                agent = self.agent(db, session[0])
                selected_model = self.model_for(db, session[0])
                rows = db.execute(
                    "SELECT question, reply FROM turns WHERE shop=? AND channel=? AND id=? ORDER BY seq DESC LIMIT 4",
                    session,
                ).fetchall()
            knowledge = json.loads(source["data"]) if source else {"products": [], "faq": []}
            if session[1] in ("messenger", "test"):
                trigger = messenger_trigger(question)
                for entry in knowledge["faq"]:
                    if any(messenger_trigger(text) == trigger for text in entry.get("messenger_triggers", [])):
                        return {"reply": entry["answer"], "language": entry["language"], "needs_human": False}
            if common:
                # La FAQ de la boutique l’emporte sur une question commune équivalente.
                own = {messenger_trigger(entry["question"]) for entry in knowledge["faq"]}
                knowledge = {**knowledge, "faq": knowledge["faq"] + [
                    entry for entry in common if messenger_trigger(entry["question"]) not in own]}
            history = []
            for row in reversed(rows):
                history.extend([{"role": "user", "content": row["question"]},
                                {"role": "assistant", "content": row["reply"]}])
            shop = {**self.shops[session[0]], "agent": agent, "model": selected_model}
            result = self.assistant.answer(shop, knowledge, history, question)
            if result["needs_human"]:
                result = {**result, "reply": HANDOFF[result["language"]]}
            return result

    def pause(self, db, session, page_id=None):
        inserted = db.execute(
            """INSERT INTO conversations VALUES (?, ?, ?, 1)
               ON CONFLICT(shop, channel, id) DO UPDATE SET paused=1 WHERE paused=0""", session,
        )
        if not inserted.rowcount or session[1] != "messenger" or not page_id:
            return
        alerts = self.alert_settings(db, session[0])
        if alerts["emails"]:
            db.execute("INSERT INTO handoff_alerts(shop, conversation, page_id, due) VALUES (?, ?, ?, ?)",
                       (session[0], session[2], page_id, time.time()))

        recipients = set(alerts["messenger_admins"])
        now = time.time()
        recent = db.execute("""SELECT recipient FROM messenger_admin_activity
                              WHERE shop=? AND page_id=? AND last_inbound>?""",
                            (session[0], page_id, now - MESSENGER_WINDOW))
        db.executemany("INSERT INTO messenger_admin_alerts(shop, page_id, recipient, due) VALUES (?, ?, ?, ?)",
                       [(session[0], page_id, row["recipient"], now)
                        for row in recent if row["recipient"] in recipients and row["recipient"] != session[2]])

    def record(self, db, session, question, result, page_id=None):
        if result["reply"]:
            db.execute("INSERT INTO turns(shop, channel, id, question, reply) VALUES (?, ?, ?, ?, ?)",
                       (*session, question, result["reply"]))
        if result["needs_human"]:
            self.pause(db, session, page_id)

    @staticmethod
    def handoff_topics(db, shop):
        row = db.execute("SELECT data FROM handoff_topics WHERE shop=?", (shop,)).fetchone()
        return json.loads(row["data"]) if row else []

    def put_handoff_topics(self, shop, topics):
        if not isinstance(topics, list) or len(topics) > 40:
            raise Problem(400, "Ajoutez au maximum 40 sujets par boutique.")
        clean = {}
        for topic in topics:
            value = field(topic, 100)
            key = messenger_trigger(value)
            if not key:
                raise Problem(400, "Chaque sujet doit contenir au moins un mot.")
            clean.setdefault(key, value)
        with self.db() as db:
            db.execute("INSERT OR REPLACE INTO handoff_topics VALUES (?, ?)", (shop, json.dumps(list(clean.values()))))
        return list(clean.values())

    def memorize(self, shop, entries):
        if not isinstance(entries, list) or not 1 <= len(entries) <= 50:
            raise Problem(400, "Ajoutez entre 1 et 50 questions et réponses.")
        clean = {}
        for number, entry in enumerate(entries, 1):
            try:
                question = field(entry.get("question"), 200)
                answer = field(entry.get("answer"), 500)
            except (AttributeError, Problem):
                raise Problem(400, f"Vérifiez la question et la réponse de la ligne {number}.")
            key = messenger_trigger(question)
            if not key or key in clean:
                raise Problem(400, f"La question de la ligne {number} est vide ou en double.")
            clean[key] = (question, answer)
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            row = db.execute("SELECT data FROM knowledge WHERE shop=?", (shop,)).fetchone()
            knowledge = json.loads(row["data"]) if row else {"products": [], "faq": []}
            existing = {}
            for entry in knowledge["faq"]:
                existing.setdefault(messenger_trigger(entry["question"]), entry)
            updates = []
            for key, (question, answer) in clean.items():
                entry = existing.get(key)
                previous = entry["question"] if entry else None
                if entry:
                    entry.update(question=question, answer=answer)
                else:
                    entry = {"question": question, "answer": answer}
                    knowledge["faq"].append(entry)
                updates.append({"entry": entry, "previous_question": previous})
            if len(knowledge["faq"]) > 300:
                raise Problem(400, "La FAQ peut contenir 300 questions au maximum.")
            knowledge = catalog(knowledge)
            db.execute("INSERT OR REPLACE INTO knowledge VALUES (?, ?)", (shop, json.dumps(knowledge, ensure_ascii=False)))
        return {"knowledge": knowledge, "updates": updates}

    def page_for(self, db, shop):
        row = db.execute("SELECT * FROM messenger_pages WHERE shop=?", (shop,)).fetchone()
        return dict(row) if row and row["page_token"] else None

    def alert_settings(self, db, shop):
        row = db.execute("SELECT data FROM shop_alert_settings WHERE shop=?", (shop,)).fetchone()
        conf = self.shops.get(shop, {})
        return json.loads(row["data"]) if row else {
            "emails": conf.get("handoff_emails", []), "messenger_admins": conf.get("handoff_messenger_admins", []),
        }

    def put_alert_settings(self, shop, data):
        clean = {}
        for key, pattern in (("emails", r"[^@,<>\s]+@[^@,<>\s]+"), ("messenger_admins", r"[0-9]{1,30}")):
            values = data.get(key, [])
            if (not isinstance(values, list) or len(values) > 10 or
                    any(not isinstance(value, str) or len(value) > 254 or not re.fullmatch(pattern, value)
                        for value in values)):
                raise Problem(400, "Vérifiez les e-mails et les identifiants Messenger (maximum 10 par canal).")
            clean[key] = list(dict.fromkeys(values))
        with self.db() as db:
            db.execute("INSERT OR REPLACE INTO shop_alert_settings VALUES (?, ?)", (shop, json.dumps(clean)))
        return clean

    def apply_settings(self, data):
        self.meta_app_id = data["app_id"]
        self.secret = data["app_secret"]
        self.verify_token = data["verify_token"]
        self.graph_version = data["graph_version"]
        self.webhook_ready = bool(self.secret and self.verify_token and self.graph_version)
        self.smtp = data["smtp"]

    def settings(self):
        smtp = self.smtp or {}
        return {"app_id": self.meta_app_id, "graph_version": self.graph_version,
                "app_secret_set": bool(self.secret), "verify_token_set": bool(self.verify_token),
                "smtp_host": smtp.get("host", ""), "smtp_port": smtp.get("port", 587),
                "smtp_from": smtp.get("sender", ""), "smtp_username": smtp.get("username", ""),
                "smtp_password_set": bool(smtp.get("password"))}

    def put_settings(self, data):
        app_id = field(data.get("app_id"), 30, optional=True)
        graph = field(data.get("graph_version"), 12, optional=True)
        host = field(data.get("smtp_host"), 253, optional=True)
        sender = field(data.get("smtp_from"), 254, optional=True)
        username = field(data.get("smtp_username"), 254, optional=True)
        port = data.get("smtp_port", 587)
        with self.page_lock:
            secret = field(data.get("app_secret"), 512, optional=True) or self.secret
            token = field(data.get("verify_token"), 512, optional=True) or self.verify_token
            if app_id or graph:
                if not re.fullmatch(r"[0-9]{1,30}", app_id) or not re.fullmatch(r"v\d+\.\d+", graph) or not secret or not token:
                    raise Problem(400, "Renseignez les quatre paramètres Meta.")
            else:
                secret = token = ""
            smtp = None
            if host:
                if (not re.fullmatch(r"[A-Za-z0-9.:-]+", host) or not re.fullmatch(r"[^@,<>\s]+@[^@,<>\s]+", sender)
                        or type(port) is not int or not 1 <= port <= 65535):
                    raise Problem(400, "Vérifiez le serveur SMTP, le port et l’adresse d’envoi.")
                password = field(data.get("smtp_password"), 2048, optional=True)
                if not password and username == (self.smtp or {}).get("username"):
                    password = self.smtp.get("password", "")
                smtp = {"host": host, "port": port, "sender": sender, "username": username, "password": password}
            settings = {"app_id": app_id, "app_secret": secret, "verify_token": token, "graph_version": graph, "smtp": smtp}
            with self.db() as db:
                db.execute("INSERT OR REPLACE INTO admin_settings VALUES (1, ?)", (json.dumps(settings),))
            self.apply_settings(settings)
        return self.settings()

    def messenger_status(self, shop):
        with self.db() as db:
            page = self.page_for(db, shop)
            alerts = self.alert_settings(db, shop)
        return {
            "ready": self.webhook_ready and bool(re.fullmatch(r"[0-9]{1,30}", self.meta_app_id)),
            "messenger_admin_alerts": bool(page and self.webhook_ready and alerts["messenger_admins"]),
            "admin_alerts": bool(self.smtp and alerts["emails"]),
            "page": {"id": page["page_id"], "name": page.get("page_name", "")} if page else None,
        }

    def configure_messenger(self, shop, data):
        if not self.messenger_status(shop)["ready"]:
            raise Problem(409, "L’application Meta doit d’abord être configurée sur le serveur.")
        page_id = field(data.get("page_id"), 30)
        token = field(data.get("page_token"), 2048)
        if not re.fullmatch(r"[0-9]{1,30}", page_id) or not token.isascii() or any(char.isspace() for char in token):
            raise Problem(400, "Identifiant de Page ou jeton invalide.")
        base = "https://graph.facebook.com/" + self.graph_version
        identity = request_json(base + "/me?fields=id,name", token=token)
        if not isinstance(identity, dict) or identity.get("id") != page_id:
            raise Problem(400, "Ce jeton ne correspond pas à cette Page Facebook.")
        subscribed = request_json(base + "/" + page_id + "/subscribed_apps", token=token)
        subscriptions = subscribed.get("data", []) if isinstance(subscribed, dict) else []
        subscriptions = subscriptions if isinstance(subscriptions, list) else []
        if not any(item.get("id") == self.meta_app_id and "messages" in (item.get("subscribed_fields") or [])
                   for item in subscriptions if isinstance(item, dict)):
            raise Problem(409, "Abonnez cette Page au champ messages dans l’application Meta.")
        name = identity.get("name")
        name = name[:180] if isinstance(name, str) else ""
        with self.page_lock, self.db() as db:
            owner = db.execute("SELECT shop FROM messenger_pages WHERE page_id=?", (page_id,)).fetchone()
            if owner and owner["shop"] != shop:
                raise Problem(409, "Cette Page est déjà liée à une boutique.")
            db.execute("INSERT OR REPLACE INTO messenger_pages VALUES (?, ?, ?, ?)", (shop, page_id, name, token))
            db.execute("UPDATE jobs SET state='disabled' WHERE shop=? AND state='pending' AND page_id IS NOT ?",
                       (shop, page_id))
        return self.messenger_status(shop)

    def disconnect_messenger(self, shop):
        with self.page_lock, self.db() as db:
            db.execute("UPDATE messenger_pages SET page_id=?, page_name='', page_token='' WHERE shop=?",
                       ("detached:" + shop, shop))
            db.execute("UPDATE jobs SET state='disabled' WHERE shop=? AND state='pending'", (shop,))
        return self.messenger_status(shop)

    def webhook(self, raw, signature):
        if not self.webhook_ready:
            raise Problem(404, "Messenger désactivé")
        expected = "sha256=" + hmac.new(self.secret.encode(), raw, hashlib.sha256).hexdigest()
        if not hmac.compare_digest(expected.encode(), signature.encode()):
            raise Problem(403, "Signature invalide")
        payload = parse_json(raw)
        if payload.get("object") != "page":
            return
        now = time.time()
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            for entry in payload.get("entry", []):
                page_id = entry.get("id")
                link = db.execute("SELECT shop FROM messenger_pages WHERE page_id=? AND page_token<>''", (page_id,)).fetchone()
                if not link or link["shop"] not in self.shops:
                    continue
                shop = link["shop"]
                admins = self.alert_settings(db, shop)["messenger_admins"]
                for event in entry.get("messaging", []):
                    message = event.get("message", {})
                    sender = event.get("sender", {}).get("id", "")
                    mid, question = message.get("mid"), message.get("text")
                    if (message.get("is_echo") or event.get("recipient", {}).get("id") != entry["id"]
                            or not isinstance(sender, str) or not IDENTIFIER.fullmatch(sender)
                            or not isinstance(mid, str) or not 0 < len(mid) <= 300
                            or not isinstance(question, str) or not question.strip()):
                        continue
                    timestamp = event.get("timestamp")
                    if type(timestamp) not in (int, float) or not 0 < timestamp <= (now + 300) * 1000:
                        continue
                    if sender in admins:
                        db.execute("""INSERT INTO messenger_admin_activity VALUES (?, ?, ?, ?)
                            ON CONFLICT(shop, page_id, recipient) DO UPDATE
                            SET last_inbound=MAX(last_inbound, excluded.last_inbound)""",
                                   (shop, page_id, sender, min(now, timestamp / 1000)))
                    db.execute("""INSERT OR IGNORE INTO jobs(shop, mid, sender, question, created, due, page_id)
                                  VALUES (?, ?, ?, ?, ?, ?, ?)""", (shop, mid, sender, question[:1200], timestamp / 1000, now, page_id))

    def process_one(self):
        now = time.time()
        with self.db() as db:
            job = db.execute("""SELECT * FROM jobs j WHERE state='pending' AND due<=?
                AND NOT EXISTS (SELECT 1 FROM jobs older WHERE older.shop=j.shop AND older.sender=j.sender
                                AND older.state='pending' AND older.seq<j.seq)
                ORDER BY seq LIMIT 1""", (now,)).fetchone()
        if job is None:
            return False
        session = (job["shop"], "messenger", job["sender"])
        with self.db() as db:
            page = self.page_for(db, job["shop"]) if job["shop"] in self.shops else None
        if not page or page["page_id"] != job["page_id"]:
            self.finish(job["seq"], "disabled")
            return True
        try:
            if now - job["created"] >= MESSENGER_WINDOW:
                self.finish(job["seq"], "expired")
                return True
            if job["reply"] is None:
                with self.lock(session):
                    result = self.answer(session, job["question"])
                    with self.page_lock, self.db() as db:
                        state = db.execute("SELECT state FROM jobs WHERE seq=?", (job["seq"],)).fetchone()
                        if state["state"] != "pending":
                            return True
                        self.record(db, session, job["question"], result, job["page_id"])
                        db.execute("UPDATE jobs SET reply=? WHERE seq=?", (result["reply"] or "", job["seq"]))
                    reply = result["reply"]
            else:
                reply = job["reply"]
            if time.time() - job["created"] >= MESSENGER_WINDOW:
                self.finish(job["seq"], "expired")
                return True
            if reply:
                with self.page_lock, self.db() as db:
                    page = self.page_for(db, job["shop"])
                    state = db.execute("SELECT state FROM jobs WHERE seq=?", (job["seq"],)).fetchone()
                    if not page or page["page_id"] != job["page_id"] or state["state"] != "pending":
                        self.finish(job["seq"], "disabled")
                        return True
                    self.send_messenger_text(page, job["sender"], reply)
            self.finish(job["seq"], "done")
        except UpstreamError:
            attempts = job["attempts"] + 1
            with self.db() as db:
                updated = db.execute("UPDATE jobs SET attempts=?, due=?, state=? WHERE seq=? AND state='pending'",
                                     (attempts, time.time() + 15 * 2**attempts, "failed" if attempts >= 4 else "pending", job["seq"]))
                if attempts >= 4 and updated.rowcount:
                    self.pause(db, session, job["page_id"])
            logging.warning("Traitement Messenger différé ou en échec (tâche %s)", job["seq"])
        return True

    def finish(self, seq, state):
        with self.db() as db:
            db.execute("UPDATE jobs SET state=? WHERE seq=?", (state, seq))

    def send_messenger_text(self, page, recipient, text, messaging_type="RESPONSE"):
        return request_json(
            f"https://graph.facebook.com/{self.graph_version}/{page['page_id']}/messages",
            token=page["page_token"],
            data={"recipient": {"id": recipient}, "messaging_type": messaging_type, "message": {"text": text}},
        )

    def send_admin_alert(self, alert, recipients):
        message = EmailMessage()
        smtp = self.smtp
        if not smtp:
            raise smtplib.SMTPException("SMTP désactivé")
        message["From"] = smtp["sender"]
        message["To"] = "undisclosed-recipients:;"
        message["Subject"] = "Messenger · Une conversation demande votre intervention"
        message.set_content(
            f"Boutique : {alert['shop']}\nPage : {alert['page_id']}\n"
            f"Conversation : {alert['conversation']}\n\n"
            "Ouvrez la boîte de réception Messenger de la Page dans Meta Business Suite "
            "et reprenez la conversation.\nhttps://business.facebook.com/latest/inbox\n"
        )
        with smtplib.SMTP(smtp["host"], smtp["port"], timeout=10) as server:
            server.starttls(context=ssl.create_default_context())
            if smtp["username"]:
                server.login(smtp["username"], smtp["password"])
            refused = server.send_message(message, to_addrs=recipients)
            if refused:
                raise smtplib.SMTPRecipientsRefused(refused)

    def process_alert(self):
        with self.db() as db:
            alert = db.execute("""SELECT * FROM handoff_alerts WHERE state='pending' AND due<=?
                                 ORDER BY seq LIMIT 1""", (time.time(),)).fetchone()
        if alert is None:
            return False
        with self.db() as db:
            recipients = list(dict.fromkeys(self.alert_settings(db, alert["shop"])["emails"]))
        attempts = alert["attempts"]
        state = "cancelled"
        if recipients:
            try:
                self.send_admin_alert(alert, recipients)
                state = "sent"
            except (OSError, smtplib.SMTPException):
                attempts += 1
                state = "failed" if attempts >= 5 else "pending"
                logging.warning("Alerte administrateur différée ou en échec (alerte %s)", alert["seq"])
        with self.db() as db:
            db.execute("UPDATE handoff_alerts SET state=?, attempts=?, due=? WHERE seq=?",
                       (state, attempts, time.time() + 30 * 2**attempts, alert["seq"]))
        return True

    def process_messenger_alert(self):
        now = time.time()
        with self.page_lock, self.db() as db:
            alert = db.execute("""SELECT a.*, activity.last_inbound FROM messenger_admin_alerts a
                LEFT JOIN messenger_admin_activity activity USING(shop, page_id, recipient)
                WHERE a.state='pending' AND a.due<=? ORDER BY a.seq LIMIT 1""", (now,)).fetchone()
            if alert is None:
                return False
            shop = self.shops.get(alert["shop"])
            page = self.page_for(db, alert["shop"]) if shop else None
            state, attempts = "cancelled", alert["attempts"]
            if (page and page["page_id"] == alert["page_id"]
                    and alert["recipient"] in self.alert_settings(db, alert["shop"])["messenger_admins"]
                    and alert["last_inbound"] and now - alert["last_inbound"] < MESSENGER_WINDOW):
                try:
                    self.send_messenger_text(
                        page, alert["recipient"],
                        "Une conversation client attend votre intervention dans la boîte "
                        "Messenger de la Page. https://business.facebook.com/latest/inbox",
                        messaging_type="UPDATE",
                    )
                    state = "sent"
                except UpstreamError:
                    attempts += 1
                    state = "failed" if attempts >= 5 else "pending"
                    logging.warning("Alerte Messenger différée ou en échec (alerte %s)", alert["seq"])
            db.execute("UPDATE messenger_admin_alerts SET state=?, attempts=?, due=? WHERE seq=?",
                       (state, attempts, now + 30 * 2**attempts, alert["seq"]))
        return True

    def run_alert_worker(self):
        while True:
            try:
                email_work = self.process_alert() if self.smtp else False
                messenger_work = self.process_messenger_alert() if self.webhook_ready else False
                if email_work or messenger_work:
                    continue
            except sqlite3.Error:
                logging.exception("File des alertes administrateur indisponible")
            time.sleep(1)

    def run_worker(self):
        while True:
            try:
                if self.webhook_ready and self.process_one():
                    continue
            except sqlite3.Error:
                logging.exception("File Messenger indisponible")
            time.sleep(1)


def parse_json(raw):
    try:
        data = json.loads(raw)
    except (ValueError, UnicodeError) as error:
        raise Problem(400, "JSON invalide") from error
    if not isinstance(data, dict):
        raise Problem(400, "Un objet JSON est attendu")
    return data


class Handler(BaseHTTPRequestHandler):
    def setup(self):
        super().setup()
        self.connection.settimeout(15)

    def log_message(self, *_args):
        # La chaîne de requête du webhook contient le jeton de vérification.
        pass

    def body(self):
        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError as error:
            raise Problem(400, "Taille invalide") from error
        if not 0 < length <= MAX_BODY:
            raise Problem(413, "Taille de requête invalide")
        return self.rfile.read(length)

    def dispatch(self):
        route = urlsplit(self.path)
        app = self.server.app
        if self.command == "GET" and route.path in ADMIN_FILES:
            filename, mime = ADMIN_FILES[route.path]
            asset = Path(__file__).with_name("web") / filename
            return 200, (mime, asset.read_bytes())
        if self.command == "GET" and route.path == "/health":
            return 200, {"status": "ok"}
        if route.path in ("/webhooks/messenger", "/webhook/"):
            if not app.webhook_ready:
                raise Problem(404, "Messenger désactivé")
            if self.command == "GET":
                params = parse_qs(route.query)
                token = params.get("hub.verify_token", [""])[0]
                challenge = params.get("hub.challenge", [""])[0]
                if (params.get("hub.mode") != ["subscribe"] or not re.fullmatch(r"\d{1,50}", challenge)
                        or not hmac.compare_digest(token.encode(), app.verify_token.encode())):
                    raise Problem(403, "Vérification refusée")
                return 200, challenge
            if self.command == "POST":
                app.webhook(self.body(), self.headers.get("X-Hub-Signature-256", ""))
                return 200, {"received": True}
        if route.path in ("/v1/admin/settings", "/v1/admin/knowledge", "/v1/admin/training"):
            header = self.headers.get("Authorization", "")
            if len(app.admin_key) < 32 or not hmac.compare_digest(header.encode(), ("Bearer " + app.admin_key).encode()):
                raise Problem(401, "Accès plateforme refusé.")
            if route.path == "/v1/admin/knowledge" and self.command == "GET":
                with app.db() as db:
                    return 200, app.common_knowledge(db)
            if route.path == "/v1/admin/knowledge" and self.command == "PUT":
                return 200, app.put_common_knowledge(parse_json(self.body()))
            if route.path == "/v1/admin/training" and self.command == "POST":
                return 200, app.add_common_knowledge(parse_json(self.body()).get("entries"))
            if route.path == "/v1/admin/settings" and self.command == "GET":
                return 200, app.settings()
            if route.path == "/v1/admin/settings" and self.command == "PUT":
                return 200, app.put_settings(parse_json(self.body()))
            raise Problem(405, "Méthode indisponible")
        match = re.fullmatch(r"/v1/shops/([A-Za-z0-9_-]{1,100})/(agent|knowledge|chat|test-chat|handoffs|resume|models|info|messenger|alert-settings|corrections|training|handoff-topics)", route.path)
        if not match:
            raise Problem(404, "Route inconnue")
        shop, action = match.groups()
        app.authenticate(shop, self.headers.get("Authorization", ""))
        if action == "info" and self.command == "GET":
            with app.db() as db:
                common = len(app.common_knowledge(db)["faq"])
            return 200, {"name": app.shops[shop]["name"], "messenger": bool(app.messenger_status(shop)["page"]),
                         "common_faq": common}
        if action == "handoff-topics" and self.command == "GET":
            with app.db() as db:
                return 200, {"defaults": DEFAULT_HANDOFF_TOPICS, "topics": app.handoff_topics(db, shop)}
        if action == "handoff-topics" and self.command == "PUT":
            topics = app.put_handoff_topics(shop, parse_json(self.body()).get("topics"))
            return 200, {"defaults": DEFAULT_HANDOFF_TOPICS, "topics": topics}
        if action == "alert-settings" and self.command == "GET":
            with app.db() as db:
                return 200, app.alert_settings(db, shop)
        if action == "alert-settings" and self.command == "PUT":
            return 200, app.put_alert_settings(shop, parse_json(self.body()))
        if action == "messenger":
            if self.command == "GET":
                return 200, app.messenger_status(shop)
            if self.command == "PUT":
                try:
                    return 200, app.configure_messenger(shop, parse_json(self.body()))
                except UpstreamError as error:
                    raise Problem(502, "Meta n’a pas pu vérifier la Page. Vérifiez le jeton et les autorisations.") from error
            if self.command == "DELETE":
                return 200, app.disconnect_messenger(shop)
        if action == "models" and self.command == "GET":
            with app.db() as db:
                selected = app.model_for(db, shop)
            return 200, {"models": app.assistant.models(), "default": app.assistant.model, "selected": selected}
        if action == "models" and self.command == "PUT":
            selected = parse_json(self.body()).get("model")
            if selected is not None and field(selected, 180) not in app.assistant.models():
                raise Problem(400, "Ce modèle n’est pas installé dans Ollama")
            with app.db() as db:
                if selected is None:
                    db.execute("DELETE FROM shop_models WHERE shop=?", (shop,))
                else:
                    db.execute("INSERT OR REPLACE INTO shop_models VALUES (?, ?)", (shop, selected.strip()))
            return 200, {"selected": selected.strip() if selected else None}
        if action == "agent" and self.command == "DELETE":
            with app.db() as db:
                db.execute("DELETE FROM agents WHERE shop=?", (shop,))
            return 200, {"agent": None}
        if action == "agent" and self.command == "GET":
            with app.db() as db:
                return 200, {"agent": app.agent(db, shop)}
        if action == "agent" and self.command == "PUT":
            data = parse_json(self.body())
            name = field(data.get("name"), 80)
            instructions = field(data.get("instructions"), 1200, optional=True)
            with app.db() as db:
                db.execute("INSERT OR REPLACE INTO agents VALUES (?, ?, ?)", (shop, name, instructions))
            return 200, {"agent": {"name": name, "instructions": instructions}}
        if action == "knowledge" and self.command == "GET":
            with app.db() as db:
                row = db.execute("SELECT data FROM knowledge WHERE shop=?", (shop,)).fetchone()
            return 200, json.loads(row["data"]) if row else {"products": [], "faq": []}
        if action == "knowledge" and self.command == "PUT":
            data = catalog(parse_json(self.body()))
            with app.db() as db:
                db.execute("INSERT OR REPLACE INTO knowledge VALUES (?, ?)", (shop, json.dumps(data, ensure_ascii=False)))
            return 200, {"products": len(data["products"]), "faq": len(data["faq"])}
        if action in {"corrections", "training"} and self.command == "POST":
            data = parse_json(self.body())
            result = app.memorize(shop, [data] if action == "corrections" else data.get("entries"))
            if action == "corrections":
                return 200, {"knowledge": result["knowledge"], **result["updates"][0]}
            return 200, result
        if action == "handoffs" and self.command == "GET":
            with app.db() as db:
                rows = db.execute("""SELECT c.channel, c.id, COALESCE(
                    (SELECT t.question FROM turns t WHERE t.shop=c.shop AND t.channel=c.channel AND t.id=c.id
                     ORDER BY t.seq DESC LIMIT 1),
                    (SELECT j.question FROM jobs j WHERE c.channel='messenger' AND j.shop=c.shop AND j.sender=c.id
                     AND j.state='failed' ORDER BY j.seq DESC LIMIT 1)
                    ) AS question FROM conversations c WHERE c.shop=? AND c.channel!='test' AND c.paused=1 LIMIT 200""", (shop,))
                return 200, {"conversations": [dict(row) for row in rows]}
        if self.command == "POST" and action in {"chat", "test-chat", "resume"}:
            data = parse_json(self.body())
            conversation = field(data.get("conversation_id"), 100)
            if not IDENTIFIER.fullmatch(conversation):
                raise Problem(400, "Identifiant de conversation invalide")
            channel = data.get("channel", "api") if action == "resume" else "api"
            if channel not in ("api", "messenger"):
                raise Problem(400, "Canal inconnu")
            session = (shop, "test" if action == "test-chat" else channel, conversation)
            if action == "resume":
                with app.lock(session), app.db() as db:
                    db.execute("DELETE FROM conversations WHERE shop=? AND channel=? AND id=?", session)
                return 200, {"resumed": True}
            question = field(data.get("message"), 1200)
            with app.lock(session):
                result = app.answer(session, question)
                with app.db() as db:
                    app.record(db, session, question, result)
            return 200, result
        raise Problem(405, "Méthode indisponible")

    def handle_request(self):
        try:
            status, payload = self.dispatch()
        except Problem as error:
            status, payload = error.status, {"error": error.message}
        except UpstreamError:
            status, payload = 503, {"error": "Assistant temporairement indisponible"}
        except (AttributeError, TypeError, ValueError):
            status, payload = 400, {"error": "Requête invalide"}
        except TimeoutError:
            status, payload = 408, {"error": "Délai de lecture dépassé"}
        except Exception:
            logging.exception("Erreur interne")
            status, payload = 500, {"error": "Erreur interne"}
        if isinstance(payload, tuple):
            content_type, body = payload
        elif isinstance(payload, str):
            content_type, body = "text/plain", payload.encode()
        else:
            content_type, body = "application/json", json.dumps(payload, ensure_ascii=False).encode()
        self.send_response(status)
        self.send_header("Content-Type", content_type + "; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.send_header("X-Content-Type-Options", "nosniff")
        self.send_header("Content-Security-Policy", "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'")
        self.end_headers()
        self.wfile.write(body)

    do_GET = do_POST = do_PUT = do_DELETE = handle_request


def main():
    with open(os.environ.get("SHOP_CONFIG", "shops.local.json"), encoding="utf-8") as file:
        shops = json.load(file)
    db_path = os.environ.get("DB_PATH", "data/assistant.sqlite3")
    os.makedirs(os.path.dirname(db_path) or ".", exist_ok=True)
    smtp_host = os.environ.get("SMTP_HOST", "")
    smtp_sender = os.environ.get("SMTP_FROM", "")
    smtp = None
    if smtp_host:
        if not re.fullmatch(r"[^@,<>\s]+@[^@,<>\s]+", smtp_sender):
            raise ValueError("SMTP_FROM doit contenir une adresse e-mail valide")
        smtp = {"host": smtp_host, "port": int(os.environ.get("SMTP_PORT", "587")), "sender": smtp_sender,
                "username": os.environ.get("SMTP_USERNAME", ""), "password": os.environ.get("SMTP_PASSWORD", "")}
    app = Service(shops, db_path, Assistant(os.environ.get("OLLAMA_URL", "http://127.0.0.1:11434"),
                                            os.environ.get("OLLAMA_MODEL", "qwen3:4b"),
                                            os.environ.get("OLLAMA_EMBEDDING_MODEL", "bge-m3")),
                  os.environ.get("META_APP_SECRET", ""), os.environ.get("META_VERIFY_TOKEN", ""),
                  os.environ.get("META_GRAPH_VERSION", ""), os.environ.get("META_APP_ID", ""), smtp, os.environ.get("IA_ADMIN_KEY", ""))
    with ThreadingHTTPServer((os.environ.get("HOST", "127.0.0.1"), int(os.environ.get("PORT", "8090"))), Handler) as server:
        server.app = app
        threading.Thread(target=app.run_worker, daemon=True).start()
        threading.Thread(target=app.run_alert_worker, daemon=True).start()
        logging.warning("Assistant à l’écoute sur %s:%s", *server.server_address)
        server.serve_forever()


if __name__ == "__main__":
    main()
