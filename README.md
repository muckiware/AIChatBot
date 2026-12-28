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

## Streaming im Betrieb

Der Chat antwortet über Server-sent Events (`POST /store-api/ai-chat`); der Text soll Stück für Stück
erscheinen. Dafür darf der Webserver die Antwort nicht puffern:

- **Apache mit PHP-FPM:** Der FastCGI-Proxy muss die Ausgabe sofort weitergeben, sonst kommt die Antwort
  am Stück am Ende:

  ```apache
  <Proxy "fcgi://localhost">
      ProxySet flushpackets=on
  </Proxy>
  ```

- **nginx:** `X-Accel-Buffering: no` setzt das Plugin selbst.

Herkunft des Befunds: End-to-End-Prüfung in DDEV (`docs/e2e-checklist.md`); Einzelheiten in
`docs/stream-route.md`, Abschnitt „Streaming im Betrieb“.

## Tests

PHP läuft im Web-Container des Shopware-Projekts (`ddev exec` funktioniert nicht, darum `docker exec`).

**PHP, Unit-Tests:**

```bash
docker exec -w /var/www/html ddev-sw67-web bash -lc 'vendor/bin/phpunit --configuration=custom/static-plugins/AiChatPlugin/phpunit.xml.dist --testsuite Unit'
```

**PHP, Integrationstests** (installieren Shopware in einem Workspace, je Lauf etwa fünf Minuten; vom Plugin-Ordner auf dem Host, nicht gleichzeitig):

```bash
./tests/Integration/run-shopware.sh --shopware v6.7.17.0 --mysql 8.4
./tests/Integration/run-shopware.sh --shopware v6.6.10.32 --mysql 8.0
```

**JavaScript (Storefront-Widget):** Die reine Logik des Widgets (Zerlegen des Ereignis-Stroms, Ereignisse zu Zustand, Textaufbereitung, Sitzungs-ID) liegt in Modulen ohne DOM unter `src/Resources/app/storefront/src/plugin/aichat/` und wird mit dem eingebauten Test-Runner von Node geprüft (Node 24 im Web-Container; das Storefront-Paket des Projekts deklariert Jest, installiert es aber nicht). Vom Plugin-Ordner im Container:

```bash
docker exec -w /var/www/html/custom/static-plugins/AiChatPlugin ddev-sw67-web bash -lc 'node --test "tests/Unit/Storefront/*.test.js"'
```

Der Glob steht in Anführungszeichen, damit Node ihn auflöst; ein Verzeichnis als Argument nimmt `node --test` nicht an. Die DOM-Teile des Widgets (`aichat.plugin.js`) werden nicht automatisch getestet.

**Evaluierung mit dem Modell** (Akzeptanzkriterium A4, ruft den echten Endpunkt auf; Fragensatz, Bewertung und Ergebnisse in `docs/evaluation.md`):

```bash
docker exec -w /var/www/html ddev-sw67-web bash -lc 'bin/console ai-chat:eval:run custom/static-plugins/AiChatPlugin/tests/Evaluation/questions.json --sales-channel=<id> --pause=6'
```

**Storefront-Build** (baut auch die Skripte der statischen Plugins und kompiliert das Theme):

```bash
docker exec -w /var/www/html ddev-sw67-web bash -lc 'bin/build-js.sh'
```
