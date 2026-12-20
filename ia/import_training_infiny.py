"""Importer les exemples Infiny dans sa boutique locale, en conservant la validation à part."""

import json
import os
import secrets
from pathlib import Path
from urllib.request import Request, urlopen

from service import catalog, messenger_trigger

ROOT = Path(__file__).resolve().parent
SHOP = "infiny"
NAME = "Infiny Cosme & Tech Madagascar"


def read(name):
    return json.loads((ROOT / name).read_text(encoding="utf-8"))


def read_pair(kind, count):
    records = read(f"infiny_{kind}.json")
    lines = (ROOT / f"infiny_{kind}.jsonl").read_text(encoding="utf-8").splitlines()
    if records != [json.loads(line) for line in lines if line.strip()] or len(records) != count:
        raise ValueError(f"Les versions JSON et JSONL {kind} divergent.")
    return records


def examples():
    metadata = read("infiny_metadata.json")
    train = read_pair("train", metadata["nombre_train"])
    validation = read_pair("validation", metadata["nombre_validation"])
    excluded = {messenger_trigger(msg["content"]) for record in validation for msg in record["messages"]
                if msg["role"] == "user"}
    entries = []
    for record in train:
        system, *turns = record["messages"]
        if system["content"] != metadata["system_prompt"]:
            continue  # Les scénarios avec un contexte simulé restent en dehors de la FAQ.
        if len(turns) != 2 or [item["role"] for item in turns] != ["user", "assistant"]:
            continue
        question, answer = [item["content"] for item in turns]
        if messenger_trigger(question) in excluded:
            continue
        if "offre a déjà été" in answer or "Efa nisy io offre" in answer or "ancienne offre" in answer:
            continue
        entries.append({"question": question, "answer": answer})
    return catalog({"faq": entries})["faq"], metadata, len(validation)


def provision():
    path = ROOT / "shops.local.json"
    shops = read(path.name)
    if SHOP not in shops:
        shops[SHOP] = {"name": NAME, "api_key": secrets.token_urlsafe(32)}
        temp = path.with_suffix(".tmp")
        with os.fdopen(os.open(temp, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w", encoding="utf-8") as file:
            json.dump(shops, file, ensure_ascii=False, indent=2)
            file.write("\n")
        temp.replace(path)
        print("Boutique Infiny créée. Recréez le conteneur assistant pour charger sa configuration.")


def load(entries, metadata):
    api_key = read("shops.local.json")[SHOP]["api_key"]

    def call(route, data=None, method=None):
        body = json.dumps(data, ensure_ascii=False).encode() if data is not None else None
        headers = {"Authorization": "Bearer " + api_key, "Content-Type": "application/json"}
        request = Request(f"http://127.0.0.1:8090/v1/shops/{SHOP}/{route}", body, headers, method=method)
        with urlopen(request, timeout=15) as result:
            return json.load(result)

    existing = call("knowledge")
    keys = {messenger_trigger(item["question"]) for item in existing["faq"]}
    additions = []
    for entry in entries:
        key = messenger_trigger(entry["question"])
        if key not in keys:
            additions.append(entry)
            keys.add(key)
    for start in range(0, len(additions), 50):
        call("training", {"entries": additions[start:start + 50]})
    if not call("agent")["agent"]:
        call("agent", {"name": "Infiny", "instructions": metadata["system_prompt"]}, "PUT")
    saved = call("knowledge")
    assert saved["products"] == existing["products"]
    assert all(item in saved["faq"] for item in existing["faq"] + additions)
    print(f"{len(additions)} réponses ajoutées, {len(saved['faq'])} entrées dans la FAQ Infiny.")


if __name__ == "__main__":
    import argparse
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("verify", "provision", "load"))
    action = parser.parse_args().action
    entries, metadata, validation_count = examples()
    if action == "provision":
        provision()
    elif action == "load":
        load(entries, metadata)
    else:
        print(f"{len(entries)} exemples retenus, {validation_count} cas réservés à la validation.")
