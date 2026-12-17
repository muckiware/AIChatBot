# AiChatPlugin (Shopware 6.6 + 6.7) — Projektregeln für die Arbeit

KI-Chatbot für den Storefront: Agent mit Werkzeugen (Produkte über echte Shopdaten), Inhaltsfragen mit Quellenangabe aus indexierten CMS-Texten (Retrieval im Plugin, Kosinus in PHP, Embeddings über einen OpenAI-kompatiblen Endpoint).

## Quellen, die vor jeder Arbeit gelten

- Implementierungsplan mit Tasks 2.1–6.2, Dateipfaden, Tests und Befehlen: `/opt/data/austausch/shopware-ai-chatbot/plan-mvp.md` (liegt nicht auf diesem Rechner; der Auftraggeber Henry gibt dir die Aufgabe als Text).
- Design-Entscheidungen und Akzeptanzkriterien: `design-mvp.md` im gleichen Ordner (ebenfalls über Henry).
- Lokal vorhanden: `docs/cms-slots.md` (Slot-Typen und Felder), `spike/results/` (Messwerte aus dem Spike).

## Umgebung

- PHP läuft nur im Web-Container des Shopware-Projekts, nicht auf dem Host. Der Befehl praefix lautet:
  `docker exec -w /var/www/html ddev-sw67-web bash -lc '<befehl>'`
- Unit-Tests: `docker exec -w /var/www/html ddev-sw67-web bash -lc 'vendor/bin/phpunit --configuration=custom/static-plugins/AiChatPlugin/phpunit.xml.dist --testsuite Unit'`
- Integrationstests (dauern rund 5 Minuten, installiert Shopware in einem Workspace): `./tests/Integration/run-shopware.sh --shopware v6.7.17.0 --mysql 8.4` und `--shopware v6.6.10.32 --mysql 8.0` vom Plugin-Ordner auf dem Host.
- Direkt nach einer Dateiänderung kann der Container einen veralteten Stand sehen (Mutagen-Sync). Kommt ein Fehler, der nicht zur Änderung passt, den Befehl einmal wiederholen.
- PHPStan (Level 8) läuft in der CI. Lokal gibt es PHPStan nur im Harness-Workspace, also **erst nach einem Lauf von `run-shopware.sh`**:
  `docker exec -w /tmp/aichat-integration/shop-v6.7.17.0 ddev-sw67-web bash -lc 'vendor/bin/phpstan analyse -n --no-progress --memory-limit=2G -c custom/plugins/AiChatPlugin/phpstan.neon --error-format=raw'` (für 6.6 `shop-v6.6.10.32`). Der Workspace enthält eine Kopie des Plugins: vorher den aktuellen Stand übertragen, z. B. `cp -r src/. /tmp/aichat-integration/shop-<tag>/custom/plugins/AiChatPlugin/src/` im Container vom Plugin-Ordner aus. Beide Versionen prüfen, weil die Shopware-Typen sich unterscheiden (z. B. `IdSearchResult::getIds()`).
- Shopware-Klassen und Signaturen: `vendor/shopware/` im Projekt `sw67` (6.7) und `sw66` (6.6). Vor der Benutzung eines Shopware-Dienstes die Signatur in beiden Versionen nachlesen (`grep -n "public function" <datei>`), nicht raten.

## Code-Konventionen

- PHP 8.2-kompatibel (keine 8.3/8.4-only-Features), `declare(strict_types=1);` in jeder Datei, PSR-4 `AiChat\` unter `src/`, Tests unter `AiChat\Tests\` (`tests/Unit`, `tests/Integration`).
- Entities in Tests brauchen `setUniqueIdentifier(Uuid::randomHex())`, bevor sie in eine Collection kommen; Slots zusätzlich `setSlot('content')`.
- Kleine, benannte Klassen; readonly-DTOs für Datenobjekte; Interfaces für alles, was einen externen Dienst anspricht (LLM, Embeddings, Vektorspeicher, Retrieval).
- Tabellen mit Praefix `ai_chat_` (Schema: `src/Migration/Migration1767225600AiChatTables.php`). Keine Fremdschlüssel zu Shopware-Tabellen.
- Nie API-Keys, Tokens oder Fragetexte in Logs, Exceptions oder Tests schreiben. `spike/.env` bleibt unangetastet und wird nie committet.
- Testnamen und Assertions auf Deutsch beschrieben, was geprüft wird; Tests zuerst schreiben (rot), dann implementieren (grün). PHPUnit 11 (`phpunit.xml.dist`), Attribute wie `#[CoversClass]`.

## Arbeitsweise

- Ein Task pro Auftrag. Am Ende eines Tasks: alle Tests grün, dann committen mit `feat:`/`test:`/`fix:`-Praefix in Englisch, kurzer Text. **Nicht pushen.**
- Wenn etwas unklar ist (Anforderung, Signatur, Verhalten zwischen 6.6 und 6.7, Teststrategie): **nicht raten, sondern Henry im Chat fragen** und auf die Antwort warten. Henry ist der Auftraggeber, nicht Du.
- Keine Auftritte ausserhalb des Auftrags (keine Refaktorisierung ohne Auftrag, keine Abhängigkeiten ohne Rückfrage).
- Nach Abschluss kurz berichten: geaenderte Dateien, Testergebnis (Tests/Assertions), offene Punkte.

## Bekannte Fallstricke

- `ddev exec` funktioniert nicht (CLI zu alt): immer `docker exec`.
- Ein statisches Plugin wird nur erkannt, wenn das Projekt es per Composer kennt (Pfad-Repository `custom/static-plugins/*`); Aenderungen an `composer.json` des Plugins erfordern `composer update muckiware/aichatbot` im Projekt.
- `limit` in der Store-API-Suche wird nicht angewandt; Kategorien filtert die Store-API nicht nach Begriff (DAL nutzen).
