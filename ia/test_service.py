"""Vérifications locales avec un transport Ollama et Meta simulé."""

import hashlib
import hmac
import json
import tempfile
import time
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

from assistant import Assistant, UpstreamError, live_stock, local_url
from service import Handler, Problem, Service, catalog


class ServiceTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.engine = Assistant("http://localhost:11434", "qwen3:4b")
        self.service = Service({
            "a": {"name": "Raphia", "api_key": "a" * 32,
                  "messenger": {"page_id": "123", "page_token": "secret-page"}},
            "b": {"name": "Librairie", "api_key": "b" * 32},
        }, str(Path(directory.name) / "test.sqlite"), self.engine, "meta-secret", "verify", "v99.0")
        with self.service.db() as db:
            data = catalog({"products": [{"sku": "RA-1", "name": "Kitapo", "price": 35000, "stock": 4}]})
            db.execute("INSERT INTO knowledge VALUES (?, ?)", ("a", json.dumps(data)))

    @patch("assistant.request_json")
    def test_shop_and_history_are_isolated(self, transport):
        text = {"reply": "Misy ny kitapo.", "language": "mg", "needs_human": False}
        transport.return_value = {"message": {"content": json.dumps(text)}}
        session = ("a", "api", "same")
        first = self.service.answer(session, "Misy kitapo ve?")
        self.assertEqual(first, text)
        self.assertEqual(transport.call_args.kwargs["data"]["format"]["properties"]["language"]["enum"], ["mg"])
        self.assertIn("RA-1", transport.call_args.kwargs["data"]["messages"][0]["content"])
        with self.service.db() as db:
            self.service.record(db, session, "historique-confidentiel", first)
        self.service.answer(("b", "api", "same"), "Bonjour")
        messages = transport.call_args.kwargs["data"]["messages"]
        self.assertNotIn("RA-1", json.dumps(messages))
        self.assertNotIn("historique-confidentiel", json.dumps(messages))
        with self.assertRaises(Problem):
            self.service.authenticate("a", "Bearer " + "b" * 32)
        with self.assertRaises(ValueError):
            local_url("https://example.com")

    @patch("service.request_json")
    @patch("assistant.request_json")
    def test_signed_webhook_deduplicates_and_pauses(self, ollama, meta):
        self.service.shops["a"]["handoff_emails"] = ["responsable@example.com"]
        ollama.return_value = {"message": {"content": json.dumps({
            "reply": "Je passe la main à l’équipe.", "language": "fr", "needs_human": True,
        })}}
        event = {"sender": {"id": "321"}, "recipient": {"id": "123"}, "timestamp": int(time.time() * 1000),
                 "message": {"mid": "one", "text": "Je veux un remboursement"}}
        packet = json.dumps({"object": "page", "entry": [{"id": "123", "messaging": [event]}]}).encode()
        signature = "sha256=" + hmac.new(b"meta-secret", packet, hashlib.sha256).hexdigest()
        with self.assertRaises(Problem):
            self.service.webhook(packet, "sha256=invalid")
        self.service.webhook(packet, signature)
        self.service.webhook(packet, signature)
        self.assertTrue(self.service.process_one())
        self.assertFalse(self.service.process_one())
        self.assertEqual(meta.call_count, 1)
        self.assertEqual(meta.call_args.kwargs["data"]["recipient"], {"id": "321"})
        self.assertIn("responsable", meta.call_args.kwargs["data"]["message"]["text"])
        with patch.object(self.service, "send_admin_alert") as notify:
            self.assertTrue(self.service.process_alert())
            self.assertFalse(self.service.process_alert())
            self.assertEqual(notify.call_args.args[1], ["responsable@example.com"])
            self.assertEqual(notify.call_args.args[0]["page_id"], "123")
        self.assertIsNone(self.service.answer(("a", "messenger", "321"), "Merci")["reply"])
        self.assertEqual(ollama.call_count, 1)

    @patch("assistant.request_json")
    def test_messenger_quick_reply_matches_whole_normalized_message(self, transport):
        data = catalog({"faq": [{"question": "Livrez-vous ?", "answer": "Retrait en magasin.",
                                 "language": "fr", "messenger_triggers": ["Livraison"]}]})
        with self.service.db() as db:
            db.execute("UPDATE knowledge SET data=? WHERE shop='a'", (json.dumps(data),))
        result = self.service.answer(("a", "test", "test"), "  LIVRAISÓN ? ")
        self.assertEqual(result["reply"], "Retrait en magasin.")
        transport.assert_not_called()
        entry = data["faq"][0]
        with self.assertRaises(Problem):
            catalog({"faq": [entry, {**entry, "messenger_triggers": ["livraison !"]}]})

    def test_correction_updates_faq_without_replacing_products_or_resuming(self):
        def dispatch(path, method, key="a", data=None):
            request = SimpleNamespace(path=path, command=method,
                                      headers={"Authorization": "Bearer " + key * 32},
                                      server=SimpleNamespace(app=self.service),
                                      body=lambda: json.dumps(data).encode())
            return Handler.dispatch(request)

        route = "/v1/shops/a/corrections"
        data = {"question": "Quand retirer mon achat ?", "answer": "En semaine."}
        with self.service.db() as db:
            self.service.record(db, ("a", "messenger", "42"), "Quand est-ce que je peux venir ?",
                                {"reply": "Je transmets.", "needs_human": True})
        with self.assertRaises(Problem):
            dispatch(route, "POST", key="b", data=data)
        _, result = dispatch(route, "POST", data=data)
        self.assertEqual(result["knowledge"]["products"][0]["sku"], "RA-1")
        updated = {"question": "Quand retirer mon achat!", "answer": "Du lundi au samedi."}
        _, result = dispatch(route, "POST", data=updated)
        self.assertEqual(result["knowledge"]["faq"], [updated])
        _, result = dispatch("/v1/shops/a/handoffs", "GET")
        self.assertEqual(result["conversations"], [{
            "channel": "messenger", "id": "42", "question": "Quand est-ce que je peux venir ?",
        }])

    @patch("assistant.request_json")
    def test_manager_topics_apply_before_faq_and_are_shop_scoped(self, transport):
        self.service.put_handoff_topics("a", ["Facture entreprise", "FACTURE entreprise !"])
        with self.service.db() as db:
            data = catalog({"faq": [{"question": "Suivi ?", "answer": "Fausse réponse",
                                    "messenger_triggers": ["Où en est ma livraison ?"]}]})
            db.execute("UPDATE knowledge SET data=? WHERE shop='a'", (json.dumps(data),))
        for shop in ("a", "b"):
            for channel in ("messenger", "api", "test"):
                for question in ("Où en est ma livraison ?", "Dernier prix ?", "Vous acceptez 20 000 Ar ?",
                                 "Je peux avoir une réduction ?", "Aiza ilay colis ?"):
                    self.assertTrue(self.service.answer((shop, channel, "id"), question)["needs_human"])
        self.assertTrue(self.service.answer(("a", "test", "id"), "Je veux une facture entreprise.")["needs_human"])
        transport.assert_not_called()
        transport.return_value = {"message": {"content": '{"reply":"Réponse","language":"fr","needs_human":false}'}}
        for question in ("Quel est le prix ?", "Vous livrez à Tana ?", "Je veux une facture entreprise."):
            self.assertFalse(self.service.answer(("b", "api", "id"), question)["needs_human"])

    def test_training_batch_validates_and_preserves_existing_knowledge(self):
        self.service.memorize("a", [{"question": "Livraison ?", "answer": "En magasin."}])
        request = SimpleNamespace(path="/v1/shops/a/training", command="POST",
                                  headers={"Authorization": "Bearer " + "a" * 32},
                                  server=SimpleNamespace(app=self.service))
        entries = [{"question": "Livraison !", "answer": "Retrait en magasin."},
                   {"question": "Aiza no alaina ny entana ?", "answer": "Ao amin’ny fivarotana."}]
        request.body = lambda: json.dumps({"entries": [*entries, entries[0]]}).encode()
        with self.assertRaises(Problem):
            Handler.dispatch(request)
        with self.service.db() as db:
            row = db.execute("SELECT data FROM knowledge WHERE shop='a'").fetchone()
            self.assertEqual(json.loads(row["data"])["faq"][0]["answer"], "En magasin.")
        request.body = lambda: json.dumps({"entries": entries}).encode()
        status, data = Handler.dispatch(request)
        self.assertEqual(status, 200)
        self.assertEqual(data["knowledge"]["faq"], entries)
        self.assertEqual(data["knowledge"]["products"][0]["sku"], "RA-1")
        self.assertEqual(data["updates"][0]["previous_question"], "Livraison ?")

    def test_platform_secrets_and_shop_alert_settings(self):
        self.service.admin_key = "x" * 32
        request = SimpleNamespace(path="/v1/admin/settings", command="PUT",
                                 headers={"Authorization": "Bearer " + "a" * 32},
                                 server=SimpleNamespace(app=self.service))
        with self.assertRaises(Problem):
            Handler.dispatch(request)
        request.headers["Authorization"] = "Bearer " + self.service.admin_key
        request.body = lambda: json.dumps({"app_id": "456", "graph_version": "v99.0",
            "app_secret": "secret-meta", "verify_token": "secret-verify",
            "smtp_host": "mail.example.com", "smtp_from": "from@example.com",
            "smtp_username": "user", "smtp_password": "secret-smtp"}).encode()
        status, settings = Handler.dispatch(request)
        self.assertEqual(status, 200)
        self.assertNotIn("secret-", json.dumps(settings))
        self.assertTrue(settings["smtp_password_set"])
        self.assertTrue(self.service.messenger_status("a")["ready"])
        self.service.put_alert_settings("a", {"emails": ["owner@example.com"], "messenger_admins": ["1234"]})
        with self.service.db() as db:
            self.assertEqual(self.service.alert_settings(db, "a")["emails"], ["owner@example.com"])
            self.assertEqual(self.service.alert_settings(db, "b")["emails"], [])

    @patch("assistant.request_json")
    def test_common_knowledge_is_admin_only_shared_and_overridden_by_shop(self, transport):
        self.service.admin_key = "x" * 32
        request = SimpleNamespace(path="/v1/admin/training", command="POST",
                                  headers={"Authorization": "Bearer " + "a" * 32},
                                  server=SimpleNamespace(app=self.service))
        entries = [{"question": "Paiement ?", "answer": "MVola ou espèces."},
                   {"question": "Livraison en province ?", "answer": "Par transporteur."}]
        request.body = lambda: json.dumps({"entries": entries}).encode()
        with self.assertRaises(Problem):
            Handler.dispatch(request)
        request.headers["Authorization"] = "Bearer " + "x" * 32
        status, data = Handler.dispatch(request)
        self.assertEqual((status, data["added"], data["updated"]), (200, 2, 0))
        request.body = lambda: json.dumps({"entries": [entries[0], entries[0]]}).encode()
        with self.assertRaises(Problem):
            Handler.dispatch(request)
        request.body = lambda: json.dumps({"entries": [{"question": "PAIEMENT !", "answer": "MVola uniquement."}]}).encode()
        status, data = Handler.dispatch(request)
        self.assertEqual((len(data["faq"]), data["added"], data["updated"]), (2, 0, 1))
        self.service.memorize("a", [{"question": "Livraison en province", "answer": "Seulement Tamatave."}])
        transport.return_value = {"message": {"content": '{"reply":"Oui","language":"fr","needs_human":false}'}}
        self.service.answer(("a", "api", "c"), "Comment payer ?")
        prompt = transport.call_args.kwargs["data"]["messages"][0]["content"]
        self.assertIn("MVola uniquement.", prompt)
        self.assertNotIn("Par transporteur.", prompt)
        self.service.answer(("b", "api", "c"), "Livrez-vous en province ?")
        self.assertIn("Par transporteur.", transport.call_args.kwargs["data"]["messages"][0]["content"])
        with self.service.db() as db:
            stored = json.loads(db.execute("SELECT data FROM knowledge WHERE shop='a'").fetchone()["data"])
        self.assertEqual(len(stored["faq"]), 1)
        request.path, request.command = "/v1/admin/knowledge", "PUT"
        request.body = lambda: json.dumps({"faq": []}).encode()
        self.assertEqual(Handler.dispatch(request), (200, {"faq": []}))
        info = SimpleNamespace(path="/v1/shops/b/info", command="GET",
                               headers={"Authorization": "Bearer " + "b" * 32},
                               server=SimpleNamespace(app=self.service))
        self.assertEqual(Handler.dispatch(info)[1]["common_faq"], 0)

    @patch("service.request_json")
    def test_messenger_alert_uses_only_recent_configured_admins(self, meta):
        self.service.shops["a"]["handoff_messenger_admins"] = ["321", "654"]
        with self.service.db() as db:
            now = time.time()
            db.executemany("INSERT INTO messenger_admin_activity VALUES (?, ?, ?, ?)", [
                ("a", "123", "321", now),
                ("a", "123", "654", now - 90000),
                ("a", "123", "999", now),
            ])
            self.service.pause(db, ("a", "messenger", "789"), "123")
            self.service.pause(db, ("a", "messenger", "789"), "123")
        self.assertTrue(self.service.process_messenger_alert())
        self.assertFalse(self.service.process_messenger_alert())
        data = meta.call_args.kwargs["data"]
        self.assertEqual(data["recipient"], {"id": "321"})
        self.assertEqual(data["messaging_type"], "UPDATE")
        self.assertNotIn("789", data["message"]["text"])

    @patch("service.request_json")
    def test_page_link_verifies_meta_and_routes_only_to_owner(self, meta):
        self.service.meta_app_id = "456"
        identity = {"id": "555", "name": "Page démo"}
        subscriptions = {"data": [{"id": "456", "subscribed_fields": ["messages"]}]}
        payload = {"page_id": "555", "page_token": "secret-token"}

        meta.side_effect = [identity, {"data": [{"id": "999", "subscribed_fields": ["messages"]}]}]
        with self.assertRaises(Problem):
            self.service.configure_messenger("b", payload)
        self.assertIsNone(self.service.messenger_status("b")["page"])

        meta.side_effect = [identity, subscriptions]
        status = self.service.configure_messenger("b", payload)
        self.assertEqual(status["page"], {"id": "555", "name": "Page démo"})
        self.assertNotIn("secret-token", json.dumps(status))
        self.assertEqual(self.service.messenger_status("a")["page"]["id"], "123")

        event = {"sender": {"id": "321"}, "recipient": {"id": "555"}, "timestamp": int(time.time() * 1000),
                 "message": {"mid": "test-link", "text": "Bonjour"}}
        raw = json.dumps({"object": "page", "entry": [{"id": "555", "messaging": [event]}]}).encode()
        signature = "sha256=" + hmac.new(b"meta-secret", raw, hashlib.sha256).hexdigest()
        self.service.webhook(raw, signature)
        with self.service.db() as db:
            job = db.execute("SELECT shop, page_id, state FROM jobs").fetchone()
            self.assertEqual(tuple(job), ("b", "555", "pending"))
        self.assertIsNone(self.service.disconnect_messenger("b")["page"])
        self.assertFalse(self.service.process_one())

    @patch("assistant.request_json")
    def test_agent_routes_and_profile_are_shop_scoped(self, transport):
        profile = {"name": "Soa", "instructions": "Réponds en deux phrases."}

        def dispatch(shop="a", method="GET", key="a" * 32, data=None):
            request = SimpleNamespace(path=f"/v1/shops/{shop}/agent", command=method,
                                      headers={"Authorization": "Bearer " + key},
                                      server=SimpleNamespace(app=self.service),
                                      body=lambda: json.dumps(data).encode())
            return Handler.dispatch(request)

        self.assertEqual(dispatch(), (200, {"agent": None}))
        with self.assertRaises(Problem) as unauthorized:
            dispatch(shop="b", method="PUT", data=profile)
        self.assertEqual(unauthorized.exception.status, 401)
        with self.assertRaises(Problem) as invalid:
            dispatch(method="PUT", data={"name": " "})
        self.assertEqual(invalid.exception.status, 400)
        self.assertEqual(dispatch(method="PUT", data=profile), (200, {"agent": profile}))
        self.assertEqual(dispatch(), (200, {"agent": profile}))
        self.assertEqual(dispatch(shop="b", key="b" * 32), (200, {"agent": None}))
        transport.return_value = {"message": {"content": '{"reply":"Bonjour","language":"fr","needs_human":false}'}}
        for channel in ("api", "messenger"):
            self.service.answer(("a", channel, "test"), "Bonjour")
            prompt = transport.call_args.kwargs["data"]["messages"][0]["content"]
            self.assertIn("Soa", prompt)
            self.assertIn(profile["instructions"], prompt)
        self.service.answer(("b", "api", "test"), "Bonjour")
        self.assertNotIn("Soa", transport.call_args.kwargs["data"]["messages"][0]["content"])

    @patch("assistant.request_json")
    def test_semantic_search_ranks_products_and_faq_and_reuses_index(self, transport):
        engine = Assistant("http://localhost:11434", "qwen3:4b", "bge-m3")
        products = [{"sku": f"ART-{n}", "name": f"Chapeau {n}"} for n in range(8)]
        products.append({"sku": "BAG-7", "name": "Sac en raphia"})
        questions = [{"question": f"Question {n}", "answer": "Conseil générique"} for n in range(5)]
        questions.append({"question": "Comment retirer un achat ?", "answer": "Retrait en magasin."})
        knowledge = catalog({"products": products, "faq": questions})

        def mock_ollama(url, *, data, timeout):
            if url.endswith("/api/embed"):
                return {"embeddings": [[1, 0] if any(word in text for word in ("raphia", "retirer", "kitapo"))
                                       else [0, 1] for text in data["input"]]}
            return {"message": {"content": '{"reply":"Misy.","language":"mg","needs_human":false}'}}

        transport.side_effect = mock_ollama
        engine.answer({"name": "Boutique"}, knowledge, [], "Misy kitapo ve?")
        prompt = transport.call_args.kwargs["data"]["messages"][0]["content"]
        self.assertIn("BAG-7", prompt)
        self.assertIn("Retrait en magasin.", prompt)
        engine.answer({"name": "Boutique"}, knowledge, [], "Misy kitapo ve?")
        self.assertEqual(transport.call_count, 6)  # Deux lots, puis un vecteur et un chat par question.

    @patch("assistant.request_json")
    def test_unavailable_embeddings_fall_back_to_exact_sku(self, transport):
        engine = Assistant("http://localhost:11434", "qwen3:4b", "bge-m3")
        products = [{"sku": f"ART-{n}", "name": "Chapeau"} for n in range(9)]
        knowledge = catalog({"products": products})
        transport.side_effect = [
            UpstreamError("Modèle indisponible"),
            {"message": {"content": '{"reply":"Article trouvé.","language":"fr","needs_human":false}'}},
        ]
        engine.answer({"name": "Boutique"}, knowledge, [], "ART-8")
        prompt = transport.call_args.kwargs["data"]["messages"][0]["content"]
        self.assertIn("ART-8", prompt)

    @patch("assistant.request_json")
    def test_model_assignment_only_uses_installed_local_models(self, transport):
        transport.return_value = {"models": [{"name": "qwen3:4b"}, {"name": "demo:cloud"}, {"name": "bge-m3:latest"}]}
        request = SimpleNamespace(path="/v1/shops/a/models", command="PUT",
                                  headers={"Authorization": "Bearer " + "a" * 32},
                                  server=SimpleNamespace(app=self.service))
        request.body = lambda: b'{"model":"demo:cloud"}'
        with self.assertRaises(Problem) as invalid:
            Handler.dispatch(request)
        self.assertEqual(invalid.exception.status, 400)
        request.body = lambda: b'{"model":"bge-m3:latest"}'
        with self.assertRaises(Problem):
            Handler.dispatch(request)
        request.body = lambda: b'{"model":"qwen3:4b"}'
        self.assertEqual(Handler.dispatch(request), (200, {"selected": "qwen3:4b"}))
        with self.service.db() as db:
            self.assertEqual(self.service.model_for(db, "a"), "qwen3:4b")
            self.assertIsNone(self.service.model_for(db, "b"))
        request.body = lambda: b'{"model":null}'
        Handler.dispatch(request)
        with self.service.db() as db:
            self.assertIsNone(self.service.model_for(db, "a"))

    @patch("assistant.request_json")
    def test_live_stock_limits_sku_and_projects_fields(self, transport):
        config = {"url": "http://stock.local/lookup", "token": "secret"}
        self.assertIn("error", live_stock(config, "OTHER", {"RA-1"}))
        transport.assert_not_called()
        transport.return_value = {"sku": "RA-1", "stock": 0, "customer_email": "privé"}
        self.assertEqual(live_stock(config, "RA-1", {"RA-1"}), {"sku": "RA-1", "stock": 0})
        transport.assert_called_once_with("http://stock.local/lookup?sku=RA-1", token="secret")

    @patch("assistant.request_json")
    def test_model_can_use_stock_tool_before_reply(self, transport):
        transport.side_effect = [
            {"message": {"tool_calls": [{"function": {"name": "stock_produit", "arguments": {"sku": "RA-1"}}}]}},
            {"sku": "RA-1", "stock": 0},
            {"message": {"content": '{"reply":"Stock épuisé.","language":"fr","needs_human":false}'}},
        ]
        self.service.shops["a"]["stock_api"] = {"url": "http://stock.local/lookup"}
        result = self.service.answer(("a", "api", "stock"), "Stock de RA-1 ?")
        self.assertEqual(result["reply"], "Stock épuisé.")
        self.assertIn('"stock": 0', transport.call_args.kwargs["data"]["messages"][-1]["content"])


if __name__ == "__main__":
    unittest.main()
