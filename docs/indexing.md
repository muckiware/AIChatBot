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
- Existiert der Sales Channel nicht mehr oder ist er inaktiv, passiert nichts; bestehende
  Dokumente bleiben liegen (Aufräumen in Task 2.7).- Fehlertexte des Endpoints werden gekürzt übernommen; ob der Endpoint Eingabetext in seiner
  Fehlermeldung zurückgibt, lässt sich nicht vollständig ausschließen.
