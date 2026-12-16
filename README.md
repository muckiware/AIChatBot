# Mucki AiChat (Arbeitstitel)

Shopware-Plugin mit KI-Chat im Storefront. Kunden finden Produkte ueber die echten Shopdaten
und erhalten Antworten zu Shop-Inhalten mit Quellenangabe. Kompatibel mit Shopware 6.6 und 6.7.

Design und Implementierungsplan: `/opt/data/austausch/shopware-ai-chatbot/` (design-mvp.md, plan-mvp.md).

## Status

Phase 0 (Spike). Das Plugin selbst wird erst nach dem Spike-Ergebnis gebaut.

## Spike

Pruefskripte unter `spike/`, nur Python-Standardbibliothek, Ausfuehrung auf dem Mac mit
`/usr/bin/python3` (die python.org-Version hat kein Zertifikatsbundle fuer DDEV).

Konfiguration: `spike/.env` ausfuellen (gitignored, enthaelt den API-Key). Ergebnisse: `spike/results/`.
