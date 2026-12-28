# Store-API-Route mit SSE (Task 5.2)

`POST /store-api/ai-chat` ist der Aufruf des Storefront-Widgets: eine Kundenfrage, ein Dialogzug
des Agenten, Antwort als Server-sent Events.

## Anfrage

Kopfzeilen wie bei jeder Store-API-Anfrage: `sw-access-key` (Pflicht), `Content-Type: application/json`,
optional `sw-context-token` und `sw-language-id`.

```json
{"sessionId": "0f8fad5bd9cb469fa16570867728950e", "message": "Welche Grills habt ihr unter 300 €?"}
```

| Feld | Regel |
|---|---|
| `sessionId` | vom Widget erzeugt: UUID mit Bindestrichen oder 32 Zeichen Hex (Groß-/Kleinschreibung egal) |
| `message` | Zeichenkette, nach `trim` 1 bis 2.000 Zeichen; die getrimmte Frage geht an den Agenten |

Fehlt etwas oder ist es ungültig (auch: leerer Body, Werte anderen Typs): HTTP 400 mit genau einem
`error`-Ereignis `INVALID_INPUT`. Ein Body, der kein gültiges JSON ist, wird bei
`Content-Type: application/json` schon vom Core abgewiesen (`JsonRequestTransformerListener`,
HTTP 400 als JSON-Fehler der Store-API, kein SSE).

## Ablauf (`AiChat\Store\AiChatRoute::load`)

1. Kundensprache über `CustomerLanguageResolver` und `AiChatSettings` des Sales Channels (Sprache und
   Anrede `addressForm` bestimmen die Meldungen der Fehler, seit Task 5.5 auch die von `INVALID_INPUT`).
2. Eingabe prüfen (`AiChatRequest::fromRequest`) → sonst `INVALID_INPUT`, 400.
3. `enabled` falsch oder kein gültiger Endpunkt → `DISABLED`.
4. `RateLimiter::isAllowedForSalesChannel(salesChannelId, rateLimitPerMinute)` (seit Task 5.6a), danach
   `RateLimiter::isAllowed(sessionId, clientIp)` → sonst `RATE_LIMIT` (siehe „Zwei Rate-Limits“).
5. `BudgetGuard::isExceeded(salesChannelId, dailyTokenBudget)` → sonst `BUDGET_EXCEEDED` mit eigenem Text
   (`AgentErrorCode::dailyBudgetMessage()`, seit Task 5.6a, siehe unten).
6. `ChatTurnRunner::start()`: `ChatLogger::startSession()`, dann `recentTurns(…, 6)` (vor dem Loggen
   der neuen Frage, damit sie nicht doppelt im Verlauf steht), dann die Frage als `user`-Nachricht.
7. `StreamedResponse`: im Callback `set_time_limit(0)`, dann `AgentLoop::run()`; jedes Ereignis geht
   sofort als SSE hinaus.
8. Nach dem Zug: Antworttext aus `done` als `assistant`-Nachricht (nur wenn Text da ist), `usage` aus
   dem abschließenden `done` **oder** `error` über `ChatLogger::addUsage()`, sobald Token verbraucht
   wurden (seit Task 5.3). So zählen auch Züge, die nach einem Modellaufruf mit `BUDGET_EXCEEDED` oder
   `PROVIDER_UNAVAILABLE` enden, für das Tagesbudget. Ein unerwarteter Fehler außerhalb der Schleife
   (Ersatz-`error` von `ChatTurnRunner`) kennt keinen Verbrauch und bucht nichts.

Schritte 2–5 schreiben nichts ins Chat-Log (keine Sitzung, keine Nachricht).

### Was der Agent bekommt (`AgentRequest`)

| Feld | Quelle |
|---|---|
| `language` | `CustomerLanguageResolver::resolve($context)` |
| `turns` | `ChatLogger::recentTurns()`: letzte sechs Nachrichten `user`/`assistant` mit gespeichertem Inhalt, älteste zuerst. Ohne `logMessages` leer (gewollt: kein Verlauf ohne Freigabe der Speicherung). |
| `message` | getrimmte Frage |
| `shopNotes` | `systemPrompt` der Einstellungen |
| `llmConfig` | `llmBaseUrl`, `llmApiKey`, `llmModel`, `temperature`; `maxTokens` 0; `timeout` = `timeBudgetSeconds` + 10 |
| `tools` | `AgentToolList`: `search_products`, `get_categories`, `get_facets`, `get_product`, `search_content` |
| `limits` | `maxSteps`, `timeBudgetSeconds`, `tokenBudget` = Tagesbudget minus heute verbrauchte Token, mindestens 1; ohne Tagesbudget (0) `AgentLimits::DEFAULT_TOKEN_BUDGET` (200.000) |

### Werkzeugaufrufe im Chat-Log

`ToolExecutor` gibt jeden Aufruf an einen `ToolCallRecorder` (`ToolCallRecord`: Name, Argumente,
Trefferzahl, Dauer in ms, Status). Für die Route bindet `ChatLogToolCallRecorder` ihn an Sitzung und
Frage des Zugs (`ChatLogger::logToolCall(sessionId, messageId, …)`). Argumente speichert `ChatLogger`
nur mit `logMessages`.

| Status | Bedeutung | Trefferzahl |
|---|---|---|
| `ok` | Ergebnis mit Daten | `total`, sonst Anzahl `items` |
| `empty` | Werkzeug fand nichts | 0 |
| `error` | Werkzeug meldete einen Fehler (`ToolResult::fromError`) | – |
| `invalid` | Argumente ungültig, Werkzeug nicht aufgerufen | – |
| `exception` | Werkzeug warf eine Exception | – |

Doppelte Aufrufe im selben Zug und `search_content` über dem Limit führt `ToolCallHandler` nicht
aus; sie stehen darum nicht in `ai_chat_tool_call`.

## Antwort

Kopfzeilen: `Content-Type: text/event-stream; charset=utf-8`, `Cache-Control: no-cache`,
`X-Accel-Buffering: no`. Je Ereignis:

```
event: token
data: {"t":"Wir haben "}

```

Nach jedem Ereignis werden Ausgabepuffer und System-Puffer geleert (`ob_flush()`, `flush()`).

| Ereignis | Daten | Wann |
|---|---|---|
| `token` | `{t}` | jedes Textstück des Modells |
| `products` | `{items: [ProductCard…]}` | `search_products` mit Treffern |
| `citations` | `{items: [{title, url}]}` | `search_content` mit Treffern |
| `done` | `{status, text, toolCalls, usage: {promptTokens, completionTokens}, sessionId}` | Ende ohne Fehler; `status` `ok`, `step_limit`, `time_limit`, `no_results` |
| `error` | `{code, message}`, aus der Agent-Schleife zusätzlich `usage: {promptTokens, completionTokens}` (bisheriger Verbrauch des Zugs, auch 0) | Ende mit Fehler; `message` kurz auf Deutsch (Locale `de*`, mit Sie oder Du nach `addressForm`) oder Englisch. Abweisungen der Route (Schritte 2–5) haben kein `usage` |

Jeder Strom endet mit genau einem `done` oder einem `error`.

### Zwei Rate-Limits (seit Task 5.6a)

Befund der End-to-End-Prüfung (`docs/e2e-checklist.md`, Prüfung 10 und offener Punkt 2): Der Endpunkt
(Mittwald) erlaubt je Schlüssel 30 Aufrufe pro Minute; darüber endete ein Zug mit `PROVIDER_UNAVAILABLE`.
Das bisherige Limit galt nur je Sitzung. Beide Limits nutzen dasselbe feste Fenster von 60 s in
`ai_chat_rate_limit` (eine Zeile je Schlüssel, Zählen und Prüfen in einer Transaktion mit `FOR UPDATE`):

| Limit | Schlüssel (`bucket_key`) | Grenze | Logzeile bei Ablehnung |
|---|---|---|---|
| je Sales Channel, zuerst | SHA-256 von `sales-channel\|<Sales-Channel-ID>` (keine IP) | `rateLimitPerMinute`, Standard 10; 0 = aus (es wird nichts gezählt) | `AiChat sales channel rate limit reached` |
| je Sitzung und IP | SHA-256 von `<Sitzungs-ID>\|<IP>` | 10 | `AiChat rate limit reached` |

Jede Anfrage zählt im Sales Channel, auch wenn sie danach am Sitzungslimit scheitert; eine am
Sales-Channel-Limit abgelehnte Anfrage zählt in der Sitzung nicht. Ein Zug braucht ein bis vier
Modellaufrufe plus je `search_content` ein Embedding; 25 Fragen je Minute (Standard bis Task 5.6b)
konnten darum über 30 Aufrufe liegen. Seit Task 5.6b ist der Standard 10 (10 bis 40 Modellaufrufe je
Minute). Er begrenzt die Last, garantiert aber nicht, dass das Endpunkt-Limit nie greift. Bei Standard 10
fallen beide Grenzen zusammen: Fragt nur eine Sitzung, greift das Limit des Sales Channels zuerst.

### Fehlercodes und Statuscodes

| Code | HTTP | Herkunft |
|---|---|---|
| `INVALID_INPUT` | 400 | Route, vor allem anderen |
| `DISABLED` | 200 | Route: `enabled` aus oder kein gültiger Endpunkt (`EndpointUrl`) |
| `RATE_LIMIT` | 200 | Route: mehr als `rateLimitPerMinute` (Standard 10) Anfragen im Sales Channel oder mehr als 10 je Sitzung und IP in 60 s |
| `BUDGET_EXCEEDED` | 200 | Route (Tagesbudget erreicht) oder Agent (Tokenbudget des Zugs verbraucht) |

**Zwei Texte für `BUDGET_EXCEEDED` (seit Task 5.6a):** Befund der End-to-End-Prüfung (`docs/e2e-checklist.md`,
Prüfung 8): „Bitte stellen Sie eine neue, kürzere Frage“ passt nicht zum Tagesbudget, dort hilft eine
kürzere Frage nicht. Der Code im Ereignis bleibt in beiden Fällen `BUDGET_EXCEEDED`, die Meldung unterscheidet sich:

| Fall | Herkunft | Deutsch (Sie / Du) | Englisch |
|---|---|---|---|
| Tagesbudget verbraucht | Route vor dem Zug, `AgentErrorCode::dailyBudgetMessage()` | „Das Tageslimit für den Assistenten ist erreicht. Bitte versuchen Sie es morgen wieder.“ / „… Bitte versuch es morgen wieder.“ | „The daily limit of the assistant has been reached. Please try again tomorrow.“ |
| Tokenbudget des Zugs erschöpft | Agent-Schleife, `AgentErrorCode::BudgetExceeded->message()` | „Diese Anfrage ist zu umfangreich geworden. Bitte stellen Sie eine neue, kürzere Frage.“ / „… Bitte stell …“ | „This request has become too large. Please ask a new, shorter question.“ |
| `PROVIDER_UNAVAILABLE` | 200 | Agent: Modellaufruf gescheitert; Route: unerwarteter Fehler während des Zugs |

Ohne oder mit falschem `sw-access-key` antwortet die Store-API selbst (JSON-Fehler, kein SSE).

## Logs

Ins PSR-Log kommen nur Ereigniscode (`AiChat request rejected`, `AiChat agent turn …`), Werkzeugname,
Dauer, Treffer und Exception-Klassen; nie Frage, Antwort, Sitzungs-ID, IP oder Schlüssel.

### Anfragen an Modell- und Embedding-Endpunkt (seit Task 5.6a)

Herkunft: `docs/e2e-checklist.md`, Prüfung 10 und offener Punkt 8. `MuckiLogPlugin` dekoriert
`Symfony\Contracts\HttpClient\HttpClientInterface` (`HttpClientLoggerDecorator`, `decoration-priority="500"`)
und schreibt URL, Kopfzeilen und **Body** jeder Anfrage nach `var/log/outbound-http.muwa.log`. Der
Embedding-Client bekam diesen Alias per Autowiring; so standen Suchanfragen aus Kundenfragen im Log. Der
Chat-Client nutzte den Dienst `http_client` direkt und stand dort nicht, aber im Kanal `http_client` von
`dev.log` (nur URLs).

- **Eigener HTTP-Client:** Beide Clients bekommen den Dienst `aichat.http_client`, erzeugt mit
  `Symfony\Component\HttpClient\HttpClient::create()` (`services.xml`). Dekoratoren hängen an Dienst-IDs
  (`http_client`, `HttpClientInterface`); dieser Dienst hat keine. Das reicht für MuckiLogPlugin, ohne es
  zu ändern. Es entfallen damit auch die Einträge im Kanal `http_client` von `dev.log` und
  framework-weite Optionen von `http_client` (z. B. `framework.http_client.default_options`); Zeitlimits
  setzt das Plugin je Anfrage selbst.
- **Eigene Logzeile** (`EndpointRequestLog`, Level info) je HTTP-Anfrage, auch bei Fehler oder Abbruch:

  ```
  AiChat endpoint request service=llm host=llm.aihosting.mittwald.de status=200 durationMs=424 promptTokens=1507 completionTokens=15 toolCalls=1 finishReason=tool_calls aborted=no
  AiChat endpoint request service=embedding host=llm.aihosting.mittwald.de status=200 durationMs=60 inputs=1
  ```

  Dieselben Werte stehen im Kontext (`service`, `host`, `status`, `durationMs`, …), in der Meldung zusätzlich,
  weil `dev.sw.log` den Kontext nicht ausgibt. `status` 0 = Transportfehler; ohne vollständige Antwort
  stehen die Token als `-` (`null`). `aborted=yes`: Der Strom wurde vor seinem Ende abgebrochen (Zeitlimit
  des Zugs), siehe unten. Nie im Log: Pfad der URL, Body, Frage, Antwort, Modellname, Schlüssel.
- Nachweis am Entwicklungsshop (Task 5.6a): eine Inhaltsfrage über die Route (Chat, Embedding, Chat)
  ergab drei Zeilen in `var/log/dev.sw.log`; `outbound-http.muwa.log` (bei aktivem `activeHttpLogging`)
  und `dev.log` erhielten keinen Eintrag für den Endpunkt.

### Token bei Abbruch durch das Zeitlimit (Task 5.6a)

Endet ein Modellaufruf durch das Zeitlimit des Zugs (`time_limit`), bucht die Route dessen Token nicht.
Der Endpunkt liefert den Verbrauch nur im letzten Chunk des Stroms (`stream_options.include_usage`,
`choices: []` mit `usage`, nach dem Chunk mit `finish_reason`). Das Zeitlimit greift im Token-Callback
(`AgentLoop::checkTime()`), der Client hört dann auf zu lesen und bricht die Antwort ab
(`AgentTimeLimitReached`); bis dahin ist kein `usage` angekommen. Weiterlesen bis zum Ende würde das
Zeitlimit aushebeln, eine Schätzung ist nicht erwünscht. Darum gilt: Die Token der vorher vollständig
beendeten Aufrufe des Zugs werden gebucht (`done.usage`), die des abgebrochenen nicht; die Logzeile des
Aufrufs zeigt `aborted=yes` ohne Token. In der End-to-End-Prüfung fehlten so etwa 1.500 Token
(2.918 statt etwa 4.400). Das Tagesbudget kann dadurch um den Verbrauch abgebrochener Aufrufe
überschritten werden.

## Registrierung (6.6 und 6.7)

- **Route:** `src/Resources/config/routes.xml`. `Shopware\Core\Framework\Bundle::configureRoutes()` lädt
  `Resources/config/routes.{xml,php,yaml}` jedes aktiven Plugins (6.6 `Bundle.php:66-76`, 6.7
  `:79-96`; aufgerufen aus `Kernel::configureRoutes()`); die Plugin-Klasse braucht dafür nichts.
  6.7 meldet XML-Routen als veraltet (Entfernung 6.8, Hinweis „Migrate … to PHP format“), lädt sie aber.
  `_routeScope` steht als Liste (`<list><string>store-api</string></list>`), weil der Core über die
  Scopes iteriert (`RouteScopeListener`, `CoreSubscriber`).
- **Kontext:** Der Controller ist ein öffentlicher Dienst mit Tag `controller.service_arguments`;
  `SalesChannelContext` kommt über `SalesChannelContextValueResolver` aus dem Request (vom
  `sw-access-key` aufgelöst), wie bei den Store-API-Routen des Cores.
- **Streaming:** `StreamedResponse` (`SseWriter::response()`); der Callback läuft erst beim Senden.
  `ChatTurnRunner::start()` gibt einen Erzeuger `Closure(EventWriter): void` zurück; `SseWriter` erfüllt
  die Schnittstelle `EventWriter` (`write(AgentEvent)`). So nutzt das Kommando `ai-chat:eval:run` denselben
  Runner ohne HTTP mit einem eigenen Schreiber (`TurnRecorder`, seit Task 3.7, siehe `docs/evaluation.md`).
- **Test:** `LlmClientInterface` ist ein öffentlicher Alias, damit der Testkernel ihn vor dem ersten
  Aufbau der Route durch einen Fake ersetzen kann (`AiChatRouteTest`, frischer Kernel je Testklasse).

Ob der Strom im echten Storefront-Server Stück für Stück ankommt (Prüfpunkt S2), prüft Task 5.4.

## Streaming im Betrieb: Webserver darf nicht puffern (seit Task 5.6a)

Herkunft: End-to-End-Prüfung, `docs/e2e-checklist.md` („Wichtigster Befund vorab“ und Prüfung 11). Im
DDEV-Standard (Apache mit PHP-FPM) kamen alle Ereignisse eines Zugs gleichzeitig am Ende an, obwohl das
Plugin nach jedem Ereignis `ob_flush()` und `flush()` aufruft. Ursache ist der Webserver, nicht das Plugin.

- **Apache mit PHP-FPM** (`mod_proxy_fcgi`, z. B. `SetHandler "proxy:unix:/run/php-fpm.sock|fcgi://localhost"`):
  Ohne `flushpackets` puffert der Proxy die ganze Antwort; der Kunde sieht den Text erst am Stück am Ende.
  Abhilfe in der Apache-Konfiguration (Name des Proxy-Workers wie im `SetHandler`):

  ```apache
  <Proxy "fcgi://localhost">
      ProxySet flushpackets=on
  </Proxy>
  ```

  Mit dieser Option kamen die Ereignisse in der Prüfung einzeln an (etwa 10 ms Abstand). Das Plugin kann
  das nicht selbst setzen; es ist Sache des Betreibers bzw. Hosters.
- **nginx** (als Proxy oder mit `fastcgi_pass`): wertet die Kopfzeile `X-Accel-Buffering: no` aus, die das
  Plugin bei jeder Antwort setzt; weitere Einstellungen sind dafür nicht nötig. Apache ignoriert diese Kopfzeile.
- Weitere Puffer davor (CDN, Load Balancer, Komprimierung über `mod_deflate`) dürfen `text/event-stream`
  ebenfalls nicht puffern.
