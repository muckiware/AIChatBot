# Spike-Ergebnis: Embedding-Endpoint (Task 0.4) – offen

Datum: 16.12.2026.

Der vorhandene Key ist für Ollama Cloud (`https://ollama.com/v1`). Dieser Dienst bietet keinen Embedding-Endpunkt:
`/v1/embeddings` antwortet 404 (Pfad nicht vorhanden), `/api/embed` 401, `api/generate` meldet die Embedding-Modelle als nicht vorhanden.
Ein Mittwald-Key lag zum Zeitpunkt des Spikes nicht vor.

Task 0.4 (Dimension, Batchgrenze, Mehrsprachigkeit) wird mit dem Mittwald-Key nachgeholt. Das Skript `spike/embeddings.py` ist dafür vorbereitet.
