# Werkzeuge für den Agenten

## Vertrag

Jedes Werkzeug implementiert `AiChat\Service\Tools\ToolInterface`:

| Methode | Zweck |
|---|---|
| `name(): string` | Eindeutiger Funktionsname für das Modell, z. B. `search_products` (Buchstaben, Ziffern, `_`). |
| `description(): string` | Kurze, eindeutige Beschreibung **auf Englisch** (geht an das Modell). |
| `parameters(): array` | JSON-Schema der Argumente: `type: object`, `properties`, `required`, optional `additionalProperties`. |
| `execute(array $arguments, SalesChannelContext $context): ToolResult` | Führt das Werkzeug aus. Die Argumente sind bereits mit `ToolArgumentValidator` geprüft. |

Ergebnis ist ein `ToolResult` (final readonly):

- `ToolResult::fromData(array $data, bool $isEmpty = false)` – Daten für das Modell; `isEmpty: true`,
  wenn die Suche nichts gefunden hat (der Agent kann dann anders antworten, statt etwas zu erfinden).
- `ToolResult::fromError(string $error)` – kurze englische Fehlermeldung für das Modell, `data` ist leer.

## Unterstützte Schema-Teilmenge (`ToolArgumentValidator`)

`validate(array $schema, array $arguments): ?string` gibt `null` zurück, wenn alles passt, sonst die
erste gefundene Fehlermeldung. Reihenfolge: erst alle Pflichtfelder, dann die Felder in der
Reihenfolge von `properties`.

| Schlüssel | Verhalten |
|---|---|
| `required` | Fehlt das Feld oder ist es `null` → `Missing required argument "x".` |
| `type: string` | nur PHP-String |
| `type: integer` | `int` oder ganzzahliger `float` (`5.0` ok, `5.5` und `"5"` nicht) |
| `type: number` | `int` oder `float` (kein String, kein Bool) |
| `type: boolean` | nur `true`/`false` (kein `1`, kein `"true"`) |
| `type: array` | JSON-Liste (`array_is_list`); ein JSON-Objekt ist kein Array. Elemente werden nur geprüft, wenn `items.type` gesetzt ist. |
| `enum` | typgenauer Vergleich; bei `integer` wird `5.0` vorher zu `5` |
| `minimum` / `maximum` | inklusive Grenzen, nur für Zahlen |
| andere Typen (`object`, …) und Schlüssel (`pattern`, `minLength`, …) | werden nicht geprüft |

Weitere Regeln:

- Unbekannte Argumente werden ignoriert – auch bei `additionalProperties: false`. Das Modell liefert
  manchmal Zusatzfelder; die Angabe im Schema ist nur ein Hinweis für das Modell.
- `null` ist für Nicht-Pflichtfelder erlaubt und wird nicht weiter geprüft.
- Der Validator normalisiert nicht: `execute()` bekommt `5.0` so, wie es kam. Werkzeuge casten selbst
  (`(int) $arguments['limit']`).

## Fehlerverhalten

- Fehlermeldungen sind kurz, englisch und nennen Feldname und Erwartung, z. B.
  `Argument "limit" must be of type integer.`, `Argument "sort" must be one of: price-asc, score.`,
  `Argument "limit" must be <= 10.`
- Meldungen enthalten **nie den übergebenen Wert** (er kann Fragetext des Kunden enthalten).
- Ungültige Argumente: Der Agent ruft `execute()` nicht auf, sondern gibt dem Modell
  `ToolResult::fromError($meldung)` zurück, damit es den Aufruf korrigieren kann.
- Vorschlag (noch nicht entschieden): Fehler in `execute()` (Shopware-Exception o. Ä.) werden im Werkzeug zu einem `fromError()` mit
  allgemeiner Meldung; Details nur ins Log, ohne Fragetext und ohne Zugangsdaten.
  `search_products` macht es bereits so (siehe unten).

## `search_products`

Klassen: `SearchProductsTool` (Werkzeug), `ProductSearchCriteriaBuilder` (Criteria),
`ProductLinkBuilder` (Links), `ProductCard` (ein Treffer). Dienst in `services.xml` mit
`sales_channel.product.repository` als `$productRepository`.

### Schema

| Argument | Typ | Bedeutung |
|---|---|---|
| `term` | string, **Pflicht** | Suchbegriff aus der Kundenfrage |
| `category_ids` | array<string> | Kategorie-IDs (hex), ODER-verknüpft, inkl. Unterkategorien |
| `properties` | array<string> | Options-IDs (hex); innerhalb einer Eigenschaftsgruppe ODER, zwischen Gruppen UND |
| `manufacturer_ids` | array<string> | Hersteller-IDs (hex), ODER-verknüpft (z. B. aus `get_facets`) |
| `price_min`, `price_max` | number ≥ 0 | Preisgrenzen in der Währung des Kontexts (inklusive) |
| `limit` | integer 1–20 | Anzahl Items, Standard 8 |

IDs werden zusätzlich auf gültiges Hex-UUID-Format geprüft
(`Argument "category_ids" must contain only valid ids.`, ohne Wert; ebenso `properties` und
`manufacturer_ids`).

### Umsetzung (gleich in 6.6 und 6.7)

Suche über `sales_channel.product.repository->search($criteria, $salesChannelContext)`, nicht über die
Store-API-Route (dort wirkt `limit` in 6.6 nicht, siehe `store-api-services.md`). Gefiltert wird nur,
was das Modell übergeben hat; dazu kommen immer zwei Shop-Regeln:

| Was | Criteria |
|---|---|
| Sichtbarkeit (immer) | `ProductAvailableFilter($salesChannelId, VISIBILITY_SEARCH)` – wie die Store-API-Suche; ohne ihn setzt die Definition nur `VISIBILITY_LINK` |
| Eine Zeile je Produktfamilie (immer) | `addGroupField(new FieldGrouping('displayGroup'))` + `NotFilter(AND, [EqualsFilter('displayGroup', null)])` – wie `ProductListingLoader`. `NotEqualsFilter` gibt es erst ab 6.7. |
| `term` | `setTerm()` nur, wenn nach `trim` nicht leer. DAL-Termsuche über die `SearchRanking`-Felder (Name, Nummer, Keywords …); mehrere Wörter sind **ODER**-verknüpft und nach Score sortiert |
| `limit` | `setLimit()`, `TOTAL_COUNT_MODE_EXACT` |
| `category_ids` | `EqualsAnyFilter('categoriesRo.id', $ids)` – wie das Listing; `categoriesRo` enthält auch die Elternkategorien der Zuordnung |
| `properties` | Wie `PropertyListingFilterHandler`: Optionen per SQL nach `property_group_id` gruppiert; je Gruppe `OrFilter([EqualsAnyFilter('optionIds'), EqualsAnyFilter('propertyIds')])`, Gruppen per `AndFilter`. Unbekannte IDs bilden eine eigene Gruppe und führen damit zu keinem Treffer (sie heben den Filter nicht auf). |
| `manufacturer_ids` | `EqualsAnyFilter('manufacturerId', $ids)` – wie `ManufacturerListingFilterHandler`; `manufacturerId` ist in 6.6 und 6.7 ein vererbtes `FkField`, Varianten erben den Hersteller des Elternteils |
| `price_min`/`price_max` | `RangeFilter('cheapestPrice', ['gte' => …, 'lte' => …])` – wie der Storefront-Preisfilter, berücksichtigt Regelpreise und Varianten |

### Ergebnis

```json
{"total": 3, "items": [ProductCard, …], "limit": 8, "isEmpty": false}
```

- `total` = `EntitySearchResult::getTotal()`, zählt **Produktfamilien** (wegen der Gruppierung), auch
  wenn `total > limit`. `isEmpty` ist `total === 0` und steht auch im `ToolResult`.
- `ProductCard`: `productId`, `name` (übersetzt, `getTranslation('name')`), `productNumber`, `link`,
  `price` = `getCalculatedPrice()->getUnitPrice()` (Stückpreis im Steuerstatus des Kontexts, also der
  Preis, den der Kunde sieht; im Standard-Storefront brutto), `currency` = ISO-Code der Kontextwährung.
- Welche Zeile eine Familie vertritt, entscheidet Shopware über `displayGroup`: normalerweise eine
  Variante (das Elternteil hat dann `displayGroup = NULL`). In 6.6 behält ein Elternteil, dessen
  Variante später angelegt wurde, seine `displayGroup` mit demselben Hash – dann vertritt das
  Elternteil die Familie. Es bleibt in beiden Fällen bei genau einem Item je Familie.

### Links

`ProductLinkBuilder::build(list<string> $ids, SalesChannelContext)`: je ID
`SeoUrlPlaceholderHandlerInterface::generate('frontend.detail.page', ['productId' => $id])`, dann **ein**
`replace()` für alle IDs mit dem Host. Host = URL der Domain des Sales Channels in der Kontextsprache
(bei mehreren bevorzugt die mit der Kontextwährung; Schrägstrich am Ende entfernt). Ohne passende
Domain oder ohne geladene Domains ist der Link `''` – kein Fehler. Ergebnis: kanonische SEO-URL, sonst
`<host>/detail/<id>`. Setzt das Storefront-Bundle voraus.

### Fehler

- Ungültige Argumente → `fromError(<Validator-Meldung>)`, das Repository wird nicht aufgerufen.
- Jede Exception bei Criteria-Aufbau oder Suche → `fromError('Product search failed')`; Log-Eintrag
  `AiChat search_products failed` mit nur der Exception-Klasse im Kontext (keine Werte, kein Fragetext).
