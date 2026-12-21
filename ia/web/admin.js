"use strict";

const byId = id => document.getElementById(id);
const connections = new Map();
const forms = ["agent", "model", "knowledge", "chat", "messenger", "alert-settings", "handoffs", "training", "handoff-topics"];
let active;
let revision = 0;
let savedCatalogue = "";

const fields = id => byId(id).elements;
const freshChat = () => ({ id: Array.from(crypto.getRandomValues(new Uint32Array(4)), n => n.toString(16)).join("-"), messages: [] });

function tell(id, message = "", error = false) {
    const target = byId(id + "-status");
    target.textContent = message;
    target.classList.toggle("error", error);
}

async function request(shop, key, action, method = "GET", payload) {
    const response = await fetch("/v1/shops/" + encodeURIComponent(shop) + "/" + action, {
        method,
        headers: { Authorization: "Bearer " + key, "Content-Type": "application/json" },
        body: payload === undefined ? undefined : JSON.stringify(payload),
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error || "Requête impossible.");
    return data;
}

function makeBot() {
    return byId("bot-template").content.firstElementChild.cloneNode(true);
}

for (const spot of document.querySelectorAll("[data-bot]")) spot.append(makeBot());

function renderChat() {
    const log = byId("chat-log");
    log.replaceChildren();
    for (const { label, content, customer, question, kind } of active.chat.messages) {
        const message = document.createElement("p");
        if (customer) message.className = "customer";
        else if (kind) message.className = kind;
        const title = document.createElement("strong");
        title.textContent = label;
        message.append(title, document.createTextNode(content));
        if (question) message.append(correctionButton(question, "chat"));
        log.append(message);
    }
    if (!log.childElementCount) {
        const empty = document.createElement("p");
        empty.className = "empty";
        empty.append(makeBot());
        empty.append("Bonjour ! Écrivez-moi comme le ferait un client.");
        log.append(empty);
    }
    log.scrollTop = log.scrollHeight;
}

function showProfile(profile) {
    fields("agent").name.value = profile?.name || "";
    fields("agent").instructions.value = profile?.instructions || "";
    byId("reset-agent").disabled = !profile;
}

function showKnowledge(data) {
    savedCatalogue = JSON.stringify(data, null, 2);
    byId("catalogue").value = savedCatalogue;
    const common = active?.info?.common_faq;
    byId("counts").textContent = data.products.length + " produit(s) · " + data.faq.length + " question(s)"
        + (common ? " · + " + common + " question(s) commune(s)" : "");
}

function showModels(data) {
    const select = fields("model").model;
    select.replaceChildren(new Option("Par défaut · " + data.default, ""));
    for (const name of data.models) select.add(new Option(name, name));
    if (data.selected && !data.models.includes(data.selected)) {
        select.add(new Option(data.selected + " (indisponible)", data.selected));
    }
    select.value = data.selected || "";
    select.disabled = false;
    byId("save-model").disabled = false;
}

async function loadModels(shop, key, version) {
    fields("model").model.disabled = true;
    byId("save-model").disabled = true;
    tell("model", "Chargement des modèles…");
    try {
        const data = await request(shop, key, "models");
        if (version !== revision) return;
        showModels(data);
        tell("model");
    } catch (error) {
        if (version === revision) tell("model", error.message + " Vérifiez qu’Ollama fonctionne.", true);
    }
}

function showMessenger(data) {
    const form = byId("messenger");
    form.hidden = !data.ready;
    fields("messenger").page_id.value = data.page?.id || "";
    fields("messenger").page_token.value = "";
    byId("disconnect-page").hidden = !data.page;
    byId("messenger-page").textContent = data.page
        ? "Page liée à l’agent · " + (data.page.name || data.page.id)
        : "Aucune Page liée.";
    byId("channel").textContent = data.page ? "API locale · Messenger" : "API locale";
    byId("messenger-alerts").textContent = data.admin_alerts
        ? "Alertes de transfert par e-mail configurées."
        : "Alertes de transfert par e-mail à configurer sur le serveur.";
    byId("messenger-admin-channel").textContent = data.messenger_admin_alerts
        ? "Alertes Messenger configurées. Chaque responsable doit avoir écrit récemment à la Page."
        : "Alertes Messenger à configurer sur le serveur.";
    byId("messenger-help").textContent = data.ready
        ? "Utilisez le jeton de la Page et abonnez-la au champ messages dans Meta avant de la lier ici."
        : "Configurez d’abord l’application Meta dans les réglages de la plateforme.";
}

async function openShop(shop) {
    const current = connections.get(shop);
    if (!current) return;
    const version = ++revision;
    active = current;
    byId("shops").value = shop;
    byId("workspace").hidden = true;
    byId("login").hidden = false;
    byId("cancel-connect").hidden = false;
    tell("connect", "Chargement de la boutique…");
    for (const form of forms) tell(form);
    try {
        const [profile, knowledge, messenger, alerts, topics] = await Promise.all([
            request(shop, current.key, "agent"), request(shop, current.key, "knowledge"),
            request(shop, current.key, "messenger"), request(shop, current.key, "alert-settings"),
            request(shop, current.key, "handoff-topics"),
        ]);
        if (version !== revision) return;
        byId("shop-name").textContent = current.info.name;
        showMessenger(messenger);
        showAlertSettings(alerts);
        showHandoffTopics(topics);
        loadHandoffs(current, version);
        showProfile(profile.agent);
        showKnowledge(knowledge);
        resetTraining();
        byId("file").value = "";
        byId("product").reset();
        byId("quick-reply").reset();
        fields("chat").message.value = "";
        renderChat();
        byId("login").hidden = true;
        byId("workspace").hidden = false;
        byId("logout").hidden = false;
        byId("online-pill").hidden = false;
        tell("connect");
        loadModels(shop, current.key, version);
    } catch (error) {
        if (version === revision) tell("connect", error.message, true);
    }
}

byId("connect").addEventListener("submit", async event => {
    event.preventDefault();
    const shop = fields("connect").shop.value.trim();
    const key = fields("connect").key.value.trim();
    const version = ++revision;
    const submit = event.submitter;
    submit.disabled = true;
    tell("connect", "Connexion…");
    try {
        const info = await request(shop, key, "info");
        if (version !== revision) return;
        if (!connections.has(shop)) byId("shops").add(new Option(info.name + " · " + shop, shop));
        connections.set(shop, { shop, key, info, chat: freshChat() });
        fields("connect").key.value = "";
        await openShop(shop);
    } catch (error) {
        if (version === revision) tell("connect", error.message, true);
    } finally {
        submit.disabled = false;
    }
});

byId("shops").addEventListener("change", event => openShop(event.target.value));
byId("cancel-connect").addEventListener("click", () => {
    if (active) openShop(active.shop);
});
byId("add-shop").addEventListener("click", () => {
    byId("login").hidden = false;
    byId("workspace").hidden = true;
    byId("cancel-connect").hidden = false;
    fields("connect").shop.value = "";
    fields("connect").shop.focus();
});
byId("logout").addEventListener("click", () => location.reload());

async function useShop(form, button, action, handler) {
    const current = active;
    const version = revision;
    button.disabled = true;
    tell(form, "En cours…");
    try {
        await handler((...args) => request(current.shop, current.key, action, ...args), () => version === revision);
    } catch (error) {
        if (version === revision) tell(form, error.message, true);
    } finally {
        button.disabled = false;
    }
}

function showAlertSettings(data) {
    fields("alert-settings").emails.value = data.emails.join("\n");
    fields("alert-settings").messenger_admins.value = data.messenger_admins.join("\n");
}

function showHandoffTopics(data) {
    const list = byId("default-handoff-topics");
    list.replaceChildren();
    for (const topic of data.defaults) {
        const item = document.createElement("li");
        item.textContent = topic;
        list.append(item);
    }
    fields("handoff-topics").topics.value = data.topics.join("\n");
}

byId("handoff-topics").addEventListener("submit", event => {
    event.preventDefault();
    const topics = fields("handoff-topics").topics.value.split(/\r?\n/).map(value => value.trim()).filter(Boolean);
    useShop("handoff-topics", event.submitter, "handoff-topics", async (call, isCurrent) => {
        const data = await call("PUT", { topics });
        if (!isCurrent()) return;
        showHandoffTopics(data);
        tell("handoff-topics", "Sujets enregistrés.");
    });
});

async function loadHandoffs(shop, version) {
    const list = byId("handoff-list");
    list.replaceChildren();
    tell("handoffs", "Chargement…");
    try {
        const data = await request(shop.shop, shop.key, "handoffs");
        if (version !== revision) return;
        const conversations = data.conversations.filter(item => item.channel === "messenger");
        tell("handoffs", conversations.length ? "" : "Aucune conversation Messenger en attente.");
        for (const item of conversations) {
            const row = document.createElement("li");
            const button = document.createElement("button");
            button.type = "button";
            button.textContent = "Réactiver l’agent";
            const actions = document.createElement("div");
            actions.className = "actions";
            actions.append(correctionButton(item.question, "handoffs"), button);
            row.append(document.createTextNode("Conversation " + item.id), actions);
            list.append(row);
            button.addEventListener("click", async () => {
                button.disabled = true;
                try {
                    await request(shop.shop, shop.key, "resume", "POST", {
                        conversation_id: item.id, channel: "messenger",
                    });
                    if (version === revision) await loadHandoffs(shop, version);
                } catch (error) {
                    if (version === revision) tell("handoffs", error.message, true);
                } finally {
                    button.disabled = false;
                }
            });
        }
    } catch (error) {
        if (version === revision) tell("handoffs", error.message, true);
    }
}

function correctionButton(question, origin) {
    const button = document.createElement("button");
    button.type = "button";
    button.textContent = "Corriger et mémoriser";
    button.addEventListener("click", () => {
        const form = byId("correction");
        form.reset();
        const context = byId("correction-context");
        context.textContent = question ? "Message reçu · " + question : "";
        context.hidden = !question;
        tell("correction");
        byId("correction-dialog").dataset.origin = origin;
        byId("correction-dialog").showModal();
    });
    return button;
}

byId("cancel-correction").addEventListener("click", () => byId("correction-dialog").close());
byId("correction").addEventListener("submit", event => {
    event.preventDefault();
    const payload = { question: fields("correction").question.value, answer: fields("correction").answer.value };
    const dialog = byId("correction-dialog");
    useShop("correction", event.submitter, "corrections", async (call, isCurrent) => {
        const data = await call("POST", payload);
        if (!isCurrent()) return;
        applyMemorizedKnowledge(data.knowledge, [data]);
        tell(dialog.dataset.origin, "Réponse mémorisée dans la FAQ de la boutique.");
        dialog.close();
    });
});

function applyMemorizedKnowledge(knowledge, updates) {
    const editor = byId("catalogue");
    if (editor.value === savedCatalogue) {
        showKnowledge(knowledge);
        tell("knowledge", "FAQ mise à jour.");
        return;
    }
    const draft = readCatalogue();
    if (draft) {
        for (const { entry, previous_question: previous } of updates) {
            const index = draft.faq.findIndex(item => item?.question === previous || item?.question === entry.question);
            if (index < 0) draft.faq.push(entry);
            else draft.faq[index] = { ...draft.faq[index], ...entry };
        }
        editor.value = JSON.stringify(draft, null, 2);
        savedCatalogue = JSON.stringify(knowledge, null, 2);
        tell("knowledge", "FAQ mise à jour. Vos autres modifications sont encore dans le brouillon.");
    } else {
        tell("knowledge", "FAQ mise à jour. Rechargez le catalogue avant d’enregistrer un nouveau brouillon.", true);
    }
    byId("counts").textContent = knowledge.products.length + " produit(s) · " + knowledge.faq.length + " question(s)";
}

function numberTrainingRows() {
    const rows = Array.from(byId("training-rows").children);
    rows.forEach((row, index) => {
        row.querySelector("legend").textContent = "Question " + (index + 1);
        row.querySelector("button").hidden = rows.length === 1;
    });
    byId("add-training-row").disabled = rows.length >= 50;
}

function addTrainingRow(focus = false) {
    const list = byId("training-rows");
    const fragment = byId("training-row-template").content.cloneNode(true);
    const row = fragment.firstElementChild;
    row.querySelector("button").addEventListener("click", () => {
        row.remove();
        numberTrainingRows();
        byId("add-training-row").focus();
    });
    list.append(fragment);
    numberTrainingRows();
    if (focus) row.querySelector("input").focus();
}

function resetTraining() {
    byId("training-rows").replaceChildren();
    addTrainingRow();
}

byId("add-training-row").addEventListener("click", () => addTrainingRow(true));
byId("training").addEventListener("submit", event => {
    event.preventDefault();
    const entries = Array.from(byId("training-rows").children, row => ({
        question: row.querySelector("input").value,
        answer: row.querySelector("textarea").value,
    }));
    const form = event.currentTarget;
    const controls = Array.from(form.elements).filter(element => !element.disabled && element !== event.submitter);
    controls.forEach(element => { element.disabled = true; });
    useShop("training", event.submitter, "training", async (call, isCurrent) => {
        const result = await call("POST", { entries });
        if (!isCurrent()) return;
        applyMemorizedKnowledge(result.knowledge, result.updates);
        resetTraining();
        tell("training", entries.length === 1 ? "Question mémorisée." : entries.length + " questions mémorisées.");
    }).finally(() => controls.forEach(element => { element.disabled = false; }));
});

byId("refresh-handoffs").addEventListener("click", () => loadHandoffs(active, revision));
byId("alert-settings").addEventListener("submit", event => {
    event.preventDefault();
    const lines = name => fields("alert-settings")[name].value.split(/\r?\n/).map(value => value.trim()).filter(Boolean);
    const payload = { emails: lines("emails"), messenger_admins: lines("messenger_admins") };
    useShop("alert-settings", event.submitter, "alert-settings", async (call, isCurrent) => {
        const data = await call("PUT", payload);
        if (!isCurrent()) return;
        showAlertSettings(data);
        tell("alert-settings", "Destinataires enregistrés.");
        const shop = active;
        const messenger = await request(shop.shop, shop.key, "messenger");
        if (isCurrent()) showMessenger(messenger);
    });
});

let platformKey = "";
async function platformRequest(method = "GET", payload, path = "/v1/admin/settings") {
    const response = await fetch(path, {
        method, headers: { Authorization: "Bearer " + platformKey, "Content-Type": "application/json" },
        body: payload === undefined ? undefined : JSON.stringify(payload),
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.error);
    return data;
}

function showPlatform(data) {
    const form = fields("platform");
    for (const field of ["app_id", "graph_version", "smtp_host", "smtp_port", "smtp_from", "smtp_username"]) {
        form[field].value = data[field];
    }
    for (const field of ["app_secret", "verify_token", "smtp_password"]) {
        form[field].value = "";
        form[field].placeholder = data[field + "_set"] ? "Valeur enregistrée" : "";
    }
}

byId("platform-login").addEventListener("submit", async event => {
    event.preventDefault();
    platformKey = fields("platform-login").key.value.trim();
    fields("platform-login").key.value = "";
    const button = event.submitter;
    button.disabled = true;
    try {
        const data = await platformRequest();
        showPlatform(data);
        byId("platform-login").hidden = true;
        byId("platform").hidden = false;
        tell("platform");
        showCommon(await platformRequest("GET", undefined, "/v1/admin/knowledge"));
        byId("common").hidden = false;
    } catch (error) {
        platformKey = "";
        tell("platform", error.message + " Vérifiez IA_ADMIN_KEY sur le serveur.", true);
    } finally {
        button.disabled = false;
    }
});

byId("platform").addEventListener("submit", async event => {
    event.preventDefault();
    const data = Object.fromEntries(new FormData(event.currentTarget));
    data.smtp_port = Number(data.smtp_port || 587);
    const button = event.submitter;
    button.disabled = true;
    try {
        showPlatform(await platformRequest("PUT", data));
        tell("platform", "Réglages enregistrés.");
        if (active) {
            const version = revision;
            const messenger = await request(active.shop, active.key, "messenger");
            if (version === revision) showMessenger(messenger);
        }
    } catch (error) {
        tell("platform", error.message, true);
    } finally {
        button.disabled = false;
    }
});

byId("messenger").addEventListener("submit", event => {
    event.preventDefault();
    const page_id = fields("messenger").page_id.value.trim();
    const page_token = fields("messenger").page_token.value.trim();
    fields("messenger").page_token.value = "";
    useShop("messenger", event.submitter, "messenger", async (call, isCurrent) => {
        const data = await call("PUT", { page_id, page_token });
        if (!isCurrent()) return;
        showMessenger(data);
        tell("messenger", "Page vérifiée et liée. Envoyez un message depuis Messenger pour tester les réponses.");
    });
});

byId("disconnect-page").addEventListener("click", event => {
    if (!confirm("Arrêter les réponses de l’agent sur cette Page ?")) return;
    useShop("messenger", event.currentTarget, "messenger", async (call, isCurrent) => {
        const data = await call("DELETE");
        if (!isCurrent()) return;
        showMessenger(data);
        tell("messenger", "Page déliée de l’agent.");
    });
});

byId("agent").addEventListener("submit", event => {
    event.preventDefault();
    const profile = { name: fields("agent").name.value, instructions: fields("agent").instructions.value };
    useShop("agent", event.submitter, "agent", async (call, isCurrent) => {
        const data = await call("PUT", profile);
        if (!isCurrent()) return;
        showProfile(data.agent);
        tell("agent", "Agent enregistré.");
    });
});

byId("reset-agent").addEventListener("click", event => {
    if (!confirm("Retirer le profil personnalisé de cette boutique ?")) return;
    useShop("agent", event.currentTarget, "agent", async (call, isCurrent) => {
        await call("DELETE");
        if (!isCurrent()) return;
        showProfile(null);
        tell("agent", "L’agent par défaut est actif.");
    }).then(() => {
        if (!fields("agent").name.value) byId("reset-agent").disabled = true;
    });
});

byId("reload-models").addEventListener("click", () => loadModels(active.shop, active.key, revision));
byId("model").addEventListener("submit", event => {
    event.preventDefault();
    const model = fields("model").model.value || null;
    useShop("model", event.submitter, "models", async (call, isCurrent) => {
        await call("PUT", { model });
        if (isCurrent()) tell("model", "Modèle assigné.");
    });
});

byId("file").addEventListener("change", async event => {
    const file = event.target.files[0];
    const version = revision;
    if (!file) return;
    try {
        if (file.size > 2000000) throw new Error("Le fichier dépasse 2 Mo.");
        const raw = await file.text();
        const json = JSON.parse(raw);
        if (version !== revision) return;
        byId("catalogue").value = JSON.stringify(json, null, 2);
        tell("knowledge", "Fichier chargé. Enregistrez pour appliquer les données.");
    } catch (error) {
        if (version === revision) tell("knowledge", "Impossible de lire ce fichier JSON. " + error.message, true);
    }
});

function readCatalogue() {
    try {
        const payload = JSON.parse(byId("catalogue").value);
        if (Array.isArray(payload?.products) && Array.isArray(payload?.faq)) return payload;
    } catch {
        // Le contenu reste visible afin de permettre sa correction.
    }
    tell("knowledge", "Utilisez un objet JSON avec les listes products et faq.", true);
    return null;
}

byId("product").addEventListener("submit", event => {
    event.preventDefault();
    const payload = readCatalogue();
    if (!payload) return;
    const entry = fields("product");
    const product = {
        sku: entry.sku.value.trim(),
        name: entry.productName.value.trim(),
        description: entry.description.value.trim(),
        price: entry.price.value === "" ? null : entry.price.valueAsNumber,
        currency: entry.currency.value,
        stock: entry.stock.value === "" ? null : entry.stock.valueAsNumber,
    };
    if (!product.sku || !product.name) {
        tell("knowledge", "Renseignez la référence et le nom.", true);
        return;
    }
    const index = payload.products.findIndex(row => typeof row?.sku === "string" &&
        row.sku.toLowerCase() === product.sku.toLowerCase());
    if (index === -1) payload.products.push(product);
    else if (confirm("Remplacer le produit " + product.sku + " dans le catalogue ?")) payload.products[index] = product;
    else return;
    byId("catalogue").value = JSON.stringify(payload, null, 2);
    event.currentTarget.reset();
    tell("knowledge", "Produit ajouté au brouillon. Enregistrez les données pour l’appliquer.");
});

byId("quick-reply").addEventListener("submit", event => {
    event.preventDefault();
    const payload = readCatalogue();
    if (!payload) return;
    const entry = fields("quick-reply");
    const triggers = entry.triggers.value.split(/\r?\n/).map(value => value.trim()).filter(Boolean);
    const question = entry.question.value.trim();
    const answer = entry.answer.value.trim();
    if (!question || !answer || !triggers.length || triggers.length > 12 || triggers.some(value => value.length > 160)) {
        tell("knowledge", "Renseignez la question, la réponse et 1 à 12 déclencheurs de 160 caractères maximum.", true);
        return;
    }
    payload.faq.push({ question, answer, language: entry.language.value, messenger_triggers: triggers });
    byId("catalogue").value = JSON.stringify(payload, null, 2);
    event.currentTarget.reset();
    tell("knowledge", "Réponse rapide ajoutée au brouillon. Enregistrez les données pour l’activer.");
});

byId("knowledge").addEventListener("submit", event => {
    event.preventDefault();
    const payload = readCatalogue();
    if (!payload) return;
    useShop("knowledge", event.submitter, "knowledge", async (call, isCurrent) => {
        const data = await call("PUT", payload);
        if (!isCurrent()) return;
        savedCatalogue = JSON.stringify(payload, null, 2);
        byId("counts").textContent = data.products + " produit(s) · " + data.faq + " question(s)";
        tell("knowledge", "Données enregistrées.");
    });
});

byId("new-chat").addEventListener("click", () => {
    active.chat = freshChat();
    renderChat();
    tell("chat");
});
byId("sample-fr").addEventListener("click", () => {
    fields("chat").message.value = "Bonjour, quels produits avez-vous et à quel prix ?";
    fields("chat").message.focus();
});
byId("sample-mg").addEventListener("click", () => {
    fields("chat").message.value = "Manao ahoana! Inona avy ny entana misy, ary ohatrinona ny vidiny ?";
    fields("chat").message.focus();
});

byId("chat").addEventListener("submit", event => {
    event.preventDefault();
    const input = fields("chat").message;
    const message = input.value.trim();
    if (!message) return;
    const current = active;
    const chat = current.chat;
    chat.messages.push({ label: "Client", content: message, customer: true });
    input.value = "";
    renderChat();
    useShop("chat", event.submitter, "test-chat", async (call, isCurrent) => {
        try {
            const result = await call("POST", { conversation_id: chat.id, message });
            if (result.reply) chat.messages.push({
                label: result.language === "mg" ? "Agent · Malagasy" : "Agent · Français",
                content: result.reply,
                question: message,
            });
            if (result.needs_human) chat.messages.push({
                label: "Statut", kind: "notice", content: "Conversation en pause. L’agent a demandé l’intervention de l’équipe.",
            });
        } catch (error) {
            chat.messages.push({ label: "Erreur", kind: "error", content: error.message });
        }
        if (active.chat === chat && isCurrent()) {
            renderChat();
            tell("chat");
        }
    });
});

fields("chat").message.addEventListener("keydown", event => {
    if (event.key === "Enter" && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        const send = byId("chat").querySelector("button.send");
        if (!send.disabled) byId("chat").requestSubmit(send);
    }
});

for (const tab of document.querySelectorAll(".tabs [data-tab]")) {
    tab.addEventListener("click", () => {
        for (const other of document.querySelectorAll(".tabs [data-tab]")) {
            other.setAttribute("aria-selected", String(other === tab));
        }
        for (const panel of document.querySelectorAll("[data-panel]")) {
            panel.hidden = panel.dataset.panel !== tab.dataset.tab;
        }
    });
}

function showCommon(data) {
    byId("common-json").value = JSON.stringify({ faq: data.faq }, null, 2);
    byId("common-count").textContent = data.faq.length + " question(s) commune(s), partagée(s) par toutes les boutiques";
}

function commonEntries(text) {
    const data = JSON.parse(text);
    const entries = Array.isArray(data) ? data : data?.faq ?? data?.entries;
    if (!Array.isArray(entries)) throw new Error("Le JSON doit contenir une liste \"faq\" ou \"entries\".");
    return entries.map(({ question, answer }) => ({ question, answer }));
}

byId("common-file").addEventListener("change", async event => {
    const file = event.target.files[0];
    if (!file) return;
    try {
        if (file.size > 2000000) throw new Error("Le fichier dépasse 2 Mo.");
        const entries = commonEntries(await file.text());
        byId("common-json").value = JSON.stringify({ faq: entries }, null, 2);
        tell("common", entries.length + " question(s) chargée(s). Cliquez sur « Ajouter et mettre à jour » pour les enregistrer.");
    } catch (error) {
        tell("common", "Impossible de lire ce fichier JSON. " + error.message, true);
    }
    event.target.value = "";
});

byId("common").addEventListener("submit", async event => {
    event.preventDefault();
    const button = event.submitter;
    let entries;
    try {
        entries = commonEntries(byId("common-json").value);
    } catch (error) {
        tell("common", "JSON invalide. " + error.message, true);
        return;
    }
    const replace = button.value === "replace";
    if (replace && !confirm("Remplacer toutes les connaissances communes par ce contenu ? Les autres questions communes seront supprimées.")) return;
    button.disabled = true;
    tell("common", "En cours…");
    try {
        const data = replace
            ? await platformRequest("PUT", { faq: entries }, "/v1/admin/knowledge")
            : await platformRequest("POST", { entries }, "/v1/admin/training");
        showCommon(data);
        tell("common", replace ? "Connaissances communes remplacées."
            : data.added + " ajoutée(s), " + data.updated + " mise(s) à jour. Actif dès la prochaine réponse.");
    } catch (error) {
        tell("common", error.message, true);
    } finally {
        button.disabled = false;
    }
});
