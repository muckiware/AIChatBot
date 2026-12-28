# Indexierung von CMS-Seiten (Task 2.6)

## Ablauf

1. `CmsWrittenSubscriber` lauscht auf `EntityWrittenContainerEvent` (nur Live-Version).
   Betroffene Seiten:
   - `cms_page`: Id direkt (auch Löschungen, damit der Indexer Orphans entfernt),
   - `cms_section` / `cms_block` / `cms_slot`: per DAL-Suche auf `cms_page` mit
     `sections.id`, `sections.blocks.id`, `sections.blocks.slots.id`
     (Fremdschlüssel `cms_slot.cms_block_id → cms_block.cms_section_id → cms_section.cms_page_id`,
     in 6.6 und 6.7 identisch).
2. Pro (Seite, Sales Channel) genau eine `IndexPageMessage` (`AsyncMessageInterface`) über den
   Message Bus. Es werden nur aktive Sales Channels berücksichtigt (`active = true`);
   der `PageIndexer` prüft das beim Laden des Kanals erneut.
3. `IndexPageHandler` (`#[AsMessageHandler]`) ruft `PageIndexer::index($pageId, $salesChannelId)`.
4. `PageIndexer`, je Sprache des Sales Channels (Assoziation `languages`, leer → `Defaults::LANGUAGE_SYSTEM`):
   - Seite mit `sections.blocks.slots` im Sprachkontext laden. Kontext:
     `new Context(new SystemSource(), [], Defaults::CURRENCY, [$languageId, Defaults::LANGUAGE_SYSTEM])`
     (Konstruktor in 6.6 und 6.7 gleich).
   - Seite fehlt oder hat keinen statischen Text → Dokument samt Chunks löschen.
   - `CmsTextExtractor` → `Chunker`; Positionen werden über alle Abschnitte fortlaufend neu vergeben.
   - `content_hash` = sha256 über Titel sowie Überschrift und Inhalt jedes Chunks.
   - Gleicher Hash, gleiches Modell, Status `indexed` → nur `updated_at` setzen.
   - Sonst Embeddings anfordern, dann in einer Transaktion Dokument upserten und
     `VectorStoreInterface::replaceDocument` ausführen.

## Felder in `ai_chat_document`

| Feld | Wert |
|---|---|
| `source_type` | `cms_page` |
| `source_key` | Seiten-Id (hex) |
| `title` | übersetzter Seitenname (mit Fallback auf die Systemsprache), max. 255 Zeichen |
| `url` | vorerst `NULL` |
| `embedding_model` | Modell aus der Konfiguration |
| `embedding_dims` | tatsächliche Vektorlänge |
| `error` | bei `failed`: `Kurzklassenname: Meldung`, max. 200 Zeichen, API-Key geschwärzt |

## Statuswerte

- `indexed`: Chunks und Vektoren aktuell, durchsuchbar.
- `failed`: kein Endpoint konfiguriert (`DomainException: Kein Embedding-Endpoint konfiguriert`)
  oder Fehler bei Embedding/Speicherung. Die Exception wird nicht weitergeworfen, die tägliche
  Auffrischung (Task 2.7) wiederholt. Ältere Chunks bleiben liegen, werden aber nicht gesucht.

## Konfiguration (`EmbeddingConfigProvider`, je Sales Channel)

`AiChatPlugin.config.llmBaseUrl` (Pflicht; Endpunkt-Regel wie beim Chat, `EndpointUrl` in
`docs/settings.md`, sonst `DomainException`), `llmApiKey` (''), `embeddingModel` (`bge-m3`),
`embeddingDimensions` (1024), `embeddingBatchSize` (16). Die Felder stehen in `config.xml` (Karte
„Endpunkt“), Präfix und Herleitung in `docs/settings.md`.

## Service-Registrierung

Repositories werden in `services.xml` explizit per Service-Id übergeben
(`<argument key="$cmsPageRepository" type="service" id="cms_page.repository"/>` und
`sales_channel.repository`) für `PageIndexer` und `CmsWrittenSubscriber`; alle übrigen
Argumente werden autowired. Das funktioniert unverändert in 6.6 und 6.7.

## Grenzen

- `CmsTextExtractor` liest `getConfig()`, also nur die Slot-Übersetzung der jeweiligen Sprache.
  Hat eine Sprache keine eigene Slot-Übersetzung, entsteht für sie kein Dokument
  (der Storefront zeigt dann den Text der Fallback-Sprache). Das ist gewollt: die Suche weicht
  über die Ausweichsprache aus (Design-Entscheidung D7).
- Gelöschte Sections/Blocks/Slots lassen sich nach dem Löschen keiner Seite mehr zuordnen;
  die Seite wird erst bei der nächsten Änderung oder der täglichen Auffrischung neu indexiert.
- Existiert der Sales Channel nicht mehr oder ist er inaktiv, indexiert der `PageIndexer` nichts.
  Dokumente gelöschter Sales Channels entfernt die tägliche Auffrischung; die inaktiver bleiben.
- Fehlertexte des Endpoints werden gekürzt übernommen; ob der Endpoint Eingabetext in seiner
  Fehlermeldung zurückgibt, lässt sich nicht vollständig ausschließen.

## Tägliche Auffrischung (Task 2.7)

Scheduled Task `aichat.index.refresh` (`IndexRefreshTask`, Intervall 86400 s), Handler
`IndexRefreshTaskHandler::run()`:

Orphans werden einmal je Lauf und vor dem Einplanen entfernt, unabhängig von Endpoint und
Aktivstatus des Sales Channels, damit keine Nachrichten für gelöschte Seiten entstehen:

1. **Gelöschte Sales Channels:** alle `sales_channel_id` aus `ai_chat_document` werden mit einer
   DAL-Abfrage auf `sales_channel.repository` geprüft (ohne Filter auf `active`). Existiert der
   Sales Channel nicht mehr, werden alle seine Dokumente (jeder `source_type`) samt Chunks gelöscht.
   **Inaktive** Sales Channels behalten ihre Dokumente; für sie wird nur nichts neu indexiert.
   **Gelöschte Seiten:** alle `source_key` mit `source_type = cms_page` werden mit einer
   DAL-Abfrage auf `cms_page.repository` geprüft. Dokumente ohne existierende Seite (auch
   ungültige Ids) werden samt Chunks gelöscht. Eine gelöschte Seite ist immer ein Orphan.
2. Je aktivem Sales Channel (`active = true`):
   - Kein Endpoint konfiguriert (`EmbeddingConfigProvider` wirft `DomainException`) → Kanal
     überspringen (Info-Log), nichts wird geändert oder eingeplant.
   - **Modellwechsel:** Dokumente mit Status `indexed` oder `failed`, deren `embedding_model`
     vom konfigurierten Modell abweicht, werden `stale`. Dokumente ohne Modell (`NULL`, nie
     erfolgreich indexiert) bleiben `failed`, werden aber trotzdem eingeplant.
     Das gilt für `source_type = cms_page` **und** `upload`.
   - **Neu einplanen:** je Seite mit Status `stale` oder `failed` genau eine
     `IndexPageMessage(pageId, salesChannelId)` (mehrere Sprachen = eine Nachricht).
   - **Uploads neu einbetten:** je Upload-Dokument mit Status `stale` sofort (ohne Queue)
     `DocumentIngestor::reembed($documentId, $salesChannelId)`: die gespeicherten Chunks aus
     `ai_chat_chunk` (Text, Überschrift, Position) werden mit der aktuellen Konfiguration neu
     eingebettet und über `VectorStoreInterface::replaceDocument` ersetzt; das Dokument wird
     `indexed` mit neuem `embedding_model`/`embedding_dims`. Die Originaldatei wird nicht gebraucht.
     Schlägt das fehl, bleibt das Dokument `stale` (mit seinen alten Chunks) und der nächste Lauf
     wiederholt.
3. **Protokoll:** eine Zeile in `ai_chat_index_run` mit `trigger_type = scheduled`,
   `processed` = Anzahl versendeter Nachrichten (je Seite und Sales Channel eine) plus Anzahl neu
   eingebetteter Uploads, `failed` = Anzahl Uploads, deren Neueinbettung fehlschlug,
   `started_at`, `finished_at` (UTC). Die Zahl der betroffenen Dokumentzeilen kann höher sein,
   weil es je Sprache eine Zeile gibt, aber nur eine Nachricht je Seite und Sales Channel.

Fehler beim Einplanen einer Seite, beim Löschen eines Orphans oder in einem Sales Channel werden
als Warnung geloggt (nur Ids und Exception-Klasse) und brechen den Lauf nicht ab.

Registrierung in `services.xml`: Task mit Tag `shopware.scheduled.task`, Handler mit Tag
`messenger.message_handler` (`handles` = Task-Klasse) und explizit übergebenen Repositories
(`scheduled_task.repository`, `sales_channel.repository`, `cms_page.repository`). Gilt
unverändert für 6.6 und 6.7.

Grenzen:

- Einträge in `ai_chat_document_file` gelöschter Sales Channels werden nicht entfernt (nur
  `ai_chat_document` und `ai_chat_chunk`).
- Neu angelegte Seiten, die noch kein Dokument haben, plant die Auffrischung nicht ein; das
  übernimmt `CmsWrittenSubscriber` (oder `ai-chat:index:rebuild`, siehe unten).

## Befehle und Dokumente (Task 2.8)

Alle Befehle verlangen `--sales-channel=<id>` (hex). Fehlt die Option, ist die Id kein
gültiges Hex-Format oder existiert der Sales Channel nicht, endet der Befehl mit Exit-Code 1.

| Befehl | Wirkung |
|---|---|
| `bin/console ai-chat:index:rebuild --sales-channel=<id>` | plant **alle** CMS-Seiten (`cms_page.repository`, kein Filter auf den Layout-Typ) je als `IndexPageMessage` ein; Ausgabe: Anzahl eingeplanter Seiten |
| `bin/console ai-chat:index:page <pageId> --sales-channel=<id>` | plant genau eine Seite ein; existiert sie nicht (oder ist die Id ungültig) → Fehlermeldung, Exit-Code 1 |
| `bin/console ai-chat:document:add <path> --sales-channel=<id> [--language=<id>]` | indexiert eine hochgeladene Datei sofort (synchron, ohne Message Queue); Sprache Standard `Defaults::LANGUAGE_SYSTEM` |
| `bin/console ai-chat:document:remove <sales-channel-id> <datei-hash oder Titel>` | entfernt ein hochgeladenes Dokument mit Chunks, Dateizeile und Datei (seit Task 5.6a, siehe unten); die Sales-Channel-Id ist hier ein Argument, geprüft wie `--sales-channel` |

Die beiden `index`-Befehle planen nur ein; indexiert wird beim Abarbeiten der Queue
(`messenger:consume`) durch den `PageIndexer`.

### `ai-chat:document:remove` (seit Task 5.6a, `DocumentRemover`)

- Gesucht wird nur unter `source_type = upload` im genannten Sales Channel; indexierte CMS-Seiten bleiben.
- 64 Zeichen Hex (Groß-/Kleinschreibung egal) = Datei-Hash (`source_key`): alle Dokumente dieser Datei,
  also auch die in anderen Sprachen.
- Sonst Titel (Dateiname ohne Endung, exakt). Trifft der Titel Dokumente verschiedener Dateien (zum
  Beispiel `faq.md` je Sprache mit anderem Inhalt), endet der Befehl mit Fehler und nennt die Hashes;
  gelöscht wird dann nichts.
- In **einer Transaktion**: Zeilen in `ai_chat_document_file`, Chunks und `ai_chat_document`
  (`DocumentWriter::delete()`). Erst nach dem Commit wird die Datei unter `files/aichat/` gelöscht, wenn
  keine Dateizeile mehr auf sie zeigt (gleiche Regel wie beim Ersetzen im `DocumentIngestor`).
- Kein Treffer → „Kein hochgeladenes Dokument mit diesem Hash oder Titel …“, Exit-Code 1.
- Ausgabe: je entferntem Dokument Titel, Sprache und Hash.

### Ablauf `ai-chat:document:add` (`DocumentIngestor`)

1. Datei prüfen: muss existieren und lesbar sein, Endung `.md` oder `.txt` (Groß-/Kleinschreibung
   egal), Inhalt UTF-8 (BOM wird ignoriert).
2. Abschnitte (`MarkdownTextExtractor`):
   - `.md`: jede Zeile mit `#`-Praefix (`#` bis `######`, gefolgt von Leerzeichen) beginnt einen
     Abschnitt mit dieser Überschrift; Text vor der ersten Überschrift ist ein Abschnitt ohne
     Überschrift. Zeilen in Code-Blöcken (```` ``` ````/`~~~`) sind nie Überschriften.
     Bereinigt werden HTML-Tags (`strip_tags`), Fett/Kursiv/Durchgestrichen, Inline-Code, Links und
     Bilder (nur der Text bleibt), Listenzeichen, Zitatzeichen und Trennlinien. Unterstriche in
     Wörtern (`snake_case`) bleiben. Kein vollständiger Markdown-Parser (keine Tabellen, keine
     Setext-Überschriften mit `===`).
   - `.txt`: ein Abschnitt ohne Überschrift; `#` bleibt Text.
3. `Chunker` wie bei CMS-Seiten, Positionen fortlaufend über alle Abschnitte.
4. Embeddings über `EmbeddingClientInterface` mit der Konfiguration des Sales Channels — **vor**
   jedem Schreibzugriff.
5. In **einer Transaktion**: Dokument upserten und Chunks ersetzen (`DocumentWriter::saveIndexed`
   → `VectorStoreInterface::replaceDocument`), Zeile in `ai_chat_document_file` ersetzen, zuletzt
   die Datei kopieren. Schlägt das Kopieren fehl, werden die Zeilen zurückgerollt.

| Feld `ai_chat_document` | Wert |
|---|---|
| `source_type` | `upload` |
| `source_key` | sha256 der Datei (Rohbytes) |
| `content_hash` | ebenfalls sha256 der Datei |
| `title` | Dateiname ohne Endung |
| `url` | `NULL` |
| `status` | `indexed` |

| Feld `ai_chat_document_file` | Wert |
|---|---|
| `file_name` | Dateiname mit Endung (max. 255 Zeichen) |
| `storage_path` | `files/aichat/<sha256>.<ext>`, relativ zum Shopware-Projektroot (`%kernel.project_dir%`); Zielordner wird angelegt |
| `mime` | `text/markdown` bzw. `text/plain` |
| `size` | Dateigröße in Bytes |

Ein Upload ist eindeutig je **(Sales Channel, Sprache, Dateiname)**; `source_key` bleibt der
Hash der Datei.

- Gleicher Name, gleicher Inhalt: kein zweites Dokument, Chunks und Datei-Metadaten werden ersetzt.
- Gleicher Name, anderer Inhalt: das vorhandene Dokument wird in derselben Transaktion samt
  Chunks und `ai_chat_document_file`-Zeilen gelöscht und durch das neue (neuer `source_key`)
  ersetzt. Die alte Datei unter `files/aichat/` wird **nach** dem Commit gelöscht, aber nur,
  wenn keine `ai_chat_document_file`-Zeile mehr auf sie zeigt (gleiche Datei in einem anderen
  Sales Channel oder einer anderen Sprache bleibt erhalten).
- Anderer Name: ein weiteres Dokument.
- Anderer Name, aber derselbe Inhalt wie ein vorhandener Upload im selben Scope: wegen des
  eindeutigen Schlüssels `(sales_channel_id, language_id, source_type, source_key)` gibt es kein
  zweites Dokument; das vorhandene übernimmt Titel und Dateiname der neuen Datei.

Fehler → Konsolenmeldung, Exit-Code 1, keine Zeilen und keine kopierte Datei:
ungültige Datei (fehlt, Endung, Kodierung, kein Text), kein Endpoint konfiguriert
(`Kein Embedding-Endpoint konfiguriert`), Endpoint nicht erreichbar oder fehlerhaft (Meldung des
Clients, API-Key geschwärzt). Unbekannte Fehler (z. B. Datenbank) zeigen nur die Exception-Klasse.

Grenzen:

- **PDF** wird nicht unterstützt (MVP: `.md`, `.txt`); eine PDF-Bibliothek wäre eine neue
  Abhängigkeit und ist offen.
- Nach einem Modellwechsel bettet die tägliche Auffrischung Upload-Dokumente aus ihren gespeicherten
  Chunks neu ein (siehe „Tägliche Auffrischung“).
- Es gibt noch keinen Befehl zum Entfernen eines Upload-Dokuments.
- `--language` wird nur auf das Hex-Format geprüft, nicht auf Existenz der Sprache.
