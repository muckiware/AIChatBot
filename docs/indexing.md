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

`AiChat.config.llmBaseUrl` (Pflicht), `llmApiKey` (''), `embeddingModel` (`bge-m3`),
`embeddingDimensions` (1024), `embeddingBatchSize` (16). Die Felder folgen in Task 5.1 (`config.xml`).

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
   - **Neu einplanen:** je Seite mit Status `stale` oder `failed` genau eine
     `IndexPageMessage(pageId, salesChannelId)` (mehrere Sprachen = eine Nachricht).
3. **Protokoll:** eine Zeile in `ai_chat_index_run` mit `trigger_type = scheduled`,
   `processed` = Anzahl versendeter Nachrichten (je Seite und Sales Channel eine), `failed = 0`,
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
  übernimmt `CmsWrittenSubscriber`.
