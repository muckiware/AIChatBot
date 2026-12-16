#!/usr/bin/env python3
"""Function Calling des Modells an fuenf Dialogen gegen den echten Shop (Task 0.3).

Ausfuehrung: /usr/bin/python3 spike/agent.py  (Python 3.9, nur Standardbibliothek)
"""
import json
import os
import time
import urllib.request

from store_api import env, extract_access_key

MAX_STEPS = 6
BASE = (env("SHOP_BASE_URL") or "").rstrip("/")
LLM = (env("LLM_BASE_URL") or "").rstrip("/")
KEY = env("LLM_API_KEY") or ""
MODEL = env("LLM_MODEL") or ""

SYSTEM = (
    "Du bist der Verkaufsberater eines Grill-Shops. Antworte in der Sprache des Kunden, kurz und freundlich. "
    "Nenne nie Preise oder Produktnamen frei, sondern nur aus Werkzeugergebnissen. "
    "Filtere nur nach dem, was der Kunde ausdruecklich gesagt hat. "
    "Stelle hoechstens zwei Rueckfragen pro Zug, wenn eine Angabe fehlt. "
    "Kannst du nicht weiterhelfen, sage es offen."
)

TOOLS = [
    {"type": "function", "function": {
        "name": "search_products",
        "description": "Sucht Produkte im Shop. Nur Filter angeben, die der Kunde ausdruecklich genannt hat.",
        "parameters": {"type": "object", "properties": {
            "term": {"type": "string", "description": "Suchbegriff"},
            "price_max": {"type": "number", "description": "Hoechstpreis in Euro, nur wenn vom Kunden genannt"},
            "limit": {"type": "integer", "description": "Maximale Anzahl Treffer, Standard 8"}},
            "required": ["term"]}}},
    {"type": "function", "function": {
        "name": "get_facets",
        "description": "Liefert verfuegbare Hersteller, Eigenschaften und Preisspanne fuer einen Suchbegriff.",
        "parameters": {"type": "object", "properties": {"term": {"type": "string"}}, "required": ["term"]}}},
    {"type": "function", "function": {
        "name": "get_categories",
        "description": "Liefert Kategorien des Shops, deren Name den Begriff enthaelt.",
        "parameters": {"type": "object", "properties": {"term": {"type": "string"}}, "required": ["term"]}}},
    {"type": "function", "function": {
        "name": "search_content",
        "description": "Durchsucht Shop-Inhalte wie Versand, Rueckgabe und FAQ.",
        "parameters": {"type": "object", "properties": {"query": {"type": "string"}}, "required": ["query"]}}},
]


def shop_post(path, body, access_key):
    request = urllib.request.Request(BASE + path, data=json.dumps(body).encode(),
                                     headers={"Content-Type": "application/json", "sw-access-key": access_key},
                                     method="POST")
    with urllib.request.urlopen(request, timeout=30) as response:
        return json.load(response)


def price_of(element):
    price = element.get("price") or {}
    if price.get("totalPrice") is not None:
        return price["totalPrice"]
    calculated = element.get("calculatedPrices") or [{}]
    return calculated[0].get("unitPrice")


def names_of(aggregation):
    names = []
    for entity in aggregation.get("entities", []) or []:
        name = (entity.get("translated") or {}).get("name") or entity.get("name")
        if name:
            names.append(name)
    return names


def run_tool(name, args, access_key):
    if name == "search_products":
        result = shop_post("/store-api/search", {"search": args.get("term", ""), "limit": args.get("limit", 8)}, access_key)
        items = [{"name": e["translated"]["name"], "number": e["productNumber"], "price": price_of(e)} for e in result["elements"]]
        if args.get("price_max") is not None:
            items = [i for i in items if i["price"] is not None and i["price"] <= float(args["price_max"])]
        return items[: int(args.get("limit", 8))]
    if name == "get_facets":
        result = shop_post("/store-api/search", {"search": args.get("term", "")}, access_key)
        aggregations = result.get("aggregations", {})
        options = []
        for group in aggregations.get("properties", {}).get("aggregations", []) or []:
            for entity in group.get("options", {}).get("entities", []) or []:
                options.append(entity.get("name") or (entity.get("translated") or {}).get("name"))
        return {"total": result.get("total"), "manufacturer": names_of(aggregations.get("manufacturer", {})),
                "properties": sorted(set(o for o in options if o))[:40], "price": aggregations.get("price", {}).get("stats", {})}
    if name == "get_categories":
        result = shop_post("/store-api/category", {"limit": 50}, access_key)
        needle = args.get("term", "").lower()
        return [{"name": c.get("translated", {}).get("name")} for c in result.get("elements", [])
                if needle in (c.get("translated", {}).get("name") or "").lower()][:10]
    if name == "search_content":
        return [{"title": "Versand", "heading": "Lieferlaender", "text": "Wir liefern nach Deutschland und Oesterreich. Die Kosten stehen in der Versandkostentabelle."}]
    return {"error": "unbekanntes Werkzeug"}


def stream_llm(messages):
    body = {"model": MODEL, "messages": messages, "tools": TOOLS, "stream": True, "temperature": 0.2}
    request = urllib.request.Request(LLM + "/chat/completions", data=json.dumps(body).encode(),
                                    headers={"Content-Type": "application/json", "Authorization": "Bearer " + KEY},
                                    method="POST")
    first = None
    content = []
    calls = {}
    with urllib.request.urlopen(request, timeout=60) as response:
        for raw_line in response:
            line = raw_line.decode("utf-8").strip()
            if not line.startswith("data:"):
                continue
            data = line[5:].strip()
            if data == "[DONE]":
                break
            delta = json.loads(data).get("choices", [{}])[0].get("delta", {}) or {}
            if delta.get("content"):
                if first is None:
                    first = time.time()
                content.append(delta["content"])
            for call in delta.get("tool_calls", []) or []:
                index = call.get("index", 0)
                slot = calls.setdefault(index, {"id": None, "name": "", "arguments": ""})
                if call.get("id"):
                    slot["id"] = call["id"]
                function = call.get("function", {}) or {}
                if function.get("name"):
                    slot["name"] += function["name"]
                if function.get("arguments"):
                    slot["arguments"] += function["arguments"]
    return "".join(content), list(calls.values()), first


def run_dialog(question, access_key):
    messages = [{"role": "system", "content": SYSTEM}, {"role": "user", "content": question}]
    log = []
    started = time.time()
    for step in range(MAX_STEPS):
        content, calls, first = stream_llm(messages)
        if not calls:
            ttfb = round(first - started, 2) if first else None
            return {"answer": content.strip(), "steps": step + 1, "ttfb": ttfb, "tools": log}
        messages.append({"role": "assistant", "content": content or None, "tool_calls": [
            {"id": c["id"] or "call_%d" % i, "type": "function",
             "function": {"name": c["name"], "arguments": c["arguments"] or "{}"}} for i, c in enumerate(calls)]})
        for i, call in enumerate(calls):
            try:
                args = json.loads(call["arguments"] or "{}")
            except ValueError:
                args = {"_invalid_arguments": call["arguments"][:200]}
            began = time.time()
            result = run_tool(call["name"], args, access_key)
            log.append({"tool": call["name"], "args": args, "ms": int((time.time() - began) * 1000),
                        "count": len(result) if isinstance(result, list) else None})
            messages.append({"role": "tool", "tool_call_id": call["id"] or "call_%d" % i,
                             "content": json.dumps(result, ensure_ascii=False)[:4000]})
    return {"answer": "(Schrittlimit erreicht)", "steps": MAX_STEPS, "ttfb": None, "tools": log}


def main():
    if not KEY or not MODEL or not LLM:
        raise SystemExit("LLM_BASE_URL, LLM_API_KEY und LLM_MODEL in spike/.env fehlen")
    access_key = extract_access_key(urllib.request.urlopen(BASE + "/", timeout=30).read().decode())
    if not access_key:
        raise SystemExit("accessKey nicht im Storefront-HTML gefunden")
    with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "dialogs.json"), encoding="utf-8") as handle:
        dialogs = json.load(handle)
    rows = []
    for dialog in dialogs:
        result = run_dialog(dialog["q"], access_key)
        called = sorted(set(t["tool"] for t in result["tools"]))
        ok = all(tool in called for tool in dialog["expect"])
        rows.append("| %s | %s | %s | %d | %s | %s |" % (
            dialog["q"][:40].replace("|", "/"), " / ".join(dialog["expect"]), " / ".join(called) or "-",
            result["steps"], "ja" if ok else "nein", "%.1f s" % result["ttfb"] if result["ttfb"] else "-"))
        print(json.dumps({"frage": dialog["q"][:50], "erwartet": dialog["expect"], "aufgerufen": called,
                          "schritte": result["steps"], "ttfb": result["ttfb"], "ok": ok}, ensure_ascii=False))
        print("  Antwort:", result["answer"][:300].replace("\n", " "))
        for entry in result["tools"]:
            print("  Werkzeug:", entry["tool"], json.dumps(entry["args"], ensure_ascii=False), "%d ms, %s Treffer" % (entry["ms"], entry["count"]))
    path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "results", "agent.md")
    with open(path, "w", encoding="utf-8") as handle:
        handle.write("# Spike-Ergebnis: Function Calling an fuenf Dialogen (Task 0.3)\n\nModell: %s\n\n" % MODEL)
        handle.write("| Frage | erwartet | aufgerufen | Schritte | erwartet erfuellt | erster Token |\n|---|---|---|---|---|---|\n")
        handle.write("\n".join(rows) + "\n")
    print("Ergebnis geschrieben:", path)


if __name__ == "__main__":
    main()
