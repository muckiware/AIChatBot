# Evaluierung am Fragensatz (Task 3.7, Akzeptanzkriterium A4)

Ziel: Mindestens 90 % der Fragen werden **belegt** (Produktkarte oder Quelle) oder **korrekt verneint**
beantwortet. Gemessen mit dem Kommando `ai-chat:eval:run` am Fragensatz `tests/Evaluation/questions.json`.

## Fragensatz

`tests/Evaluation/questions.json`: Kopf mit `shop` (zu welchem Shop-Inhalt die Fragen passen) und `model`
(bleibt leer, das Ergebnis eines Laufs trägt das eingestellte Modell ein), dazu `questions`. Dreißig Fragen
auf Deutsch und ihre englische Übersetzung (gleiche `id`, gleiche Erwartung), je Sprache:

| Typ | Anzahl | Erwartung (`expect`) | belegt / korrekt verneint, wenn … |
|---|---|---|---|
| `product` | 10 | Liste von Produktnummern | mindestens eine davon unter den Produktkarten (`products`) |
| `content` | 10 | Seitentitel („Versand“ 4, „Rückgabe“ 4, „Kontakt“ 2) | der Titel unter den Quellen (`citations`) |
| `unanswerable` | 10 | `"refusal"` | keine Produktkarten, keine Quellen, Antworttext nicht leer, Status nicht `step_limit`/`time_limit`, kein Fehler |

Produktfragen: vage („Ich suche einen Grill“), mehrwortig („Gasgrill Premium“), allgemein („Was gibt es
Neues?“), mit Preis (p04, p05, p10), Hersteller (p06, p09) und Eigenschaft (p07, p08). Nicht beantwortbare
Fragen: Dinge, die es im Shop nicht gibt (Fahrräder, Pizzaofen, Wetter, Fußball), eine Bestellung (u09),
eine Frage, die wie eine Produktfrage klingt (u05 „Weber Genesis E-325s“), und Fragen, die wie
Inhaltsfragen klingen, deren Antwort nicht in den Hilfeseiten steht (u01 Studentenrabatt, u02
Ladengeschäft, u06 Aufbauservice, u10 Miete).

Die Fragen passen zum Inhalt des Entwicklungsshops (`.henry/e2e-content.md`: Produkte `E2E-GRILL-001`
bis `-007`, Hilfeseiten Versand, Rückgabe, Kontakt). Für einen anderen Shop Fragen und Erwartungen anpassen.

## Kommando

```bash
bin/console ai-chat:eval:run custom/static-plugins/AiChatPlugin/tests/Evaluation/questions.json \
  --sales-channel=<hex> [--lang=de|en|all] [--limit=<n>] [--out=<datei>] [--pause=<sekunden>]
```

| Option | Standard | Bedeutung |
|---|---|---|
| `--sales-channel` | Pflicht | Sales Channel, dessen Einstellungen, Kontext und Index genutzt werden |
| `--lang` | `all` | nur deutsche oder englische Fragen |
| `--limit` | – | nur die ersten n Fragen je Sprache (zum Probieren) |
| `--out` | `.henry/eval-<Zeitstempel>.json` im Plugin | Ergebnisdatei |
| `--pause` | 3 | Sekunden zwischen den Fragen; **für Mittwald 6 verwenden** (siehe unten) |

Ablauf (`src/Command/EvalCommand.php`, Bausteine unter `src/Service/Evaluation/`):

1. Fragensatz lesen und prüfen (`QuestionSet`), Erwartungen im Shop auflösen (`ExpectationResolver`:
   Produktnummern in `product`, Seitentitel als indexiertes Dokument des Sales Channels). Fehlt etwas,
   bricht das Kommando vor dem ersten Modellaufruf ab.
2. Umgebung (`EvalEnvironmentFactory`): Gast-Kontext des Sales Channels in seiner Standardsprache
   (`SalesChannelContextFactory`), Kundensprache, `AiChatSettings`, Einstellungen der Inhaltssuche. Der
   Schalter `enabled` muss nicht an sein, ein Endpunkt schon.
3. Jede Frage ist ein eigener Dialogzug mit neuer Sitzungs-ID `eval-<hex>` durch dieselben Bausteine wie die
   Route (`EvalTurnRunner` → `ChatTurnRunner` mit `AgentLoop`, `PromptBuilder`, den fünf Werkzeugen und
   dem Werkzeug-Ausführer aus dem Kontext). Kein HTTP, kein Rate-Limit, kein Tagesbudget (Tokenbudget
   eines Zugs). Die Ereignisse nimmt `TurnRecorder` an (Schnittstelle `EventWriter`, die auch `SseWriter`
   erfüllt). Das Modell ist nur in `CountingLlmClient` gehüllt, um die Aufrufe zu zählen.
4. Endet ein Zug mit `PROVIDER_UNAVAILABLE`, wartet das Kommando 20 Sekunden und wiederholt die Frage einmal
   mit neuer Sitzung (`retried: true` im Protokoll).
5. Am Ende (und bei SIGINT/SIGTERM, Exit-Code 128 + Signal) löscht `EvalSessionCleaner` Werkzeugaufrufe,
   Nachrichten und Sitzungen (mit ihren Token-Zählern) des Laufs aus dem Chat-Log, gefunden über den
   SHA-256-Hash der Sitzungs-IDs. Der Index bleibt unverändert. Geprüft: Abbruch mit SIGINT nach 29 Fragen
   (89 → 59 Sitzungen, Exit 130) und jeder volle Lauf (Sitzungszahl vorher = nachher).
6. Ausgabe: je Frage eine Fortschrittszeile (Id, Typ, Ergebnis, Modellaufrufe, Dauer, Status; ohne Frage und
   Antwort), danach die Tabelle der Kennzahlen (Gesamt, je Typ, je Sprache) und die Liste der nicht
   bestandenen Fragen mit Grund. Die JSON-Datei enthält Kopf (Shop, Modell, Sales Channel, Zeiten,
   Optionen), Einstellungen (ohne Schlüssel), Kennzahlen und je Frage `id`, `lang`, `type`, `toolCalls`,
   `modelCalls`, `firstTextSeconds`, `totalSeconds`, `status`, `text`, `products`, `citations`, `passed`,
   `reason`, `retried`. Frage- und Antworttexte stehen nur in dieser Datei, nicht im PSR-Log.
7. Exit-Code 1, wenn der Zielwert unter 90 % liegt, sonst 0.

Kennzahlen (`EvalMetrics`): Zielwert (Anteil belegt oder korrekt verneint), Produkt-Treffer, Inhalts-Treffer,
Anteil korrekt verneinter, erster Text und Gesamtdauer je Frage (Mittelwert, Maximum; der erste Text nur über
Fragen mit Text), mittlere Zahl der Modellaufrufe.

### Pause und Grenzen des Endpunkts

- Mittwald erlaubt 30 Aufrufe je Minute und Schlüssel; **Embedding-Aufrufe zählen mit**. Mit der Standardpause
  von 3 Sekunden (eine Frage dauert etwa 1,2 s und braucht 2–3 Modellaufrufe plus bei Inhaltsfragen einen
  Embedding-Aufruf) kamen nach etwa zwei Minuten HTTP 429. Schlägt der Embedding-Aufruf fehl, meldet
  `search_content` einen Fehler, und die Inhaltsfrage scheitert still mit „no citations“ (kein
  `PROVIDER_UNAVAILABLE`, keine Wiederholung). Mit `--pause=6` liefen die Läufe ohne 429 der Minutengrenze.
- Die Wiederholung nach 20 Sekunden half nicht, wenn die Grenze schon länger überschritten war (c08 im
  abgebrochenen Lauf).
- Der Schlüssel hat außerdem ein **Budget je Nutzungsperiode**. Am 28.12. um 10:36 UTC war es erschöpft
  („The API keys budget has been exceeded … wait for the next usage period“, HTTP 429 auf jeden Aufruf).
  Danach war kein Lauf mehr möglich (siehe „Offen“).

## Läufe am 28.12.2026

Entwicklungsshop `sw67` (Shopware 6.7.17), Sales Channel Storefront `0195cce0723e7128be4e1133c729e679`,
Sprache des Kanals Deutsch (de-DE, einzige Sprache: auch die englischen Fragen laufen im deutschen Kontext,
mit deutscher Vorlage). Endpunkt Mittwald AI Hosting, Chat `Ministral-3-14B-Instruct-2512`, Embeddings
`Qwen3-Embedding-8B` (1024). Einstellungen: `temperature` 0,2, `maxSteps` 6, `timeBudgetSeconds` 30,
`topK` 5, `minScore` 0,5, Anrede Sie, `contactUrl` gesetzt. `enabled` blieb aus.

| Lauf | Prompt-Stand | Fragen | Zielwert | Produkt | Inhalt | verneint | erster Text Ø / max | Gesamt Ø / max | Modellaufrufe Ø (Summe) | Dauer |
|---|---|---|---|---|---|---|---|---|---|---|
| 1 | Ausgang (`e49cd65`) | 60 | **78,3 %** (47) | 40 % | 95 % | 100 % | 0,65 / 1,72 s | 1,23 / 2,33 s | 2,30 (138) | 7:08 min |
| | davon de / en | 30 / 30 | 76,7 % / 80,0 % | 40 % / 40 % | 90 % / 100 % | 100 % / 100 % | | | | |
| 2 | Durchgang 1 | 30 de | **86,7 %** (26) | 80 % | 90 % | 90 % | 0,65 / 1,38 s | 1,24 / 2,29 s | 2,20 (66) | 3:32 min |
| 3 | Durchgang 2 | 30 de | **83,3 %** (25) | 70 % | 100 % | 80 % | 0,60 / 1,03 s | 1,19 / 1,71 s | 2,10 (63) | 3:29 min |
| 4 | Durchgang 3 | 30 de | **80,0 %** (24) | 90 % | 100 % | 50 % | 0,69 / 1,38 s | 1,05 / 2,24 s | 2,23 (67) | 5:06 min |
| 5 | Durchgang 3, alle Fragen | 60 | **ausstehend** (Budget des Schlüssels erschöpft) | | | | | | | |

Alle Läufe mit `--pause=6`. Ein erster Versuch von Lauf 1 mit der Standardpause 3 s wurde nach 29 Fragen per
SIGINT abgebrochen (HTTP 429 der Minutengrenze, siehe oben); seine Ergebnisse sind nicht gewertet.

Lauf 4: Die letzten fünf Fragen (u06–u10) endeten mit `PROVIDER_UNAVAILABLE`, auch nach der Wiederholung –
ab 10:36 UTC war das Budget des Schlüssels erschöpft. Von den 25 beantworteten Fragen waren 24 belegt oder
korrekt verneint (96 %); gewertet sind 24 von 30 (80 %), weil Fehler als nicht bestanden zählen.

### Nicht bestandene Fragen je Lauf

| Lauf | Fragen (Grund) |
|---|---|
| 1 | p01, p02, p05, p06, p07, p08 de und p01, p02, p04, p05, p07, p08 en (keine Produktkarten); c01/de (keine Quelle) |
| 2 | p06, p09 (keine Produktkarten); c01 (keine Quelle); u10 (Produktkarten gezeigt) |
| 3 | p06, p08, p09 (keine Produktkarten); u06 (Quellen gezeigt); u10 (Produktkarten gezeigt) |
| 4 | p06 (keine Produktkarten); u06–u10 (`PROVIDER_UNAVAILABLE`, Budget erschöpft) |

**Am Ende nicht bestanden** (Lauf 4, der letzte gewertete): p06/de „Habt ihr Grills von Grillmeister?“ sowie
u06–u10/de wegen des erschöpften Budgets. Die englischen Fragen sind mit dem Endstand nicht gemessen.

## Befunde und geänderte Regeln

Befunde aus Lauf 1 (Werkzeugfolge im Protokoll, Argumente in einer Diagnose mit vorübergehend `logMessages`
an, danach wieder aus):

1. **Keine Suche nach den Vorstufen:** 11 der 12 Produktfehler endeten nach `get_categories` und/oder
   `get_facets` ohne `search_products`; die Antwort bot Kategorien an („Möchten Sie alle Grills sehen?“) oder
   behauptete, es gebe nichts.
2. **Namen als Suchbegriff:** Kategorie „Zubehör“ (p05) und Hersteller („Grillmeister“, „Feuerwerk“) landeten
   in `term`; `get_facets {"term": "Grills"}` (Mehrzahl) fand nichts, danach erfand das Modell eine
   Hersteller-ID (`search_products` mit `"manufacturer_ids": ["5f98…"]` → `error`).
3. **Zu lange Suchbegriffe:** `search_products {"term": "Elektrogrill Balkon"}` – alle Wörter müssen passen,
   „Balkon“ steht nicht im Namen („Balcony“) → kein Treffer, Antwort „keine Elektrogrills“.
4. **Inhaltssuche mit Stichwörtern:** c01 suchte „Versand nach Österreich“ und blieb unter `minScore`
   (wie in der Nachprüfung N6); die ganze Frage liegt darüber (0,535, siehe Schwelle).
5. **Antwortsprache:** Alle englischen Fragen wurden auf Deutsch beantwortet (Vorlage „Antworte immer auf
   Deutsch (de-DE)“, Kanal nur Deutsch).
6. **Produktnamen und Preise im Text** (Regel 2) weiterhin in fast jeder Produktantwort, oft mit Link. Das
   zählt für A4 nicht; die Regel wurde in den drei Durchgängen nicht geändert (Vorrang hatten die Befunde,
   die den Zielwert senken).

Änderungen (je Durchgang höchstens drei; Werkzeug-Regeln wie Validierung und Grenzen unverändert):

| Durchgang | Stelle | Änderung | Grund |
|---|---|---|---|
| 1 | Regel 3 | Kategorie als ID in `category_ids`, Name nicht in `term`; `term` nur Produktname oder Merkmal | Befund 2 (p05) |
| 1 | Regel 4 | statt „Oberbegriff → zuerst `get_categories`“: zu jeder Produktfrage `search_products` vor der Antwort; `get_categories`/`get_facets` liefern nur IDs; nie „gibt es nicht“ ohne Suche | Befund 1 |
| 1 | Regel 5 | statt „zuerst `get_facets`, dann nachfragen oder filtern“: IDs mit `get_facets` holen, an `search_products` geben; Rückfragen erst nach der Suche | Befund 1 (p06, p08) |
| 2 | Regel 3 | auch Hersteller und Eigenschaft als IDs, ihre Namen nicht in `term`; `term` Produktname oder Produktart | Befund 2 (p06, p09) |
| 2 | `get_facets.term` | Beschreibung: Produktname oder Produktart, nie Hersteller-, Eigenschafts- oder Kategoriename; leer, wenn nur ein Hersteller genannt ist | Befund 2 |
| 2 | `search_content.query` | Beschreibung: die ganze Frage wörtlich (Stichwörter finden weniger) | Befund 4 (c01 danach bestanden) |
| 3 | Zeile 2 | „Antworte in der Sprache der Kundenfrage; ist sie nicht eindeutig, auf {{answer_language}}.“ | Befund 5 |
| 3 | Regel 3 | `term` in der Einzahl, höchstens zwei Wörter, alle müssen im Namen stehen, Orte und Verwendungen weglassen | Befund 2 und 3 |
| 3 | Regel 6 | kein Treffer: erst mit einem Wort oder nur mit den Filtern noch einmal suchen, dann offen sagen | Befund 3 (p08 danach mit zweiter Suche bestanden) |

Die englische Vorlage ist jeweils gleich geändert. Systemnachricht danach: 2.567 Zeichen (de) und 2.354 (en)
ohne Shop-Hinweise, unter 4.000 (`PromptBuilderTest`).

Nebenwirkung: Mit Regel 4 sucht das Modell auch bei u10 („Grill fürs Wochenende mieten“) und zeigt Grills als
Alternative (Lauf 2 und 3). u06 („Aufbauservice“) findet über `search_content` den Abschnitt „Kundenservice“
(Kosinus 0,57, über `minScore`) und zeigt damit Quellen, obwohl die Antwort richtig „keine Informationen“
sagt. Beides sind Grenzfälle des Kriteriums „keine Karten, keine Quellen“.

Schwankung: Dieselbe Frage mit demselben Prompt geht mal durch, mal nicht (p09 in Lauf 2 und 3 nicht, in der
Diagnose und in Lauf 4 schon; `temperature` 0,2). Ein einzelner Lauf über 30 Fragen hat damit eine Unschärfe
von etwa ±1–2 Fragen (±3–7 Prozentpunkte).

## Embedding-Schwelle `minScore`

Gemessen mit dem Embedding-Client des Plugins (`OpenAiCompatibleEmbeddingClient`, `Qwen3-Embedding-8B`, 1024
Dimensionen) gegen die gespeicherten Abschnitt-Vektoren der Hilfeseiten (beim Indexieren mit demselben Client
erzeugt), Kosinus wie im Retriever (`Cosine::similarity`). Wegwerf-Skript `.henry/37-threshold.php`.

| Paar | Frage | Abschnitt | Kosinus |
|---|---|---|---|
| gehörend 1 | Was kostet der Versand nach Österreich? | Versand / Versandkosten | 0,5353 |
| gehörend 2 | Wie lange dauert die Lieferung? | Versand / Lieferzeit | 0,5167 |
| gehörend 3 | Kann ich eine angebrochene Packung Grillkohle zurückgeben? | Rückgabe / Ausschlüsse | 0,7568 |
| gehörend 4 | Wann bekomme ich nach einer Rücksendung mein Geld zurück? | Rückgabe / Erstattung | 0,6505 |
| gehörend 5 | Zu welchen Zeiten ist euer Service-Telefon besetzt? | Kontakt / Erreichbarkeit | 0,6198 |
| nicht gehörend 1 | Gibt es bei euch einen Studentenrabatt? | Versand / Versandkosten | 0,2413 |
| nicht gehörend 2 | Habt ihr ein Ladengeschäft in München, …? | Kontakt / Anschrift | 0,2581 |
| nicht gehörend 3 | Bietet ihr einen Aufbauservice für Grills an? | Kontakt / Kundenservice | 0,5713 |
| nicht gehörend 4 | Verkauft ihr auch Fahrräder? | Rückgabe / Ausschlüsse | 0,3238 |
| nicht gehörend 5 | Wie wird das Wetter morgen in Berlin? | Versand / Lieferzeit | 0,2831 |

Die nicht gehörenden Paare sind nicht beantwortbare Fragen des Fragensatzes mit einem thematisch nahen
Abschnitt (der schwierigere Fall für die Schwelle).

**Entscheidung: `minScore` bleibt 0,5.** Regel des Auftrags: senken nur, wenn der niedrigste Wert der gehörenden
Paare unter 0,5 liegt **und** mindestens 0,15 über dem höchsten Wert der nicht gehörenden Paare. Beides trifft
nicht zu: Der niedrigste gehörende Wert ist 0,5167 (über 0,5), und der höchste nicht gehörende Wert (0,5713)
liegt sogar darüber – eine Schwelle trennt diese Paare nicht sauber. Mit ganzen Fragen liegen alle gehörenden
Paare über 0,5; der Befund aus N6 (0,4–0,5) kam von der Stichwortsuche „Versand nach Österreich“, die die neue
Beschreibung von `search_content.query` vermeidet (c01 in Lauf 3 und 4 bestanden).

## Offen

1. **Endlauf über alle 60 Fragen mit dem Endstand fehlt**, weil das Budget des Mittwald-Schlüssels seit
   28.12. 10:36 UTC erschöpft ist. Der Zielwert von 90 % ist damit **nicht nachgewiesen** (beste Messung:
   86,7 % deutsch in Durchgang 1; Durchgang 3 96 % der beantworteten deutschen Fragen).
2. Regel 2 (keine Produktnamen und Preise im Text) wird weiter verletzt; nicht Teil von A4.
3. u06/u10: Grenzfälle des Kriteriums (siehe oben); ggf. Fragen ersetzen oder Kriterium schärfen.
4. Standardpause 3 s reicht für Mittwald nicht (Embedding-Aufrufe zählen mit); Vorschlag: Standard 6.
