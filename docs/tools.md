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
| `minLength` | nur für Strings: Zeichen (`mb_strlen`) **nach `trim`**, damit ein Wert aus nur Leerraum als leer gilt → `Argument "x" must be at least 1 characters long.` (Abweichung von JSON Schema, das Leerraum mitzählt) |
| andere Typen (`object`, …) und Schlüssel (`pattern`, `maxLength`, …) | werden nicht geprüft |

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
- **Entschieden (Task 3.4, gilt für alle Werkzeuge):** Jede Exception in `execute()` wird im Werkzeug
  zu `ToolResult::fromError(<kurze allgemeine englische Meldung>)`, z. B. `Product search failed`,
  `Facet search failed`, `Category search failed`. Ins Log kommt nur die Exception-Klasse
  (`['exception' => $e::class]`), nie Werte, Fragetext oder Zugangsdaten.
- ID-Listen (`category_ids`, `properties`, `manufacturer_ids`) prüft `IdListArgumentValidator` auf
  gültige Hex-IDs: `Argument "<name>" must contain only valid ids.` (ohne Wert), vor jedem
  Repository-Aufruf.

## `search_products`

Klassen: `SearchProductsTool` (Werkzeug), `ProductSearchCriteriaBuilder` (Criteria),
`ProductLinkBuilder` (Links), `ProductCard` (ein Treffer). Dienst in `services.xml` mit
`sales_channel.product.repository` als `$productRepository`.

### Schema

| Argument | Typ | Bedeutung |
|---|---|---|
| `term` | string, optional (seit Task 5.6b; `required` ist `[]`) | Suchbegriff aus der Kundenfrage; fehlt er oder ist er nach `trim` leer, entfällt die Termsuche |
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
| `term` | `setTerm()` nur, wenn nach `trim` nicht leer. DAL-Termsuche über die `SearchRanking`-Felder (Name, Nummer, Keywords …), nach Score sortiert. Bei 2–4 Wörtern müssen **alle** zutreffen (UND, seit Task 5.6a, `ProductTermWordsFilter`, siehe unten) |
| kein `term` | Kein `setTerm()`, kein Wortfilter; nur in `build()` (nicht in `buildWithoutLimit()`): `FieldSorting('name', ASC)`, dann `FieldSorting('id', ASC)` (seit Task 5.6b, siehe unten) |
| `limit` | `setLimit()`, `TOTAL_COUNT_MODE_EXACT` |
| `category_ids` | `EqualsAnyFilter('categoriesRo.id', $ids)` – wie das Listing; `categoriesRo` enthält auch die Elternkategorien der Zuordnung |
| `properties` | Wie `PropertyListingFilterHandler`: Optionen per SQL nach `property_group_id` gruppiert; je Gruppe `OrFilter([EqualsAnyFilter('optionIds'), EqualsAnyFilter('propertyIds')])`, Gruppen per `AndFilter`. Unbekannte IDs bilden eine eigene Gruppe und führen damit zu keinem Treffer (sie heben den Filter nicht auf). |
| `manufacturer_ids` | `EqualsAnyFilter('manufacturerId', $ids)` – wie `ManufacturerListingFilterHandler`; `manufacturerId` ist in 6.6 und 6.7 ein vererbtes `FkField`, Varianten erben den Hersteller des Elternteils |
| `price_min`/`price_max` | `RangeFilter('cheapestPrice', ['gte' => …, 'lte' => …])` – wie der Storefront-Preisfilter, berücksichtigt Regelpreise und Varianten |

### Mehrwortsuche: alle Wörter müssen zutreffen (seit Task 5.6a)

Befund der End-to-End-Prüfung (`docs/e2e-checklist.md`, Prüfung 3 und offener Punkt 3): Die DAL-Termsuche
verknüpft die Wörter mit ODER. „Apple iPhone 17 Pro mit 1 TB“ lieferte darum Demoprodukte, die nur eines der
Wörter enthielten, und das Widget zeigte sie als „Passende Produkte“.

Wie der Kern den Begriff auswertet (6.6 und 6.7 gleich):

- `Criteria::setTerm()` → `CriteriaQueryBuilder::build()` (6.7 `Dbal/CriteriaQueryBuilder.php:52-56`) →
  `SearchTermInterpreter::interpret()` zerlegt den Begriff mit dem `Tokenizer` (klein, Sonderzeichen außer
  `- _ + . @` als Trenner, Mindestlänge `shopware.dbal.token_minimum_length`) → `EntityScoreQueryBuilder`
  baut je `SearchRanking`-Feld `ScoreQuery`s mit `EqualsFilter`/`ContainsFilter` für den ganzen Begriff und
  jedes Wort. Ein Treffer braucht nur `_score >= min(score)`, also **ein** zutreffendes Teil (ODER).
  Bei `product` sind das `name` (tokenisiert), `productNumber`, `ean`, `manufacturerNumber` (nur ganzer
  Begriff); `customSearchKeywords` hat kein `ApiAware` und entfällt im Sales-Channel-Kontext.
- Eine UND-Logik gibt es nur in `ProductSearchBuilder` (Storefront-Suche über `product_search_keyword`):
  Sie hängt an der **globalen** Suchkonfiguration (`product_search_config.and_logic` je Sprache) und dem
  Keyword-Index. Diese Konfiguration soll das Plugin nicht ändern; `setTerm()` kennt keinen UND-Schalter.

Umsetzung in einer Abfrage, ohne die Suchkonfiguration anzufassen: `ProductSearchCriteriaBuilder` setzt
`setTerm()` wie bisher (Rangfolge unverändert) und fügt `ProductTermWordsFilter::build()` als Filter hinzu:

- Wörter = Tokens des Kern-`SearchTermInterpreter` (ohne Dubletten). Ein Wort (oder kein Token): kein
  Zusatzfilter, die Suche bleibt wie bisher. Mehr als vier: die ersten vier (`MAX_WORDS`); die übrigen
  wirken nur noch auf die Rangfolge.
- Je Wort ein `OrFilter` aus den `ContainsFilter`n, die der Kern-`EntityScoreQueryBuilder` für dieses Wort
  allein auf `product` baut (alle `SearchRanking`-Felder, inklusive Produktnummer und EAN). Ein Wort trifft
  also genau dann zu, wenn die Shop-Suche das Produkt mit diesem Wort allein fände.
- Die Wort-Filter stehen in einem `AndFilter`. Alle Felder liegen auf `product` selbst (keine To-many-Joins),
  das UND wirkt darum je Produktzeile; vererbte Felder (Name der Variante) löst der DAL wie bei der Suche auf.
- Weil der Filter in `buildWithoutLimit()` sitzt, gilt die Regel gleich für `search_products` und
  `get_facets` (Zählung, Aggregationen).

Beispiel (Test `SearchProductsToolTest`): „Kaffee Crema“ fand mit ODER alle drei Kaffee-Familien, jetzt nur
„Kaffee Crema“; „Crema Espresso“ fand zwei Familien, jetzt keine (`isEmpty`).

### Suche ohne Suchbegriff (seit Task 5.6b)

Befund der End-to-End-Prüfung (`docs/e2e-checklist.md`, Prüfung 3 und offener Punkt 3): Weil `term` Pflicht
war, machte das Modell aus allgemeinen Fragen („Zeig mir Produkte unter 25 €“) einen Begriff wie
`"Produkte"`, und die Termsuche fand nichts.

- `term` ist optional (`required` `[]`); Werkzeug- und Feldbeschreibung sagen dem Modell, dass es ihn bei
  allgemeinen Fragen („Was gibt es Neues?“, „Zeig mir Grills unter 100 €“ mit `category_ids`) weglassen soll.
- Fehlt `term` oder ist er nach `trim` leer, bleibt der Suchbegriff weg. Sichtbarkeit, Gruppierung je
  Produktfamilie, alle übergebenen Filter und `limit` gelten unverändert.
- Ohne Begriff gibt es keinen Score; `build()` sortiert darum nach `name` (übersetzt, Varianten erben ihn),
  bei gleichem Namen nach `id`. Mit Begriff bleibt die Rangfolge nach Score. `buildWithoutLimit()` (für
  `get_facets`) sortiert nicht.
- Die UND-Regel für mehrere Wörter gilt unverändert, sobald ein Begriff da ist.
- `get_facets` und `get_categories` behalten `term` als Pflichtfeld (bei `get_facets` steht ein leerer
  Begriff schon bisher für die ganze Treffermenge).

Beispiel (Test `SearchProductsToolTest`): ohne Argumente alle vier Familien in der Reihenfolge „Grüner Tee“,
„Kaffee Bohnen Premium“, „Kaffee Crema“, „Kaffee Espresso“; `term` `"   "` mit `price_max` 30 und `limit` 1:
`total` 2, ein Item „Grüner Tee“.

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

## `get_facets`

Klassen: `GetFacetsTool` (Werkzeug), `FacetAggregations` (Aggregationen und Auswertung der Zählung),
`FacetLoader` (Namen nachladen, Facetten bauen), `Facet`/`FacetOption` (readonly DTOs). Dienste in
`services.xml`: `sales_channel.product.repository` als `$productRepository`,
`product_manufacturer.repository` und `property_group_option.repository` für den `FacetLoader`.

Zweck: Bei einer vagen Frage („Ich suche einen Grill“) die einschränkbaren Merkmale der Treffermenge
liefern, damit das Modell nachfragen kann. Alle Options-IDs sind an `search_products` übertragbar
(`properties`, `manufacturer_ids`).

### Schema

| Argument | Typ | Bedeutung |
|---|---|---|
| `term` | string, **Pflicht** | Suchbegriff; nach `trim` leer = ganze Treffermenge des Sales Channels. Beschreibung für das Modell (seit Task 3.7): Produktname oder Produktart, nie ein Hersteller-, Eigenschafts- oder Kategoriename; leer, wenn der Kunde nur einen Hersteller nennt |
| `category_ids` | array<string> | wie `search_products` |
| `price_min`, `price_max` | number ≥ 0 | wie `search_products` |

Andere Argumente (z. B. `properties`) werden nicht an die Criteria weitergegeben.

### Umsetzung (gleich in 6.6 und 6.7)

- Criteria aus `ProductSearchCriteriaBuilder::buildWithoutLimit()` – dieselben Basisregeln und Filter
  wie `search_products` (Sichtbarkeit Suche, `displayGroup`-Gruppierung, Begriff mit UND bei 2–4 Wörtern,
  Kategorien, Preis),
  eine Stelle für beide Werkzeuge.
- `total`: `searchIds()` mit `limit 1` und `TOTAL_COUNT_MODE_EXACT` (zählt Familien, lädt keine
  Entities). Bei `total = 0` endet das Werkzeug ohne Aggregation.
- Danach `aggregate()` auf derselben Criteria (DAL-Aggregator ignoriert die Gruppierung, wendet aber
  alle Filter einschließlich `displayGroup IS NOT NULL` an). Felder wie im Storefront-Listing:

| Facette | Listing-Handler | Aggregation hier |
|---|---|---|
| Hersteller | `ManufacturerListingFilterHandler`: `EntityAggregation('manufacturer', 'product.manufacturerId', 'product_manufacturer')` | `TermsAggregation('manufacturer', 'product.manufacturerId')` + Namen über `product_manufacturer.repository` |
| Eigenschaften | `PropertyListingFilterHandler`: `TermsAggregation('properties', 'product.properties.id')` und `TermsAggregation('options', 'product.options.id')` | dieselben beiden; Vereinigung der IDs wie `collectOptionIds()` |
| Preis | `PriceListingFilterHandler`: `StatsAggregation('price', 'product.cheapestPrice', max, min)` | identisch; dasselbe Feld wie der Preisfilter |

- **Zählung:** Das Listing zählt nicht. Hier hängt an jeder Terms-Aggregation eine
  `CountAggregation('<name>-families', 'product.displayGroup')` (`COUNT(DISTINCT display_group)` je
  Bucket) – also Produktfamilien, auch wenn Varianten oder (6.6) Elternteil und Variante dieselbe
  `displayGroup` tragen. Steht eine Options-ID in `properties` und `options`, gilt die größere Zahl.
- **Auswertung wie `PropertyListingFilterHandler::process`:** Optionen per ID mit Gruppe laden, nur
  Gruppen mit `filterable = true`, nach Gruppe zusammenfassen. (6.6 filtert `group.filterable` an der
  Options-Criteria, 6.7 lädt die Gruppen separat mit `filterable = true` – gleiche Wirkung; hier wie 6.6.)
- Namen: `getTranslation('name')` (Kontextsprache mit Fallback).
- 6.6: `VariantListingUpdater` setzt die `displayGroup` der Varianten nur, wenn das Elternteil mit
  geschrieben wird (Varianten-Generator, Indexer). Werden Varianten allein angelegt, bleibt ihre
  `displayGroup` bis zur nächsten Indizierung `NULL`; sie fehlen dann in `search_products` und
  `get_facets` gleichermaßen (Variantenoptionen erscheinen nicht). Die Tests legen Varianten deshalb
  als `children` des Elternteils an.

### Ergebnis

```json
{
  "total": 3,
  "facets": [
    {"name": "manufacturer", "options": [{"id": "<hex>", "name": "Weber", "count": 2}]},
    {"name": "Röstgrad", "options": [{"id": "<hex>", "name": "Mittel", "count": 3}]}
  ],
  "price": {"min": 19.99, "max": 89.0, "currency": "EUR"},
  "isEmpty": false
}
```

- Hersteller-Facette zuerst (fester Name `manufacturer`), dann Eigenschaftsgruppen nach Name.
  Facetten ohne Optionen entfallen.
- Optionen: `count` ≥ 1, absteigend nach `count`, dann nach Name; höchstens 10 je Facette.
- `price`: Minimum/Maximum von `cheapestPrice` im Steuerstatus des Kontexts, auf zwei Stellen
  gerundet; `currency` = ISO-Code der Kontextwährung; `null`, wenn kein Preis vorliegt.
- Ohne Treffer: `{"total": 0, "facets": [], "price": null, "isEmpty": true}`.

### Fehler

- Ungültige Argumente → Validator-Meldung, kein Repository-Aufruf.
- Jede Exception → `fromError('Facet search failed')`, Log `AiChat get_facets failed` mit nur der
  Exception-Klasse.

## `get_categories`

Klassen: `GetCategoriesTool` (Werkzeug), `CategoryCriteriaBuilder` (Basisfilter),
`CategoryNavigationFilter` (verdeckte Vorfahren), `CategoryMapping` (Zuordnung parsen und treffen).
Dienst in `services.xml` mit `category.repository` als `$categoryRepository`.

**Entschieden (Task 3.5):** Das Werkzeug liefert nur Kategorien, die der Kunde in der Shop-Navigation
tatsächlich erreicht.

### Schema

| Argument | Typ | Bedeutung |
|---|---|---|
| `term` | string, **Pflicht** | Begriff aus der Kundenfrage; nach `trim` leer → kein Treffer |

### Basisfilter (wie das Storefront, 6.6 und 6.7)

Suche über `category.repository->search($criteria, $salesChannelContext->getContext())`:

| Regel | Criteria | Vorbild |
|---|---|---|
| Im Sales Channel erreichbar | `OrFilter`: je Wurzel (Navigation, Footer, Service, soweit gesetzt) `EqualsFilter('id', $root)` oder `ContainsFilter('path', '\|<root>\|')` | `CategoryListRoute`, `NavigationRoute::validate()` |
| Aktiv und sichtbar | `EqualsFilter('active', true)`, `EqualsFilter('visible', true)` | `TreeBuildingNavigationRoute::buildTree()`, `NavigationLoader` (filtern nach dem Laden) |
| Keine Weiterleitung | `EqualsAnyFilter('type', [CategoryDefinition::TYPE_PAGE, CategoryDefinition::TYPE_FOLDER])` – `TYPE_LINK` entfällt; Seiten und Ordner bleiben, weil ihnen Produkte zugeordnet sein können. Konstanten in 6.6 und 6.7 gleich (`page`, `link`, `folder`). | – |
| Begriff | `ContainsFilter('name', $term)` – `name` ist ein `TranslatedField`; der DAL vergleicht `COALESCE` über die Sprachkette des Kontexts, in 6.6 und 6.7 gleich | – |
| Sortierung, Limit | `FieldSorting('name')`, dann `FieldSorting('id')`; Zuordnung `limit 10`, Begriffssuche in Blöcken (siehe unten) | – |

### Verdeckte Vorfahren (`CategoryNavigationFilter`)

Die Storefront-Navigation baut den Baum ab der Wurzel des Sales Channels und blendet Kinder aus, die
nicht aktiv oder nicht sichtbar sind (`NavigationLoader::getTree()`, filtert in PHP mit
`getActive() && getVisible()`); damit ist der ganze Zweig darunter unerreichbar. Das Werkzeug macht es
nach der Suche genauso:

- `path` (`TreePathField`) enthält die IDs der Vorfahren, von der obersten Wurzel bis zum direkten
  Elternteil: `|<wurzel>|<…>|<eltern>|` (Hex klein, ohne die Kategorie selbst; `NULL` bei Wurzeln).
  Gepflegt vom `TreeUpdater`, in 6.6 und 6.7 gleich; nicht vererbt (`category` ist nicht
  `isInheritanceAware`).
- Geprüft werden nur die Vorfahren **unterhalb** der (tiefsten) Wurzel des Sales Channels aus `path`;
  die Wurzel selbst und alles darüber gehören nicht zum sichtbaren Baum (wie im Storefront).
- Die Vorfahren aller gefundenen Kategorien werden in **einer** Abfrage (`Criteria($ids)`) geladen; ist
  einer nicht aktiv oder nicht sichtbar, entfällt die Kategorie (in jeder Tiefe). Gilt für die
  Begriffssuche und die Zuordnung.
- Die Begriffssuche lädt Kandidaten in Blöcken zu 50 (`offset`, sortiert nach `name`, dann `id`),
  filtert jeden Block und lädt nach, bis 10 erreichbare Treffer (abzüglich der zugeordneten) stehen
  oder keine Kandidaten mehr kommen; höchstens 4 Blöcke (200 Kandidaten). Danach Kürzung auf 10.

### Zuordnung `categoryMapping`

System-Konfiguration `AiChatPlugin.config.categoryMapping` je Sales Channel, JSON-Objekt
`{"Grills": ["<hex>"], "Kaffee": ["<hex>", "<hex>"]}`.

- Treffer: Schlüssel und Begriff (getrimmt, Groß-/Kleinschreibung egal) enthalten einander
  (`mb_stripos` in beide Richtungen); der kürzere der beiden muss mindestens
  `CategoryMapping::MIN_MATCH_LENGTH` = 3 Zeichen haben („gr“ trifft „Grills“ nicht).
- IDs der passenden Einträge (in Konfigurationsreihenfolge) werden mit denselben Basisfiltern per
  `EqualsAnyFilter('id', …)` geladen und wie die Suche auf verdeckte Vorfahren geprüft; ungültige,
  unbekannte oder nicht erreichbare IDs (auch Weiterleitungen) entfallen still.
- Diese stehen zuerst mit `mapped: true`, danach die Begriffssuche ohne Dubletten; höchstens 10.
- Leerer Wert: keine Einträge. Kein JSON, kein Objekt: keine Einträge, Log-Warnung
  `AiChat categoryMapping partly ignored` mit Hinweis (bei kaputtem JSON zusätzlich `JsonException`).
  Einzelne ungültige Bestandteile (Nicht-Liste, Nicht-String-ID, leerer Schlüssel) werden übersprungen.
  Nie Werte im Log.

### Ergebnis

```json
{
  "total": 2,
  "items": [
    {"categoryId": "<hex>", "name": "Grills", "parentId": "<hex>", "parentName": "Katalog", "mapped": true},
    {"categoryId": "<hex>", "name": "Holzkohle Grills", "parentId": "<hex>", "parentName": "Grills", "mapped": false}
  ],
  "isEmpty": false
}
```

- `parentId` = `getParentId()`; `parentName` = übersetzter Name des Elternteils, per zweiter Abfrage
  `Criteria($parentIds)` geladen. Die Assoziation `parent` hilft nicht: Der `EntityHydrator`
  überspringt `ParentAssociationField` in 6.6 und 6.7, `getParent()` bleibt auch mit
  `addAssociation('parent')` `null`. Ohne Elternteil jeweils `''`.
- Ohne Treffer: `{"total": 0, "items": [], "isEmpty": true}`.

### Fehler

- Ungültige Argumente → Validator-Meldung, kein Repository-Aufruf.
- Jede Exception → `fromError('Category search failed')`, Log `AiChat get_categories failed` mit nur
  der Exception-Klasse.

## `get_product`

Klassen: `GetProductTool` (Werkzeug), `ProductDetailLoader` (Abfragen), `HtmlToPlainText`
(Beschreibung), `ProductProperty`/`ProductVariant` (readonly DTOs, mit Sortierung), dazu `ProductCard`
(`ProductCard::fromProduct()`, auch von `search_products` genutzt) und `ProductLinkBuilder`. Dienst in
`services.xml` mit `sales_channel.product.repository` als `$productRepository`.

Zweck: Zu einer Produkt-ID aus `search_products` die Einzelheiten nachladen (Beschreibung,
Eigenschaften, Varianten, Verfügbarkeit), wenn der Kunde nach einem bestimmten Produkt fragt.

### Schema

| Argument | Typ | Bedeutung |
|---|---|---|
| `id` | string, **Pflicht** | Produkt-ID (32 Zeichen hex, Groß-/Kleinschreibung egal) oder ID einer Variante. Ungültiges Format → `Argument "id" must be a valid id.` (ohne Wert, kein Repository-Aufruf). |

### Umsetzung (gleich in 6.6 und 6.7)

**Entschieden (Task 3.5):** Laden über `sales_channel.product.repository` mit `Criteria([$id])` im
Sales-Channel-Kontext, nicht über `AbstractProductDetailRoute` (die Route lädt in 6.6 immer CMS-Seite
und Konfigurator, siehe `store-api-services.md` Abschnitt 2; außerdem gilt für alle Werkzeuge
Repository statt Store-API-Route).

| Schritt | Criteria |
|---|---|
| Produkt | `Criteria([$id])` + `ProductAvailableFilter($salesChannelId, VISIBILITY_SEARCH)` + Assoziation `properties.group`. Was die Suche nicht liefert, ist auch per ID nicht abrufbar. |
| Variante → Hauptprodukt | Hat der Treffer eine `parentId` (`ParentFkField` → Feld `parentId`, Spalte `parent_id`, in beiden Versionen gleich; bei Hauptprodukten `NULL`), wird das Elternteil mit denselben Criteria geladen – wie die Produktdetailseite. Ist das Elternteil nicht sichtbar: `Product not found`. |
| Varianten | `EqualsFilter('parentId', $id)` + `ProductAvailableFilter(…, VISIBILITY_SEARCH)` (enthält `active = true`, Sichtbarkeit wird vom Elternteil geerbt) + Assoziation `options.group`. Es werden **alle** aktiven Varianten geladen (für Sortierung und Zählung), geliefert werden höchstens 20. |

### Ergebnis

```json
{
  "productId": "<hex>", "name": "Espresso", "productNumber": "SW10001",
  "link": "https://shop.example/detail/...", "price": 19.99, "currency": "EUR",
  "description": "…reiner Text, höchstens 1000 Zeichen…",
  "properties": [{"name": "Röstgrad", "value": "Mittel"}],
  "variants": [{"id": "<hex>", "name": "Espresso", "options": ["1 kg"], "price": 34.99, "available": true}],
  "variantCount": 1,
  "available": true,
  "isEmpty": false
}
```

- `productId` … `currency`: wie ein Treffer von `search_products` (`ProductCard::fromProduct()`),
  `link` über `ProductLinkBuilder`.
- `description`: `getTranslation('description')` (vererbt, Sprachkette des Kontexts) durch
  `HtmlToPlainText::convert($html, 1000)`: Inhalt von `<script>`/`<style>` entfällt, Block-Tags (`p`,
  `br`, `li`, `td`, `h1`–`h6` …) werden zu Leerzeichen, dann `strip_tags`, `html_entity_decode`
  (`ENT_QUOTES | ENT_HTML5`, UTF-8), Leerraum inkl. geschütztem Leerzeichen zusammengefasst, `trim`.
  Länger als 1000 Zeichen (`mb_strlen`): am letzten Leerzeichen vor der Grenze gekappt (ein Wort ohne
  Leerzeichen wird hart gekappt), kein Auslassungszeichen. Ohne Beschreibung `''`.
- `properties`: je Option aus `properties` eine Zeile, `name` = übersetzter Gruppenname, `value` =
  übersetzter Optionsname; sortiert nach `name`, dann `value` (byteweise, `strcmp`).
- `variants`: `options` aus `getVariation()` – das Feld setzt Shopwares `ProductVariationBuilder` beim
  Laden (`ProductSubscriber`, 6.6 und 6.7 gleich), sortiert nach `group.position`, dann Gruppenname –
  dieselbe Reihenfolge, die das Storefront für Varianten zeigt. `position` ist ein `TranslatedField`;
  der Builder liest `get('position')`, also nur den Wert der **Kontextsprache** ohne Rückfall. Fehlt
  die Übersetzung in der Kontextsprache, sind die Positionen `null` und es zählt der Gruppenname
  (beobachtet in 6.6 mit einer nur in der Systemsprache gepflegten Position; der Code des Builders
  ist in 6.6 und 6.7 gleich).
  `name` = übersetzter (geerbter) Name, `price` = Stückpreis wie oben. Sortiert nach `name`, dann
  Optionsnamen der Reihe nach, dann ID (byteweise, `strcmp` – numerisch aussehende IDs werden nicht als
  Zahl verglichen); die ersten 20. `variantCount` = Anzahl aller aktiven, sichtbaren Varianten.
- `available` (Produkt und Variante): `getAvailable()`, das gespeicherte Feld `product.available`
  (`WriteProtected`). Shopware setzt es in 6.6 und 6.7 gleich in `StockStorage::updateAvailableFlag()`
  (beim Schreiben über den `ProductIndexer` und bei Bestandsänderungen durch Bestellungen):

  ```sql
  available = IFNULL(COALESCE(is_closeout, parent.is_closeout, 0) * stock
                     >= COALESCE(is_closeout, parent.is_closeout, 0) * IFNULL(min_purchase, parent.min_purchase), 0)
  ```

  Ohne Abverkauf also immer verfügbar; mit Abverkauf (`isCloseout`, vom Elternteil geerbt) nur, wenn
  der Bestand mindestens die Mindestabnahme erreicht. Im Sales-Channel-Kontext kann ein eigener
  `AbstractStockStorage::load()` den Wert überschreiben (`LoadProductStockSubscriber`); der
  Standard-`StockStorage` liefert dort nichts, es bleibt beim gespeicherten Feld. Keine eigene Logik
  im Plugin.
- `isEmpty` ist immer `false`; ohne Treffer gibt es einen Fehler (siehe unten).

### Fehler

- Ungültige Argumente (Validator, dann ID-Format) → Meldung, kein Repository-Aufruf.
- Unbekannte oder nicht (in der Suche) sichtbare ID → `fromError('Product not found')`.
- Jede Exception → `fromError('Product detail failed')`, Log `AiChat get_product failed` mit nur der
  Exception-Klasse.

## `search_content`

Klassen: `SearchContentTool` (Werkzeug), `PluginContentRetriever` (`ContentRetrieverInterface`, Ablauf
mit Sprachausweich), `QueryEmbedder` (Frage einbetten), `ContentHitFactory` (Links, Gebietsschema),
`LanguageLocaleLoader`, `CmsPageLinkBuilder` (über `StorefrontLinkBuilder`, den auch
`ProductLinkBuilder` nutzt), `ContentHit` (readonly DTO), Einstellungen `ContentSearchSettings` /
`ContentSearchSettingsProvider`. In `services.xml`: Alias `ContentRetrieverInterface` →
`PluginContentRetriever`, `language.repository` als `$languageRepository` des `LanguageLocaleLoader`.

Zweck: Fragen zu Shop-Inhalten (Versand, Rückgabe, FAQ, AGB) aus dem Index des Plugins beantworten,
mit Quelle (Design-Entscheidungen D5, D7).

### Schema

| Argument | Typ | Bedeutung |
|---|---|---|
| `query` | string, **Pflicht**, `minLength: 1` | Die ganze Frage des Kunden, wörtlich (Beschreibung seit Task 3.7: Stichwörter wie „Versand nach Österreich“ lagen unter `minScore`, die ganze Frage darüber, siehe `docs/evaluation.md`). Nach `trim` leer → `Argument "query" must be at least 1 characters long.`, der Retriever (und damit der Embedding-Endpunkt) wird nicht aufgerufen. |

### Einstellungen (System-Konfiguration je Sales Channel)

| Schlüssel | Standard | Zulässig | Sonst |
|---|---|---|---|
| `AiChatPlugin.config.topK` | 5 | ganze Zahl 1–20 (auch als Zahl-String) | Standard |
| `AiChatPlugin.config.minScore` | 0,5 | Zahl 0–1 (auch als Zahl-String) | Standard |
| `AiChatPlugin.config.fallbackLanguageIds` | `[Defaults::LANGUAGE_SYSTEM]` | JSON-Liste von Hex-Sprach-IDs (oder bereits gelesene Liste) | ungültige Einträge und Dubletten entfallen; leer/unlesbar → System-Standardsprache |

Die Felder stehen in `config.xml` (Karte „Index“); gelesen werden sie weiter von
`ContentSearchSettingsProvider`, nicht von `AiChatSettings` (siehe `docs/settings.md`).

### Ablauf (`PluginContentRetriever`)

1. Frage einbetten mit Endpunkt und Modell des Index (`EmbeddingConfigProvider::forSalesChannel()`,
   `EmbeddingClientInterface::embed([$query])`): eine Anfrage, ein Vektor. Kein Endpunkt →
   `DomainException`. Nicht genau ein Vektor, leerer Vektor oder Länge ≠ `embeddingDimensions`
   (wenn > 0) → `EmbeddingException`.
2. `VectorStoreInterface::search()` in der Kundensprache (`SalesChannelContext::getLanguageId()`)
   mit `topK` und `minScore` (nur Dokumente mit Status `indexed`). Treffer → fertig, `fallback: false`.
3. Kein Treffer: je Ausweichsprache (Kundensprache übersprungen) mit denselben Grenzen suchen; alle
   Treffer zusammen nach Score absteigend, höchstens `topK`, `fallback: true`. Der Score wird nicht
   herabgesetzt.

`VectorHit` liefert dazu `languageId`, `sourceType`, `sourceKey` des Dokuments.

### Links und Sprache

- `url`: `ai_chat_document.url` ist `NULL`; der Link entsteht beim Suchen. Für `source_type = cms_page`
  ist `source_key` die Seiten-ID: `CmsPageLinkBuilder` erzeugt je Seite den Platzhalter der Route
  `frontend.cms.page.full` (Parameter `id`, Pfad `/page/cms/{id}`, ganze Seite) und ersetzt alle in
  **einem** `replace()` mit dem Host der Domain des Sales Channels in der Kontextsprache (wie
  `ProductLinkBuilder`). Shopware legt für diese Route keine SEO-URL an; ein `seo_url`-Eintrag mit
  `path_info = /page/cms/<id>` wird genutzt, sonst `<host>/page/cms/<id>`. Hochgeladene Dokumente:
  `''`. Ohne Domain der Kontextsprache oder ohne Storefront-Bundle (`RouteNotFoundException`): `''`.
  Hintergrund zu den Routen: `store-api-services.md` Abschnitt 9.
- `languageId`, `language`: Sprache des Dokuments und Code ihres Gebietsschemas (`language.locale.code`,
  z. B. `en-GB`), in einer Abfrage geladen.

### Ergebnis

```json
{
  "total": 1,
  "items": [
    {"title": "Versand", "url": "https://shop.example/page/cms/<id>", "heading": "Versand nach Österreich",
     "text": "…", "languageId": "<hex>", "language": "de-DE", "score": 0.72, "fallback": false}
  ],
  "isEmpty": false
}
```

- Reihenfolge nach Score absteigend; `score` auf zwei Nachkommastellen gerundet.
- Ohne Treffer: `{"total": 0, "items": [], "isEmpty": true}`.

### Fehler

- Ungültige Argumente → Validator-Meldung, der Retriever wird nicht aufgerufen.
- Jede Exception beim Lesen der Einstellungen oder im Retriever (auch fehlender Endpunkt,
  Embedding-Fehler, falsche Vektorlänge) → `fromError('Content search failed')`, Log
  `AiChat search_content failed` mit nur der Exception-Klasse. Fragetexte werden nie geloggt.

## Prompt

`PromptBuilder::build()` setzt die Systemnachricht aus `src/Resources/prompts/system.de-DE.txt`
(Locale `de*`) oder `system.en-GB.txt` (sonst) zusammen; danach folgen die Hinweise des Shops
(`systemPrompt`), die letzten sechs Züge und die neue Frage. Platzhalter:

- `{{answer_language}}`: Name und Locale der Kundensprache, z. B. `Deutsch (de-DE)`.
- `{{address_form}}` (Regel 11, seit Task 5.5): Regel zur Anrede nach der Einstellung `addressForm`
  (`PromptBuilder::ADDRESS_FORM_RULES`):

| Vorlage | `sie` | `du` |
|---|---|---|
| Deutsch | Sprich den Kunden mit Sie an (Sie, Ihnen, Ihr), nie mit Du. | Sprich den Kunden mit Du an (du, dich, dir, dein), nie mit Sie. |
| Englisch | Address the customer as you; in languages with a formal and an informal form use the formal form of address. | … use the informal form of address. |

- `{{contact}}` (Regel 12, seit Task 5.6a): Regel zum Kontaktweg nach der Einstellung `contactUrl`
  (`PromptBuilder::CONTACT_RULES`). Regel 7 (Inhaltsfragen ohne Antwort) und Regel 10 (Konten, Bestellungen)
  verweisen auf den „Kontakt des Shops“; Regel 12 legt fest, was das ist:

| Vorlage | `contactUrl` gesetzt | leer |
|---|---|---|
| Deutsch | Verweist du auf den Kontakt des Shops, nenne nur den Kontaktweg aus den Hinweisen des Shops, genau so, wie er dort steht. Erfinde keinen anderen. | Der Shop hat keinen Kontaktweg hinterlegt. Erfinde keinen Kontaktweg, keine E-Mail-Adresse und keinen Link; sag nur, dass sich der Kunde an den Shop wenden kann. |
| Englisch | When you refer to the shop's contact, only name the contact from the notes from the shop, exactly as written there. Never invent another one. | The shop has not set a contact. Invent no contact channel, no e-mail address and no link; only say that the customer can contact the shop. |

Ist `contactUrl` gesetzt, steht im Abschnitt der Shop-Hinweise (nach `systemPrompt`, auch wenn dieser leer
ist) die Zeile `Kontaktweg des Shops: <Wert>` bzw. `Contact of the shop: <Wert>`
(`PromptBuilder::CONTACT_LABELS`). Hintergrund: `docs/e2e-checklist.md`, Prüfung 6 (erfundene Kontaktlinks).

Die Systemnachricht ohne Hinweise des Shops bleibt unter 4.000 Zeichen (Test `PromptBuilderTest`).

### Regeln aus der Evaluierung (Task 3.7)

Am Fragensatz `tests/Evaluation/questions.json` geändert (Messwerte und Gründe in `docs/evaluation.md`):

| Stelle | vorher | jetzt |
|---|---|---|
| Zeile 2 (Sprache) | Antworte immer auf `{{answer_language}}`. | Antworte in der Sprache der Kundenfrage; ist sie nicht eindeutig, auf `{{answer_language}}`. |
| Regel 3 (Filter) | nur genannte Filter | dazu: Kategorie, Hersteller und Eigenschaft als IDs in `category_ids`, `manufacturer_ids`, `properties`, ihre Namen nicht in `term`; `term` ist ein Produktname oder eine Produktart, Einzahl, höchstens zwei Wörter, ohne Orte und Verwendungen |
| Regel 4 (Suche) | Oberbegriff → zuerst `get_categories` | zu jeder Produktfrage `search_products` vor der Antwort; `get_categories`/`get_facets` liefern nur IDs dafür; nie „gibt es nicht“ ohne `search_products` |
| Regel 5 (Facetten) | Hersteller/Eigenschaft → zuerst `get_facets`, dann nachfragen oder filtern | IDs mit `get_facets` holen und `search_products` mitgeben; Rückfragen erst nach der Suche |
| Regel 6 (kein Treffer) | offen sagen, nur genannte Filter lockern | erst mit einem Wort oder nur mit den Filtern noch einmal suchen, dann offen sagen |
| `get_facets.term`, `search_content.query` | – | Beschreibungen für das Modell, siehe Schemas oben |

## Wire-Contract der Route (Task 5.2)

Die Werkzeuge erreicht der Browser nur über `POST /store-api/ai-chat` (Ablauf, Statuscodes und
Registrierung in `docs/stream-route.md`):

- Anfrage: `{"sessionId": "<UUID oder 32 Hex>", "message": "<1–2.000 Zeichen nach trim>"}` mit
  `sw-access-key`.
- Antwort: `text/event-stream`, je Ereignis `event: <typ>` und `data: <json>`, Leerzeile.
- Ereignisse: `token {t}`, `products {items}` (aus `search_products`), `citations {items: [{title, url}]}`
  (aus `search_content`), `done {status, text, toolCalls, usage: {promptTokens, completionTokens}, sessionId}`,
  `error {code, message}` mit `INVALID_INPUT` (HTTP 400), `DISABLED`, `RATE_LIMIT`, `BUDGET_EXCEEDED`,
  `PROVIDER_UNAVAILABLE`. Endet die Agent-Schleife mit einem Fehler (`BUDGET_EXCEEDED`,
  `PROVIDER_UNAVAILABLE`), trägt das `error` zusätzlich `usage {promptTokens, completionTokens}` mit dem
  bisherigen Verbrauch des Zugs; die Route bucht ihn ins Tagesbudget (seit Task 5.3).
- Werkzeuge des Agenten in fester Reihenfolge (`AgentToolList`): `search_products`, `get_categories`,
  `get_facets`, `get_product`, `search_content`.
- Jeder ausgeführte Aufruf steht in `ai_chat_tool_call` (Werkzeug, Trefferzahl, Dauer, Status
  `ok`/`empty`/`error`/`invalid`/`exception`; Argumente nur mit `logMessages`).
