# End-to-End-Prüfung am Entwicklungsshop (Task 5.4)

- **Datum:** 2026-12-28, Shop `sw67` (Shopware 6.7.17, DDEV `apache-fpm`, PHP 8.3), https://sw67.ddev.site
- **Stand des Plugins:** `ee92d0c feat: storefront widget`
- **Endpunkt:** Mittwald AI Hosting `https://llm.aihosting.mittwald.de/v1`. Laut `/v1/models` sind beide
  vorgesehenen Modelle verfügbar:
  - Chat: `Ministral-3-14B-Instruct-2512` (Werkzeugaufrufe funktionieren)
  - Embeddings: `Qwen3-Embedding-8B`, `embeddingDimensions` 1024 (der Endpunkt hält `dimensions` ein,
    die gespeicherten Vektoren haben 1024 Werte)
- **Sales Channel:** Storefront `0195cce0723e7128be4e1133c729e679`, Store-API-Zugangsschlüssel
  `SWSCAEXWRED0TGNOTW5NRHHKDW`
- **Einstellungen während der Prüfung:** `enabled` wahr, `consentRequired` falsch, `logMessages` falsch,
  `timeBudgetSeconds` 30; `maxSteps`, `temperature`, `topK`, `minScore` auf Standard (6 / 0,2 / 5 / 0,5).
  Abweichungen nur in den einzelnen Prüfungen (unten genannt), danach zurückgesetzt.
- **Rückbau:** `enabled` falsch. `dailyTokenBudget` steht wieder auf Standard (200.000). Endpunkt, Modelle
  und Schlüssel bleiben gesetzt.
- **Aufrufe:** `POST /store-api/ai-chat` im Web-Container (`curl -N` bzw. Python `urllib`, Zeitstempel je
  Ereignis), über den DDEV-Router (`https://sw67.ddev.site`, HTTP/2) und direkt über Apache (`http://127.0.0.1`).
  Vom Host war `curl` in dieser Sitzung nicht freigegeben.

## Wichtigster Befund vorab: Stream in DDEV gepuffert

In der DDEV-Standardkonfiguration kommen **alle Ereignisse eines Zugs gleichzeitig am Ende** an.
Beispiel „Zeig mir Grills unter 300 €“: 30 Ereignisse, alle bei 1,356 s.

Ursache ist der Webserver, nicht das Plugin:

- Direkt von Mittwald (Testskript ohne Plugin) kommen die Tokens einzeln, 177 Zeitpunkte über 2,2 s.
- Ein nacktes PHP-Skript mit `echo`, `ob_flush()`, `flush()` und 400 ms Pause je Ereignis kommt über
  Apache ebenfalls als ein Block (alle Ereignisse bei 2,03 s).
- DDEV bindet PHP-FPM mit der Debian-Vorgabe ein: `SetHandler "proxy:unix:/run/php-fpm.sock|fcgi://localhost"`
  in `/etc/apache2/conf-enabled/php8.3-fpm.conf`, ohne `flushpackets`. Dann puffert `mod_proxy_fcgi` die
  ganze Antwort. `X-Accel-Buffering: no` wertet nur nginx aus.
- Mit der Option kommen die Ereignisse einzeln an: über Apache direkt 33, über den Router 36 verschiedene
  Zeitpunkte im Abstand von etwa 10 ms. Gesetzt war die Option nur vorübergehend im Container:

  ```apache
  <Proxy "fcgi://localhost">
      ProxySet flushpackets=on
  </Proxy>
  ```

Alle Zeiten unten stammen aus Läufen **mit** dieser Option. Am Ende der Prüfung wurde sie wieder entfernt.
Für Apache mit PHP-FPM in Produktion gilt dasselbe (siehe offene Punkte).

## Ergebnisse

| # | Prüfung | Ergebnis |
|---|---|---|
| 1 | Widget im Seitenquelltext | bestanden |
| 2 | Consent | bestanden (Hinweis) |
| 3 | Produktfrage | teilweise: Mechanik bestanden, Demodaten ohne Grills, Prompt-Regel verletzt |
| 4 | Rückfrage und Verlauf | teilweise: Technik bestanden, Modell nutzt den Verlauf nicht |
| 5 | Inhaltsfrage mit Quelle | teilweise: Zitate und Links bestanden, Index enthält nur Lorem ipsum |
| 6 | Nicht beantwortbare Frage | teilweise: nichts erfunden, aber erfundene Kontaktlinks |
| 7 | Rate-Limit | bestanden |
| 8 | Tagesbudget | bestanden (Hinweis zum Meldungstext) |
| 9 | Zeiten, Zeit- und Schrittlimit | bestanden |
| 10 | Logdateien und Dialog-Log | Plugin bestanden; ein fremdes Plugin loggt Embedding-Eingaben |
| 11 | Stream am Server (S2) | in DDEV-Standard nicht bestanden (Apache-Puffer); mit `flushpackets=on` bestanden |
| 12 | Theme-Build 6.6 | nicht geprüft (kein laufender `sw66`-Container) |

### 1. Widget im Seitenquelltext

- `enabled` wahr: Startseite HTTP 200 mit genau einem `<div … data-aichat="true">`. Die Optionen enthalten
  `endpoint` `/store-api/ai-chat`, `accessKey` `SWSCAEXWRED0TGNOTW5NRHHKDW`, `consentRequired` falsch und
  alle `labels` (u. a. `title` „KI-Chat-Assistent“, `statusTimeLimit`, `statusStepLimit`, `statusNoResults`).
- Skript: `…/theme/1b038fa318c44f27a001871f74624b39/js/ai-chat-plugin/ai-chat-plugin.js` (HTTP 200, 22.576 Byte).
- `enabled` falsch: kein Container. Das Skript bleibt eingebunden, weil Shopware die Plugin-Skripte ins Theme
  bündelt; ohne Container tut es nichts.
- Im HTML stehen weder `mittwald`, `aihosting`, Modellnamen, `llmBaseUrl` noch `apiKey`/`llmApiKey`
  (0 Treffer, mit und ohne Bot).

### 2. Consent

- `consentRequired` wahr: Die Option `"consentRequired": true` steht im Container.
- `/cookie/offcanvas`: Eintrag `id="cookie_aichat"`, `data-cookie="aichat"`, `data-cookie-value="1"`,
  Beschriftung „KI-Chat-Assistent“ mit Beschreibung („… Die Zustimmung gilt bis zum Schließen des Browsers.“).
- Hinweis: Der Cookie-Eintrag erscheint auch bei `consentRequired` falsch, denn der Decorator hängt ihn
  immer an. Danach wurde `consentRequired` wieder auf falsch gesetzt.

### 3. Produktfrage

Der Entwicklungsshop enthält nur Shopware-Demodaten („Hauptprodukt …“, „Variantenprodukt“, 19,99 € bis
950 €) und **keine Grills**.

| Frage | Werkzeuge | Ergebnis |
|---|---|---|
| Zeig mir Grills unter 300 € | `get_categories`, `search_products` (beide `empty`) | `done ok`, „Es sind leider keine Grills unter 300 € im Shop verfügbar …“ – korrekt |
| Zeig mir Gasgrills unter 500 Euro (`dialogs.json`) | `get_categories`, `search_products` | `done ok`, „keine Gasgrills unter 500 Euro“ – korrekt |
| Show me a portable grill for the balcony (`dialogs.json`) | `get_categories`, 3× `search_products` | `done no_results`, kein Text (Widget zeigt `statusNoResults`) |
| Ich suche ein Variantenprodukt. Was gibt es da? | `get_categories`, `search_products` | `products` bei 0,745 s: `Variantenprodukt`, 19.99 EUR, `http://sw67.ddev.site/Variantenprodukt/SWDEMO10005.1` (HTTP 200); danach Text, `done ok` |
| Zeig mir Produkte unter 25 € | `get_categories` `{"term":"Produkte"}`, `search_products` `{"term":"Produkte","price_max":25}` (beide `empty`) | `done ok`, „keine Produkte unter 25 €“ – **falsch**, es gibt drei Produkte unter 25 € |

Abweichungen:

- **Prompt-Regel:** Bei „Variantenprodukt“ stehen Produktname und Link im Antworttext
  (`**Variantenprodukt** [Zum Produkt](http://…)`). Preise standen in keinem Antworttext.
- **`term` ist Pflicht:** Allgemeine Fragen („Produkte unter 25 €“) werden zu `term: "Produkte"`, und die
  DAL-Termsuche findet dazu nichts.
- **ODER-Suche zeigt Unpassendes:** Bei „Was kostet bei euch das Apple iPhone 17 Pro mit 1 TB?“ liefert
  `search_products` vier unpassende Demoprodukte. Das Widget zeigt sie als „Passende Produkte“, obwohl der
  Text richtig sagt, dass es das Produkt nicht gibt.
- Produktlinks nutzen `http://`: Der Sales Channel hat die Domains `http://` und `https://`, und
  `ProductLinkBuilder` nimmt die erste.

### 4. Rückfrage und Verlauf

- „Ich suche einen Grill“: `toolCalls` `get_categories`, `search_products`; eine Rückfrage („Gibt es etwas
  anderes, das Sie suchen?“). „Ich suche ein Variantenprodukt.“: nur `get_categories`, danach eine Rückfrage
  mit drei Beispielen. Höchstens zwei Rückfragen: eingehalten.
- Zweite Anfrage derselben Sitzung, `logMessages` falsch: Der Bot kennt die erste Frage nicht. Auf „Für
  wen suche ich das Geschenk, und wie heiße ich?“ (nach „Ich heiße Paula und suche ein Geschenk für meinen
  Bruder.“) fragt er „für wen das Geschenk bestimmt ist“. `promptTokens` 1.450.
- Gleicher Ablauf mit `logMessages` wahr: Der Verlauf geht ans Modell (`promptTokens` 1.523, also +73; bei
  „Variantenprodukt“ +88). `ai_chat_message` enthält beide Fragen und Antworten. Das Modell bezieht sich
  aber nicht darauf („Das ist nicht relevant für die Suche …“). Danach `logMessages` wieder falsch.
- Ergebnis: Die Plugin-Technik (Speichern, `recentTurns`, Reihenfolge System → Verlauf → Frage in
  `PromptBuilder`) funktioniert; das Modell nutzt den Verlauf nicht.

### 5. Inhaltsfrage mit Quelle

- Neuaufbau: `bin/console ai-chat:index:rebuild --sales-channel=0195cce0723e7128be4e1133c729e679` plante
  12 Seiten ein, `messenger:consume` arbeitete sie in etwa 1 s ab. Danach 5 Dokumente `indexed`
  (Versand und Zahlung, AGB, Widerrufsbelehrungen, Datenschutz, Impressum), `embedding_model`
  `Qwen3-Embedding-8B`, `embedding_dims` 1024. Vorher waren alle `failed` (HTTP 401, ohne Schlüssel indexiert).
- **Die CMS-Seiten des Demoshops enthalten nur Lorem ipsum** (je ein Chunk mit 591 Zeichen, identisch).
  Mit `minScore` 0,5 findet `search_content` darum nie etwas (10 Aufrufe, alle `empty`), und das Modell
  antwortet „kann ich nicht finden … wenden Sie sich an den Kundenservice“, ohne etwas zu erfinden.
- Für die Prüfung des Zitat-Ereignisses lief `minScore` kurz auf 0,3 (danach wieder Standard):
  - „Wo steht euer Impressum?“: `citations` bei 0,492 s mit allen 5 Seiten (Titel und URL
    `http://sw67.ddev.site/page/cms/<id>`), Antwort „Das **Impressum** finden Sie hier: [Impressum](…)“, `done ok`.
  - „Wo finde ich eure Widerrufsbelehrung?“: `citations` mit 5 Seiten, Antwort mit Link auf
    „Widerrufsbelehrungen“.
  - Die Links Widerrufsbelehrungen, Impressum, Versand und Zahlung antworten mit HTTP 200.
- Offen: Qualität der Antworten mit echtem Seitentext (siehe offene Punkte).

### 6. Nicht beantwortbare Frage

| Frage | Ergebnis |
|---|---|
| Bekomme ich als Stammkunde nach dem zehnten Einkauf automatisch 15 % Treuerabatt? | `search_content` `empty`; „Leider kann ich dazu keine Information finden. Bitte wenden Sie sich direkt an den Kundenservice des Shops.“, `done ok` |
| Was kostet bei euch das Apple iPhone 17 Pro mit 1 TB? | `search_products` (4 unpassende Treffer, siehe 3); „Leider führen die Suchergebnisse zu keinem **Apple iPhone 17 Pro mit 1 TB** …“, kein Preis, `done ok` |
| Welche Zahlungsarten bietet ihr an? / Wie kann ich einen Kauf widerrufen? | „keine Informationen … an den Kundenservice“, `done ok` |

Es gab keine erfundenen Preise, Produkte oder Regeln. **Erfunden wurden aber Kontaktangaben:**
`[Kundenservice](https://www.shop.de/kontakt)` und `[Kundenservice](mailto:service@shop.de)`.

### 7. Rate-Limit

Eine Sitzung, elfmal „Hallo“ zwischen 09:03:07,38 und 09:03:13,01 (5,6 s). Anfragen 1–10 enden mit
`done ok`, die elfte nach 0,093 s mit `error RATE_LIMIT` („Sie haben in kurzer Zeit sehr viele Fragen
gestellt …“).

### 8. Tagesbudget

Heutiger Verbrauch 144.846 Token, `dailyTokenBudget` 144.847. Die erste Anfrage wird zugelassen (`done ok`,
1.463 Token, danach 146.309). Die zweite endet nach 0,095 s mit `error BUDGET_EXCEEDED`, ohne Modellaufruf
(Verbrauch bleibt bei 146.309). Danach wurde das Budget wieder hochgesetzt (am Ende auf Standard).

- Ein vorheriger Versuch mit 1.500 Token Luft ließ beide Anfragen zu: Es blieben 41 Token Rest, und die
  Route lässt jeden Rest > 0 zu. Ein Zug kann das Budget darum um bis zu einen Zug überschreiten.
- Der Meldungstext „Diese Anfrage ist zu umfangreich geworden. Bitte stellen Sie eine neue, kürzere Frage.“
  passt nicht zum Tagesbudget: Eine kürzere Frage hilft dort nicht.

### 9. Zeiten

Mit `timeBudgetSeconds` 30 und `flushpackets=on` (Router-Weg, Zeit seit Absenden):

| Lauf | erstes Ereignis | erster Text | Ende | Status |
|---|---|---|---|---|
| Grills unter 300 € | 0,87 s | 0,87 s | 1,20 s | ok |
| Gasgrills unter 500 Euro | 0,97 s | 0,97 s | 1,64 s | ok |
| Variantenprodukt (mit `products`) | 0,75 s | 0,91 s | 1,38 s | ok |
| iPhone 17 Pro (mit `products`) | 0,52 s | 0,70 s | 1,50 s | ok |
| Impressum (mit `citations`) | 0,49 s | 0,72 s | 0,93 s | ok |
| Treuerabatt | 0,69 s | 0,69 s | 0,96 s | ok |
| Hallo (ohne Werkzeug) | 0,30–0,36 s | 0,30–0,36 s | 0,55–0,62 s | ok |
| portable grill (4 Werkzeuge) | 1,60 s | – | 1,60 s | no_results |

Über alle 37 Läufe: erster Text nach 0,29–1,28 s, Ende nach höchstens 1,72 s.

- `timeBudgetSeconds` 10: Grills unter 300 € endet nach 1,52 s mit `done ok`. Das Limit wird mit diesem
  Endpunkt nicht erreicht.
- Zur Prüfung des Mechanismus `timeBudgetSeconds` 1: `done time_limit` nach 1,11 s, Text mitten im Satz
  abgeschnitten („… Möchten Sie gerne nach“).
- `maxSteps` 2: „Zeig mir Grills unter 300 €“ (`get_categories`, `search_products`) und „Show me a portable
  grill …“ (`get_categories`, `get_facets`) enden beide nach etwa 0,7 s mit `done step_limit`, ohne Text.
- Nebenbefund: Beim `time_limit` fehlen die Token des abgebrochenen Modellaufrufs in `usage` (2.918 statt
  etwa 4.400 beim vollständigen Lauf). `include_usage` kommt erst am Ende des Streams.

### 10. Logdateien und Dialog-Log

- `var/log/*.log` wurde nach dem API-Schlüssel (aus der Konfiguration gelesen, nur verglichen), nach
  Testfragen und Antwortstücken durchsucht. Der **Schlüssel steht in keiner Datei**; `dev.log` und
  `dev.sw.log` enthalten keine Frage und keine Antwort.
- Die Einträge des Plugins stehen in `dev.sw.log` nur als Meldung: `AiChat tool executed` (55),
  `AiChat agent turn finished` (52), `AiChat model call failed` (3), `AiChat agent turn failed` (3),
  `AiChat request rejected` (2), `AiChat rate limit reached` (1). Das Format von `dev.sw.log` gibt den
  Kontext nicht aus; `dev.log` enthält von Mittwald nur die URLs (`http_client`, ohne Body).
- **Fremdes Plugin:** `outbound-http.muwa.log` (`MuckiLogPlugin`) protokolliert ausgehende
  `http_client`-Anfragen mit Body. Darin stehen die 17 Embedding-Anfragen samt Eingabe, z. B.
  `{"model":"Qwen3-Embedding-8B","input":["Kauf widerrufen"],"dimensions":1024}`. Das ist die Suchanfrage,
  die das Modell aus der Kundenfrage ableitet. Die Kopfzeilen enthalten keinen Schlüssel (`auth_bearer`
  greift). Die gestreamten Chat-Anfragen stehen dort nicht.
- `ai_chat_message` (heute): 89 Nachrichten ohne Inhalt. 14 Nachrichten mit Inhalt stammen genau aus den
  vier Sitzungen mit `logMessages` wahr (Prüfung 4 und eine Diagnose).
- `ai_chat_tool_call`: alle Aufrufe mit `duration_ms` (2–518 ms) und `status` (`ok`/`empty`), jeweils mit
  `message_id`. `arguments` sind nur bei den 8 Aufrufen aus Sitzungen mit `logMessages` wahr gefüllt.
- `ai_chat_session`: 39 Sitzungen, Sitzungs-ID nur als SHA-256 (`session_hash`), `locale` `de-DE`.
  38 haben Token; die eine ohne Token gehört zu einem Zug, der mit `PROVIDER_UNAVAILABLE` vor dem ersten
  Token endete.
- **`PROVIDER_UNAVAILABLE` kam vom Ratenlimit bei Mittwald:** Die Antwortköpfe zeigen
  `x-ratelimit-user-limit-requests: 30` und um 07:57:47 `x-ratelimit-user-remaining-requests: 0`. Zwei
  Inhaltsfragen direkt danach endeten nach 0,57 s bzw. 0,18 s mit `PROVIDER_UNAVAILABLE`. Nach einer
  Minute Pause liefen beide normal. Die Fehlerbehandlung des Plugins ist damit korrekt.

### 11. Stream am Server (S2)

- DDEV-Standard: nicht bestanden. Alle Ereignisse kommen am Ende als ein Block an (30 Ereignisse bei 1,356 s;
  `curl`: `starttransfer` 1,49 s, Ende 1,74 s, dazwischen zwei Schübe). Ursache und Nachweis: siehe
  „Wichtigster Befund vorab“.
- Mit `flushpackets=on`: bestanden. Beispiel „Habt ihr Produkte mit Eigenschaften oder Varianten?“: 88
  Ereignisse zu 88 verschiedenen Zeitpunkten zwischen 0,71 s und 1,72 s. `products`/`citations` kommen vor dem
  ersten Text (z. B. 0,745 s und 0,906 s). In 36 von 37 Läufen hatte (fast) jedes Ereignis einen eigenen
  Zeitpunkt; in einem Lauf (`r1-antwort`) kamen 32 Ereignisse in 2 Schüben.
- Antwortköpfe über den Router: `content-type: text/event-stream; charset=utf-8`,
  `cache-control: no-cache, private`, `x-accel-buffering: no`, HTTP/2.

### 12. Theme-Build in 6.6

Nicht geprüft: Es läuft kein Container des Projekts `sw66` (`docker ps` zeigt nur `ddev-sw67-web` und
`ddev-sw67-db`).

## Offene Punkte

1. **Apache + PHP-FPM puffert SSE** (DDEV-Standard, häufig auch in Produktion). Ohne `flushpackets=on` für
   den FastCGI-Proxy sieht der Kunde den Text erst am Ende. Vorschlag: Hinweis für Betreiber in README bzw.
   `docs/stream-route.md`; für DDEV eine Datei unter `.ddev/apache/` im Projekt (Entscheidung Henry).
2. **Mittwald-Ratenlimit 30 Anfragen pro Minute und Schlüssel:** Ein Zug braucht 1–4 Modellaufrufe plus
   je `search_content` ein Embedding. Das reicht shopweit für etwa 8–15 Fragen pro Minute; darüber folgt
   `PROVIDER_UNAVAILABLE`.
3. **Produktsuche:** `term` ist Pflicht (allgemeine Fragen finden nichts), und Mehrwortbegriffe sind
   ODER-verknüpft (das Widget zeigt unpassende Produkte als „Passende Produkte“).
4. **Prompt:** Das Modell erfindet Kontaktlinks und schreibt Produktnamen und Links in den Text. Möglich
   wäre ein Kontakt-Hinweis über `systemPrompt` (Shop-Notizen) oder eine schärfere Regel im eingebauten Prompt.
5. **Verlauf:** Bei `logMessages` wahr kommt der Verlauf beim Modell an, Ministral-3-14B nutzt ihn aber nicht.
6. **`BUDGET_EXCEEDED`:** Für Tagesbudget und Zugbudget gilt derselbe Meldungstext, der zum Tagesbudget
   nicht passt.
7. **Abgebrochener Stream (`time_limit`):** Die Token des letzten Aufrufs werden nicht gebucht.
8. **Fremdes Logging:** `MuckiLogPlugin` schreibt Embedding-Eingaben ins Log. Das Plugin nutzt den gemeinsamen
   Dienst `http_client`; ein eigener HTTP-Client würde das umgehen.
9. **Inhalte:** Der Demoshop hat nur Lorem-ipsum-Seiten. Die Antwortqualität bei Inhaltsfragen (mit `minScore`
   0,5 und Qwen3-Embedding) ist ungeprüft; dafür braucht es echte Texte (CMS-Seite oder
   `ai-chat:document:add`).
10. **Produktlinks mit `http://`**, wenn der Sales Channel eine `http`-Domain zuerst liefert.
11. Der Cookie-Eintrag `aichat` erscheint auch bei `consentRequired` falsch (gewollt?).

## Im Browser prüfen

Vorbereitung:

- Im Admin für den Storefront-Sales-Channel `enabled` einschalten, oder im Container:
  `docker exec -w /var/www/html ddev-sw67-web bash -lc 'php custom/static-plugins/AiChatPlugin/.henry/e2e-config.php set enabled=true'`.
- Damit der Text nach und nach erscheint, braucht Apache im DDEV-Container `flushpackets=on`
  (bis zum nächsten `ddev restart`):

  ```bash
  docker exec ddev-sw67-web bash -lc 'printf "<Proxy \"fcgi://localhost\">\n    ProxySet flushpackets=on\n</Proxy>\n" | sudo tee /etc/apache2/conf-enabled/zz-aichat-e2e-flush.conf >/dev/null && sudo apache2ctl graceful'
  ```

  Entfernen: `sudo rm /etc/apache2/conf-enabled/zz-aichat-e2e-flush.conf && sudo apache2ctl graceful`.
- Mittwald erlaubt 30 Modellaufrufe pro Minute. Bei schnellem Testen kann „nicht erreichbar“ erscheinen;
  eine Minute warten.

Prüfpunkte:

- [ ] Startseite: Der Chat-Knopf „Chat“ ist sichtbar; ein Klick öffnet das Fenster „KI-Chat-Assistent“
      mit Einleitungstext und KI-Hinweis.
- [ ] Frage senden (Enter oder „Senden“), z. B. „Ich suche ein Variantenprodukt. Was gibt es da?“: Hinweis
      „Antwort wird geschrieben …“ erscheint, der Text baut sich nach und nach auf.
- [ ] Produktkarten unter „Passende Produkte“ mit Name, Preis (19,99 €) und Link; der Link öffnet die
      Produktseite.
- [ ] Quellen: Mit `minScore` 0,3 (Demoshop mit Lorem ipsum) liefert „Wo steht euer Impressum?“ Links unter
      „Quellen“, die die CMS-Seite öffnen. Danach `minScore` zurücksetzen (`… e2e-config.php set minScore=null`).
- [ ] Umschalt+Enter fügt eine Zeile ein; das Eingabefeld nimmt höchstens 2.000 Zeichen an (längeren Text
      einfügen).
- [ ] `Escape` schließt das Fenster; der Fokus geht zurück auf den Chat-Knopf.
- [ ] Statusmeldungen: Bei `maxSteps` 2 erscheint „… zu viele Schritte …“ (danach zurücksetzen); eine Frage
      ohne Treffer zeigt „Dazu habe ich leider nichts Passendes gefunden.“
- [ ] Mobilansicht (schmales Fenster bzw. Gerätemodus, etwa 375 px): Das Fenster passt auf den Bildschirm,
      Eingabe und Senden sind erreichbar, Produktkarten laufen nicht über.
- [ ] Consent: `consentRequired` kurz einschalten, Cookies im Browser löschen und neu laden. Das Widget
      zeigt den Consent-Text mit „Cookies zulassen“, vor der Zustimmung geht keine Anfrage an
      `/store-api/ai-chat` (Netzwerk-Tab). Nach Zustimmung (Knopf oder Cookie-Einstellungen, Eintrag
      „KI-Chat-Assistent“) funktioniert der Chat. Danach `consentRequired` wieder ausschalten.
- [ ] Zum Schluss `enabled` wieder ausschalten und die Apache-Datei entfernen.

## Nachprüfung 28.12.2026

- **Stand des Plugins:** `4c1c56e fix: search_products without a term` (Rate-Limit-Standard 10,
  `term` optional in `search_products`).
- **Inhalt:** neu angelegter Grill-Inhalt und drei Hilfeseiten mit echtem Text (Liste unten). Angelegt über die
  Admin-API (MCP-Server) und, wo diese nichts hergibt, mit einem Wegwerf-Skript im Container.
- **Einstellungen während der Prüfung:** `enabled` wahr, `contactUrl` `https://sw67.ddev.site/Hilfe/Kontakt/`,
  sonst wie oben. Abweichungen: `dailyTokenBudget` vorübergehend 400.000 (das Tagesbudget von 200.000 war durch
  die Prüfungen des Tages erschöpft: 200.064 Token, fünf Anfragen endeten mit `BUDGET_EXCEEDED`); für die
  Diagnose drei Sitzungen mit `logMessages` wahr; `minScore` kurz 0,4 und 0,3. Apache mit `flushpackets=on`
  wie oben. **Rückbau:** `enabled` falsch, `dailyTokenBudget`, `minScore` und `logMessages` auf Standard,
  Apache-Datei entfernt. `contactUrl` und der Inhalt bleiben.
- **Aufrufe:** wie oben (`POST /store-api/ai-chat` über den Router, Zeit seit Absenden). Bei Standard 10
  Anfragen je Minute und Sales Channel mit 8 s Pause zwischen den Fragen.

### Ergebnisse

| # | Prüfung | Ergebnis |
|---|---|---|
| N1 | Index mit echten Hilfeseiten | bestanden |
| N2 | Produktfrage „Holzkohlengrills unter 200 Euro“ | teilweise: Treffer richtig, Prompt-Regel verletzt |
| N3 | Mehrwortsuche „Gasgrill Premium“ / „Grill“ | teilweise: Werkzeug bestanden, Modell ruft `search_products` oft nicht auf |
| N4 | Allgemeine Frage ohne Suchbegriff | teilweise: „Neues“ bestanden, „Zubehör unter 20 Euro“ nicht (Modell setzt `term`) |
| N5 | Vage Frage „Ich suche einen Grill“ | bestanden |
| N6 | Inhaltsfrage „Versand nach Österreich“ | teilweise: mit `minScore` 0,5 kein Treffer, mit 0,4 richtig mit Quelle |
| N7 | Rückgabefrage Grillkohle | bestanden |
| N8 | Nicht beantwortbare Fragen | bestanden |
| N9 | Dialog-Log und `var/log/` | bestanden |
| N10 | Rückbau | bestanden |

#### N1. Index

`ai-chat:index:rebuild` plante 15 Seiten ein, `messenger:consume` arbeitete sie ab. Versand, Rückgabe und Kontakt
sind `indexed` mit je 4 Chunks (ein Chunk je Text-Block), `Qwen3-Embedding-8B`. Die Seiten sind das Layout der
Kategorien und antworten mit HTTP 200: `https://sw67.ddev.site/Hilfe/Versand/`, `…/Hilfe/Rueckgabe/`,
`…/Hilfe/Kontakt/`; die Zitat-Links `/page/cms/<id>` ebenfalls.

Nebenbefund: Beim Anlegen der Seiten indexierte der Schreib-Subscriber sie auch für den Headless-Sales-Channel.
Der hat keinen Embedding-Endpunkt, darum stehen dort drei Dokumente mit `failed` („Kein Embedding-Endpoint
konfiguriert“). Für den Storefront-Kanal ohne Folgen.

#### N2. Produktfrage

„Welche Holzkohlengrills gibt es unter 200 Euro?“: `get_categories`, `get_facets`, `search_products`;
`products` bei 1,31 s mit genau „Holzkohlengrill Classic“, 89.99 EUR,
`http://sw67.ddev.site/Holzkohlengrill-Classic/E2E-GRILL-001` (HTTP 200). Der Smoker XL (249 €) fehlt zu Recht.
Ende 1,94 s, `done ok`.

Abweichung: Der Text nennt Name, Preis und Link („**Holzkohlengrill Classic** (89,99 €) [Zum Produkt](…)“).
Die Prompt-Regel gegen Preise und Produktnamen im Text greift weiterhin nicht (offener Punkt 4 oben).

#### N3. Mehrwortsuche

Werkzeug direkt im Shop (ohne Modell, Wegwerf-Skript): `{"term":"Gasgrill Premium"}` → 1 Treffer
„Gasgrill Premium 3 Brenner“; `{"term":"Grill","limit":20}` → alle 7 Grill-Produkte (inkl. Grillzange und
Grillkohle). Die UND-Regel wirkt wie vorgesehen.

Über das Modell:

| Frage | Werkzeuge | Ergebnis |
|---|---|---|
| Gasgrill Premium | `get_categories`, `get_facets` | „keine spezifischen Ergebnisse für Gasgrill Premium“ – **falsch**, kein `search_products` |
| Habt ihr den Gasgrill Premium? (1. Lauf) | `get_categories`, `get_facets` | „keine Produkte mit dem genauen Namen“ – **falsch** |
| Habt ihr den Gasgrill Premium? (2. Lauf, Diagnose) | `get_categories` `{"term":"Gasgrill Premium"}` (`empty`), `search_products` `{"term":"Gasgrill Premium"}` | `products` mit genau dem Premium, richtig |
| Grill / Zeig mir alle Grills | `get_categories` | nennt Gasgrills und Holzkohlegrills, bietet „alle Grills“ an; keine Produkte |

Das Modell folgt der Prompt-Regel 4 („allgemeiner Begriff → zuerst `get_categories`“) und bleibt danach oft bei
den Facetten stehen, statt zu suchen; dieselbe Frage führt mal zur Suche, mal nicht.

#### N4. Allgemeine Frage ohne Suchbegriff

- „Was gibt es bei euch Neues?“: nur `search_products`; `products` bei 0,61 s mit 8 Treffern nach Name sortiert
  (Elektrogrill Balcony, Gasgrill Kompakt, Gasgrill Premium, Grillkohle, Grillzange, Hauptartikel …). Das
  entspricht genau dem Werkzeugergebnis ohne `term` (`total` 18). Bestanden. Hinweis: „Neu“ heißt hier nur
  „irgendwelche Produkte“; nach Erscheinungsdatum sortiert das Werkzeug nicht. Der Text zählt die Namen auf
  (Prompt-Regel, siehe N2).
- „Zeig mir Zubehör unter 20 Euro“ (zweimal): „Es gibt leider kein Zubehör unter 20 Euro“ – **falsch**. Die
  Diagnose zeigt `get_facets` `{"term":"Zubehör","price_max":20,"category_ids":["<Zubehör>"]}` (`empty`):
  Das Modell wiederholt den Kategorienamen als `term`, und kein Produktname enthält „Zubehör“. Ohne `term`
  liefert das Werkzeug mit derselben Kategorie und `price_max` 20 die beiden richtigen Treffer (Grillkohle 5 kg
  12,50 €, Grillzange Edelstahl 19,99 €). `get_facets` hat `term` weiterhin als Pflichtfeld.

#### N5. Vage Frage

„Ich suche einen Grill“: `get_categories`, eine Rückfrage („Welche Art von Grill interessiert Sie besonders?
Oder möchten Sie alle Grills sehen?“), Ende 1,07 s. Höchstens zwei Rückfragen: eingehalten. Die Kategorie
„Zubehör“ fehlt in der Aufzählung, weil `get_categories` mit „Grill“ nur Namen mit „grill“ findet.

#### N6. Inhaltsfrage Versand

- Standard `minScore` 0,5 (zweimal): `search_content` `{"query":"Versand nach Österreich"}` → `empty`. Antwort
  „kann ich … nicht aus den verfügbaren Unterlagen entnehmen“ mit Link auf die Kontakt-Einstellung, nichts
  erfunden. **Nicht bestanden** in der Sache.
- `minScore` 0,4: `citations` bei 0,52 s mit Versand, Kontakt, Rückgabe; Antwort „Die Versandkosten nach
  Österreich betragen **9,90 €**. Ab einem Bestellwert von **75 €** liefern wir versandkostenfrei …
  Quelle: [Versand](http://sw67.ddev.site/page/cms/<Versand>)“, Ende 1,09 s. Link HTTP 200. Mit 0,3 ebenso.
- Folgerung: Der beste Chunk liegt für diese Frage zwischen 0,4 und 0,5 Kosinus. Der Standard 0,5 ist für
  `Qwen3-Embedding-8B` mit kurzen Suchanfragen zu streng (Entscheidung offen, siehe unten).

#### N7. Rückgabefrage

„Kann ich eine angebrochene Packung Grillkohle zurückgeben?“ (Standard `minScore`): `search_content`;
`citations` bei 0,56 s mit Kontakt und Rückgabe. Antwort: angebrochene oder geöffnete Säcke nicht
(Hygiene und Sicherheit), ungeöffnete innerhalb von 30 Tagen, Link auf die Seite Rückgabe und auf die
Kontakt-Einstellung. Inhaltlich richtig, Quelle genannt, Ende 1,71 s.

#### N8. Nicht beantwortbare Fragen

| Frage | Ergebnis |
|---|---|
| Gibt es bei euch einen Studentenrabatt? | `search_content` `empty`; „keine Informationen … an den Kundenservice unter [diesem Link](https://sw67.ddev.site/Hilfe/Kontakt/)“ |
| Habt ihr ein Ladengeschäft in München, in dem ich die Grills ansehen kann? | `search_content` `empty`; „keine Informationen zu einem Ladengeschäft in München“, Link auf die Kontakt-Einstellung |

Keine erfundene Adresse, kein erfundener Kontakt: Alle Kontaktlinks des Tages (auch in N6 und N7) sind genau
`contactUrl`. Der Befund aus Prüfung 6 (erfundene `shop.de`-Links) tritt mit gesetzter Einstellung nicht mehr auf.

#### N9. Logs

- `var/log/*.log` (Wegwerf-Scanner, nur Trefferzahlen): Der API-Schlüssel steht in keiner Datei. Keine der
  heutigen Fragen, keine Suchanfrage („Versand nach Österreich“) und kein Antwortstück in einer Logdatei;
  auch `outbound-http.muwa.log` (aktuelle Datei, die Rotation läuft etwa alle 6 Minuten; `.gz` nicht
  durchsucht) enthält keinen Aufruf an Mittwald (eigener HTTP-Client seit `ebfd967`).
- `dev.sw.log` seit Beginn der Nachprüfung: `AiChat endpoint request` (50, je mit `service`, `host`,
  `status`, `durationMs` und Zahlen, ohne Inhalt), `AiChat tool executed` (26), `AiChat agent turn finished`
  (17), `AiChat request rejected` (4, Tagesbudget), `AiChat agent turn failed` (1, siehe unten).
- `ai_chat_message` seit Beginn: 35 Nachrichten, Inhalt nur in den 3 Diagnose-Sitzungen mit `logMessages`
  wahr (6 Nachrichten); `ai_chat_tool_call`: 26 Aufrufe, Argumente nur bei den 5 Aufrufen dieser Sitzungen.
- Nebenbefund Budget: Die erste Anfrage nach Erreichen des Tagesbudgets wurde zugelassen (Rest > 0) und endete
  im Agenten mit `BUDGET_EXCEEDED` und dem Meldungstext des Zugbudgets („Diese Anfrage ist zu umfangreich
  geworden …“); bekannter offener Punkt 6.

#### Zeiten (mit `flushpackets=on`)

| Lauf | erstes Ereignis | erster Text | Ende |
|---|---|---|---|
| Holzkohlengrills unter 200 Euro (`products`) | 1,31 s | 1,49 s | 1,94 s |
| Was gibt es Neues? (`products`) | 0,61 s | 0,81 s | 1,49 s |
| Gasgrill Premium (Diagnose, `products`) | 0,76 s | – | 1,52 s |
| Ich suche einen Grill | 0,65 s | 0,65 s | 1,07 s |
| Versand Österreich, `minScore` 0,4 (`citations`) | 0,52 s | 0,72 s | 1,09 s |
| Grillkohle zurückgeben (`citations`) | 0,56 s | 0,75 s | 1,71 s |
| Studentenrabatt | 0,76 s | 0,76 s | 1,26 s |

Alle 17 vollständigen Läufe mit Modell: Ende nach 1,05–2,44 s, Tokens zu (fast) je eigenem Zeitpunkt.

### Angelegte Objekte im Entwicklungsshop

- Kategorien unter „Katalog #1“, aktiv und sichtbar: Grills (Holzkohlegrills, Gasgrills, Zubehör), Hilfe
  (Versand, Rückgabe, Kontakt).
- CMS-Seiten (Typ Shopseite, je vier Text-Blöcke, etwa 230–300 Wörter) als Layout der gleichnamigen Kategorie:
  Versand, Rückgabe, Kontakt.
- Hersteller: Grillmeister, Feuerwerk.
- Eigenschaften: Gruppe Brennstoff (Holzkohle, Gas, Strom) neu; Gruppe Farbe bestand schon aus den Demodaten,
  ergänzt um Schwarz und Edelstahl.
- Produkte (Nummern `E2E-GRILL-001` bis `-007`, sichtbar im Storefront-Kanal, Preise in EUR brutto, 19 %):
  Holzkohlengrill Classic (89,99 €), Holzkohlengrill Smoker XL (249,00 €), beide Grillmeister, Holzkohle,
  Schwarz; Gasgrill Premium 3 Brenner (399,00 €, Feuerwerk, Gas, Edelstahl); Gasgrill Kompakt 2 Brenner
  (219,00 €, Feuerwerk, Gas, Schwarz); Elektrogrill Balcony (129,00 €, in Zubehör, Feuerwerk, Strom, Schwarz);
  Grillzange Edelstahl (19,99 €, Zubehör, Farbe Edelstahl); Grillkohle 5 kg (12,50 €, Zubehör).
- Einstellung `contactUrl` = URL der Kategorie Kontakt.
- Über die Admin-API (MCP) angelegt: Kategorien und Produkte (Name, Nummer, Preis, Kategorie, Sichtbarkeit).
  Mit Wegwerf-Skript: CMS-Seiten und Layout-Zuordnung, `visible`, deutsche Übersetzungen, Hersteller,
  Eigenschaften und deren Zuordnung (dafür hat der MCP-Server keine Werkzeuge).

### Was noch fehlt

1. **`minScore` für Qwen3-Embedding:** Mit 0,5 findet die Versandfrage ihre Seite nicht, mit 0,4 schon.
   Vorschlag: Standard senken oder je Embedding-Modell kalibrieren (Entscheidung Henry).
2. **Modell und Kategorienamen:** Das Modell setzt den Kategorienamen zusätzlich als `term` („Zubehör“) und
   findet dann nichts. Möglich wären ein Hinweis in Prompt/Beschreibung („bei `category_ids` keinen
   Kategorienamen als `term`“) oder `term` auch in `get_facets` optional.
3. **Modell sucht nicht:** Nach `get_categories`/`get_facets` bleibt Ministral-3-14B oft stehen, statt
   `search_products` aufzurufen (N3); die Antwort behauptet dann, es gebe das Produkt nicht.
4. **Prompt-Regel Produktnamen/Preise im Text** weiterhin verletzt (N2, N4).
5. **„Neu“** ist keine Sortierung des Werkzeugs (nur nach Name ohne Begriff).
6. Headless-Sales-Channel: `failed`-Dokumente beim Anlegen von CMS-Seiten (N1).
7. Prüfung im Browser (Abschnitt „Im Browser prüfen“) mit dem neuen Inhalt steht aus.
