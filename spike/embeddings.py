#!/usr/bin/env python3
"""Embedding-Endpoint pruefen: Dimension, Batchgrenze, Mehrsprachigkeit (Task 0.4).

Ausfuehrung: /usr/bin/python3 spike/embeddings.py  (Python 3.9, nur Standardbibliothek)
"""
import json
import math
import os
import time
import urllib.error
import urllib.request

from store_api import env

LLM = (env("LLM_BASE_URL") or "").rstrip("/")
KEY = env("LLM_API_KEY") or ""
MODEL = env("EMBEDDING_MODEL") or ""


def embed(texts, dimensions=None):
    body = {"model": MODEL, "input": texts}
    if dimensions:
        body["dimensions"] = dimensions
    request = urllib.request.Request(LLM + "/embeddings", data=json.dumps(body).encode(),
                                     headers={"Content-Type": "application/json", "Authorization": "Bearer " + KEY},
                                     method="POST")
    began = time.time()
    try:
        with urllib.request.urlopen(request, timeout=60) as response:
            data = json.load(response)["data"]
        return [item["embedding"] for item in sorted(data, key=lambda item: item["index"])], round(time.time() - began, 2), None
    except urllib.error.HTTPError as error:
        return [], round(time.time() - began, 2), "HTTP %d: %s" % (error.code, error.read().decode("utf-8", "replace")[:120])


def cosine(a, b):
    dot = sum(x * y for x, y in zip(a, b))
    return dot / (math.sqrt(sum(x * x for x in a)) * math.sqrt(sum(y * y for y in b)) or 1.0)


def main():
    if not KEY or not LLM:
        raise SystemExit("LLM_BASE_URL und LLM_API_KEY in spike/.env fefehlen")
    lines = ["# Spike-Ergebnis: Embedding-Endpoint (Task 0.4)", "", "Modell: %s" % MODEL, ""]
    vectors, seconds, error = embed(["Wie lange darf ich Ware zurueckgeben?"], 1024)
    lines.append("- Dimension mit `dimensions: 1024`: %s (%.1f s)" % (len(vectors[0]) if vectors else "abgelehnt: " + str(error), seconds))
    if not vectors:
        vectors, seconds, error = embed(["Wie lange darf ich Ware zurueckgeben?"])
        lines.append("- Dimension ohne Parameter: %s (%.1f s)" % (len(vectors[0]) if vectors else "Fehler: " + str(error), seconds))
    for size in (16, 32, 64, 128):
        _, seconds, error = embed(["Text %d" % i for i in range(size)])
        lines.append("- Batch %d: %s, %.1f s" % (size, "ok" if not error else error, seconds))
    pairs = {
        "de Frage / en Antwortchunk (passt)": ("Wie lange darf ich Ware zurueckgeben?", "You can return goods within 30 days."),
        "de Frage / en Versandchunk (passt nicht)": ("Wie lange darf ich Ware zurueckgeben?", "Shipping costs to Austria are 9.90 EUR."),
        "de Frage / de Antwortchunk (passt)": ("Wie lange darf ich Ware zurueckgeben?", "Die Rueckgabe ist innerhalb von 30 Tagen moeglich."),
    }
    texts = sorted(set(text for pair in pairs.values() for text in pair))
    vectors, _, error = embed(texts)
    if error:
        lines.append("- Mehrsprachigkeit: %s" % error)
    else:
        by_text = dict(zip(texts, vectors))
        for label, (a, b) in pairs.items():
            lines.append("- Kosinus %s: %.3f" % (label, cosine(by_text[a], by_text[b])))
    path = os.path.join(os.path.dirname(os.path.abspath(__file__)), "results", "embeddings.md")
    with open(path, "w", encoding="utf-8") as handle:
        handle.write("\n".join(lines) + "\n")
    print("\n".join(lines))
    print("Ergebnis geschrieben:", path)


if __name__ == "__main__":
    main()
