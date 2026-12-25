# Store-API-Dienste für die Agent-Werkzeuge (Shopware 6.6 und 6.7)

Nachgelesen in `vendor/shopware/core` von **6.7.17.0** (Projekt `sw67`) und **6.6.10.32**
(Harness-Workspace `/tmp/aichat-integration/shop-v6.6.10.32`). Dienst-IDs per
`bin/console debug:container` in beiden Installationen geprüft.

Die Werkzeuge rufen die Routen **im Prozess** auf (PHP, kein HTTP). Dabei gilt: Die Route
bekommt ein `Request`-Objekt, das wir selbst bauen. Alle Listing-Parameter (`limit`, `p`,
`manufacturer`, `properties`, `min-price`, …) liest Shopware aus diesem Request, nicht aus der
`Criteria`.

> Hinweis zum Auftrag: Den Namespace `…\SalesChannel\FindProduct\` gibt es in keiner der beiden
> Versionen; die Suchroute liegt unter `…\SalesChannel\Search\`. Eine Klasse
> `ProductSearchRequest` gibt es ebenfalls nicht – die Parameter kommen aus dem Symfony-`Request`.
> `SeoUrlGetterInterface` existiert nicht; der passende Dienst ist
> `SeoUrlPlaceholderHandlerInterface` (siehe unten).

## 1. Produktsuche – `AbstractProductSearchRoute`

```php
namespace Shopware\Core\Content\Product\SalesChannel\Search;

abstract class AbstractProductSearchRoute
{
    abstract public function getDecorated(): AbstractProductSearchRoute;
    abstract public function load(Request $request, SalesChannelContext $context, Criteria $criteria): ProductSearchRouteResponse;
}
// ProductSearchRouteResponse::getListingResult(): ProductListingResult
//   (EntitySearchResult mit SalesChannelProductEntity, getTotal(), getAggregations(), getCurrentFilters())
```

- Dienst-ID (beide Versionen): `Shopware\Core\Content\Product\SalesChannel\Search\ProductSearchRoute`,
  aufgelöst wird der Decorator **`ResolvedCriteriaProductSearchRoute`** (er wendet die
  Listing-Processors an). In 6.6 liegt zusätzlich `CachedProductSearchRoute` in der Kette.
- HTTP: `/store-api/search` – 6.7: `POST` und `GET` (HTTP-Cache), 6.6: nur `POST`.
- Die Route setzt selbst einen `ProductAvailableFilter` (Sichtbarkeit „Suche“) und baut den
  Suchbegriff nur, wenn `search` gesetzt ist.

### Request-Parameter (JSON-Body bei POST, Query bei GET)

```json
{
  "search": "rotwein",
  "limit": 5,
  "p": 1,
  "order": "score",
  "manufacturer": "id1|id2",
  "properties": "optionId1|optionId2",
  "min-price": 10,
  "max-price": 50,
  "rating": 4,
  "shipping-free": true,
  "no-aggregations": true,
  "only-aggregations": false,
  "reduce-aggregations": null,
  "property-whitelist": ["groupId"],
  "manufacturer-filter": true,
  "price-filter": true,
  "property-filter": true,
  "aggregations": [ { "name": "x", "type": "terms", "field": "manufacturerId" } ]
}
```

| Parameter | Verarbeitet in | Form |
|---|---|---|
| `search` | `ProductSearchBuilder` | String |
| `limit` | `PagingListingProcessor` | Integer (siehe Unterschiede!) |
| `p` | `PagingListingProcessor` | Seite, Integer ≥ 1 |
| `manufacturer`, `properties` | `ManufacturerListingFilterHandler`, `PropertyListingFilterHandler` | String mit `\|` getrennt **oder** Array von IDs. Bei `POST` aus dem Body, sonst aus der Query |
| `min-price`, `max-price` | `PriceListingFilterHandler` | Zahl, über `RequestParamHelper::get` |
| `rating`, `shipping-free` | Rating-/ShippingFree-Handler | Zahl / Bool |
| `*-filter` (`manufacturer-filter`, …) | jeweiliger Handler | `false` schaltet Filter und Aggregation ab (nur aus dem Body gelesen) |
| `no-aggregations`, `only-aggregations` | `BehaviorListingProcessor` | Flag |
| `aggregations` | `RequestCriteriaBuilder` → `AggregationParser::buildAggregations` | **Liste von Objekten** (JSON-Array). Ein String führt zu `invalidAggregationQuery` („The aggregations parameter has to be a list of aggregations.“) |

Die Filter-Aggregationen (Hersteller, Preis, Eigenschaften, Bewertung, Versandkostenfrei)
erzeugt `AggregationListingProcessor` automatisch aus den Filter-Handlern; ein eigenes
`aggregations` ist dafür nicht nötig. Für Werkzeuge ohne Facetten `no-aggregations: true` setzen.

Im Prozessaufruf: `new Request(query: [...])` (GET) – dann lesen Hersteller-/Eigenschaftsfilter
aus der Query. Bei `Request::create('/', 'POST', [...])` aus dem Body. `RequestParamHelper`
schaut in 6.6 (und 6.7 bis 6.8, deprecated) zuerst in die Request-Attribute.

## 2. Produktdetail – `AbstractProductDetailRoute`

```php
namespace Shopware\Core\Content\Product\SalesChannel\Detail;

abstract class AbstractProductDetailRoute
{
    abstract public function getDecorated(): AbstractProductDetailRoute;
    abstract public function load(string $productId, Request $request, SalesChannelContext $context, Criteria $criteria): ProductDetailRouteResponse;
}
// ProductDetailRouteResponse::getProduct(): SalesChannelProductEntity
// ProductDetailRouteResponse::getConfigurator(): ?PropertyGroupCollection
```

- Dienst-ID: `Shopware\Core\Content\Product\SalesChannel\Detail\ProductDetailRoute`
  (6.7: Klasse `ProductDetailRoute`; 6.6: `CachedProductDetailRoute`).
- HTTP: `/store-api/product/{productId}`.
- Löst Varianten auf (Hauptvariante / beste Variante), setzt `seoCategory`, lädt Konfigurator
  und CMS-Seite des Produkts.
- Nicht gefunden: 6.7 `ProductException::productNotFound`, 6.6 `ProductException::notFound`
  (beide `ProductException`, also auf die Klasse fangen).
- Nur 6.7: Query-Flags `skipCmsPage=1` und `skipConfigurator=1` sparen CMS- und
  Konfigurator-Laden. In 6.6 wird beides immer geladen (teuer) – für ein Detail-Werkzeug ist
  `sales_channel.product.repository` mit `Criteria([$id])` in beiden Versionen günstiger.

### Produktdetail über das Repository (Task 3.5, `get_product`)

Entschieden: `get_product` nutzt das Repository, nicht die Route. Was es dafür braucht, ist in 6.6 und
6.7 gleich vorhanden:

- `parentId`: `ParentFkField(ProductDefinition::class)` → Feld `parentId`, Spalte `parent_id`;
  `NULL` beim Hauptprodukt. Variante → Hauptprodukt löst das Werkzeug selbst auf (die Route wählt
  dagegen die Haupt-/beste Variante für die Detailseite).
- Assoziationen: `properties` (vererbt) und `options` (Variantenoptionen, nicht vererbt), jeweils
  `property_group_option` mit `group`; `children` ist `ChildrenAssociationField`.
- `available`: gespeichertes, schreibgeschütztes Feld, gesetzt von `StockStorage::updateAvailableFlag()`
  (identisches SQL in beiden Versionen: bei Abverkauf `stock >= minPurchase`, sonst immer verfügbar;
  `isCloseout`/`minPurchase` vom Elternteil geerbt). Im Sales-Channel-Kontext liefert der
  Standard-`StockStorage::load()` nichts, es bleibt beim gespeicherten Wert.
- Varianten-Optionen in Gruppenreihenfolge: `ProductVariationBuilder` füllt `variation` beim Laden
  (wenn `options.group` geladen ist). `PropertyGroup.position` ist übersetzt; der Builder liest es nur
  in der Kontextsprache.
- Preise der Varianten (`calculatedPrice`) und `available` kommen beim Repository-Weg mit, wie bei der
  Route; es fehlt nichts.

## 3. Kategorien – `AbstractCategoryRoute`, `AbstractNavigationRoute`, `AbstractCategoryListRoute`

```php
namespace Shopware\Core\Content\Category\SalesChannel;

abstract class AbstractCategoryRoute
{
    abstract public function load(string $navigationId, Request $request, SalesChannelContext $context): CategoryRouteResponse;
}   // CategoryRouteResponse::getCategory(): CategoryEntity; $navigationId = CategoryRoute::HOME ('home') für die Startseite

abstract class AbstractNavigationRoute
{
    abstract public function load(string $activeId, string $rootId, Request $request, SalesChannelContext $context, Criteria $criteria): NavigationRouteResponse;
}   // NavigationRouteResponse::getCategories(): CategoryCollection (Request-Parameter: depth, buildTree)

abstract class AbstractCategoryListRoute
{
    abstract public function load(Criteria $criteria, SalesChannelContext $context): CategoryListRouteResponse;
}   // CategoryListRouteResponse::getCategories(): CategoryCollection
```

- Dienst-IDs: `…\CategoryRoute` (6.7 `CategoryRoute`, 6.6 `CachedCategoryRoute`),
  `…\NavigationRoute` (beide `TreeBuildingNavigationRoute`), `…\CategoryListRoute`.
- HTTP: `/store-api/category/{navigationId}`, `/store-api/navigation/{activeId}/{rootId}`,
  `/store-api/category`.
- `CategoryRoute` lädt die CMS-Seite mit – für eine Begriffssuche ungeeignet. Die Store-API
  filtert Kategorien nicht nach Begriff; dafür `sales_channel.category.repository` mit
  `ContainsFilter('name', …)` nutzen (siehe CLAUDE.md, Fallstricke).

## 4. `SalesChannelContext` und Preise

`Shopware\Core\System\SalesChannel\SalesChannelContext` (beide Versionen gleich):

| Methode | Rückgabe |
|---|---|
| `getSalesChannel()` | `SalesChannelEntity` (u. a. `getNavigationCategoryId()`, `getDomains(): ?SalesChannelDomainCollection`) |
| `getSalesChannelId()` | `string` |
| `getCurrencyId()` / `getCurrency()` | `string` / `CurrencyEntity` (ISO-Code, Symbol) |
| `getLanguageId()` / `getLanguageIdChain()` | `string` / `array` |
| `getContext()` | DAL-`Context` (für `EntityRepository`) |
| `getTaxState()` | `gross`/`net` |
| `getItemRounding()` | `CashRoundingConfig` |
| `getCustomer()` | `?CustomerEntity` |

**Woher kommt der Preis?** Nicht aus der Datenbank, sondern aus dem
`ProductSubscriber::salesChannelLoaded` (`SalesChannelEntityLoadedEvent` für
`sales_channel.product`), der `ProductPriceCalculator::calculate()` mit dem
`SalesChannelContext` aufruft. Deshalb gibt es berechnete Preise nur bei Produkten aus
`sales_channel.product.repository` bzw. den Store-API-Routen – **nicht** bei
`product.repository`.

`Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity`:

- `getCalculatedPrice(): CalculatedPrice` – Standardpreis für Menge 1.
- `getCalculatedPrices(): PriceCollection` – Staffel-/Regelpreise (leer, wenn keine).
- `getCalculatedCheapestPrice(): CalculatedCheapestPrice` – „ab“-Preis bei Varianten.
- `getSeoCategory(): ?CategoryEntity`.

`CalculatedPrice` liegt in `Shopware\Core\Checkout\Cart\Price\Struct\` (nicht unter
`Content\Product`): `getUnitPrice()`, `getTotalPrice()`, `getListPrice(): ?ListPrice`
(Streichpreis), `getRegulationPrice()`, `getCalculatedTaxes()`.

Response-Felder für ein Werkzeug-Ergebnis:

| Feld | Quelle |
|---|---|
| ID | `getId()` (`getParentId()` für den Hauptartikel) |
| Name | `getTranslation('name')` (übersetzt, inkl. Vererbung) |
| Produktnummer | `getProductNumber()` |
| Preis | Staffelpreise vorhanden → `getCalculatedPrices()->first()`, sonst `getCalculatedPrice()`; `getUnitPrice()` + Währung `getCurrency()->getIsoCode()` |
| Link | siehe Abschnitt 5 |

## 5. Storefront-Link eines Produkts ohne Request

Es gibt kein `SeoUrlGetterInterface`. Der Weg, den auch der Produktexport
(`ProductExportGenerator`) nimmt:

1. `SeoUrlPlaceholderHandlerInterface::generate('frontend.detail.page', ['productId' => $id])`
   liefert `124c71d524604ccbad6042edce3ac799/detail/<id>#` (Platzhalter, Router-Pfad). Ohne
   Main-Request ist der Base-Path leer – das passt für CLI/Messenger.
2. `SeoUrlPlaceholderHandlerInterface::replace($content, $host, $salesChannelContext)` ersetzt
   alle Platzhalter in einem Text per **einer** Abfrage durch die kanonische SEO-URL der
   Sprache/des Verkaufskanals (Fallback `/detail/<id>`) und setzt `$host` davor.
3. `$host` = URL einer `SalesChannelDomain` des Kanals mit passender Sprache (Domain-Liste aus
   `sales_channel_domain.repository` bzw. `getSalesChannel()->getDomains()`, falls geladen).

Dienst-ID: `Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface` (beide Versionen).
`frontend.detail.page` gehört zum Storefront-Bundle (`/detail/{productId}`); ohne Storefront
schlägt `generate()` fehl. Unterschied: 6.7 ersetzt bei Headless-Kanälen
(`SALES_CHANNEL_TYPE_API`) mit der externen Storefront-Domain; 6.6 nimmt immer `$host`.

Alternativ: Assoziation `seoUrls` an der Criteria laden (Filter `salesChannelId`, `languageId`,
`isCanonical = true`) und `getSeoUrls()->first()?->getSeoPathInfo()` mit dem Domain-Host
verbinden. Das spart den Placeholder-Umweg, braucht aber eigenen Fallback auf `/detail/<id>`.

`SeoUrlPersister` (`updateSeoUrls`) schreibt nur SEO-URLs und hilft beim Lesen nicht.

## 6. Dienst-IDs im Container

| Dienst-ID | 6.7.17.0 | 6.6.10.32 |
|---|---|---|
| `sales_channel.product.repository` | `SalesChannelRepository` | `SalesChannelRepository` |
| `sales_channel.category.repository` | `SalesChannelRepository` | `SalesChannelRepository` |
| `product.repository` | `EntityRepository` | `EntityRepository` |
| `category.repository` | `EntityRepository` | `EntityRepository` |
| `cms_page.repository` | `EntityRepository` | `EntityRepository` |
| `…\Search\ProductSearchRoute` | `ResolvedCriteriaProductSearchRoute` | `ResolvedCriteriaProductSearchRoute` |
| `…\Detail\ProductDetailRoute` | `ProductDetailRoute` | `CachedProductDetailRoute` |
| `…\Category\SalesChannel\CategoryRoute` | `CategoryRoute` | `CachedCategoryRoute` |
| `…\Category\SalesChannel\NavigationRoute` | `TreeBuildingNavigationRoute` | `TreeBuildingNavigationRoute` |
| `…\Seo\SeoUrlPlaceholderHandlerInterface` | `SeoUrlPlaceholderHandler` | `SeoUrlPlaceholderHandler` |

`SalesChannelRepository::search(Criteria $criteria, SalesChannelContext $context): EntitySearchResult`
und `searchIds(...)`: `IdSearchResult` – gleiche Signatur in beiden Versionen.

## 7. Unterschiede 6.6 ↔ 6.7 (Zusammenfassung)

1. **`limit` in der Suche:** In 6.6 übernimmt `ResolvedCriteriaProductSearchRoute` den Request
   per `RequestCriteriaBuilder` in die Criteria und setzt danach `setLimit(null)`; der
   `PagingListingProcessor` (6.6) liest nur die Criteria und fällt auf
   `core.listing.productsPerPage` (Standard 24) zurück. **`limit` wirkt in 6.6 nicht.** In 6.7
   liest der `PagingListingProcessor` `limit` direkt aus Body/Query (max. 100). Werkzeug-Folge:
   Ergebnis im Plugin selbst auf das gewünschte Limit kürzen, oder die Suche über
   `sales_channel.product.repository` bauen.
2. **Criteria aus dem Request:** 6.6 baut sie im Decorator, 6.7 im `CriteriaValueResolver`
   (HTTP-Ebene). Beim Prozessaufruf in 6.7 wird der Request also nicht mehr in die übergebene
   Criteria übersetzt – `aggregations`, `filter`, `includes` usw. müssen wir dort direkt an der
   `Criteria` setzen; die Listing-Parameter (Tabelle oben) wirken weiterhin über den Request.
3. **Cache-Decorators** (`Cached*Route`) gibt es nur in 6.6; 6.7 nutzt HTTP-Cache-Attribute.
4. **Produktdetail:** `skipCmsPage`/`skipConfigurator` nur in 6.7; Exception-Factory
   `productNotFound` (6.7) vs. `notFound` (6.6).
5. **Suchroute** akzeptiert in 6.7 zusätzlich `GET`; Extension-Points
   (`ProductSearchRouteExtension`, `ProductSearchResolveCriteriaExtension`) nur in 6.7.
6. **SEO-Ersetzung** in 6.7 mit Sonderfall für Headless-Kanäle.
7. `NotEqualsFilter` gibt es erst ab 6.7; für beide Versionen
   `new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter($field, $value)])` nutzen.
8. `RequestParamHelper::get` prüft in 6.7 die Request-Attribute nur noch mit Deprecation-Hinweis
   (Entfall in 6.8) – im Plugin Parameter immer in `query`/`request` setzen, nie in `attributes`.

## 8. Listing-Aggregationen und Kategorie-Basisfilter (Task 3.4)

Nachgelesen in `Content/Product/SalesChannel/Listing/` und `Content/Category/` beider Versionen.

**Gleich in 6.6 und 6.7**

- Feldnamen der Filter-Aggregationen: `ManufacturerListingFilterHandler` →
  `EntityAggregation('manufacturer', 'product.manufacturerId', 'product_manufacturer')`;
  `PropertyListingFilterHandler` → `TermsAggregation('properties', 'product.properties.id')` und
  `TermsAggregation('options', 'product.options.id')` (mit `property-whitelist` je in einer
  `FilterAggregation` auf `…groupId`); `PriceListingFilterHandler` →
  `StatsAggregation('price', 'product.cheapestPrice', max, min, sum: false, avg: false)`.
- `AggregationListingProcessor::prepare()` hängt die Aggregationen an die Criteria; aktive Filter
  kommen als **Post-Filter** dazu (wirken nicht auf Aggregationen). Mit `reduce-aggregations` wird
  jede Aggregation in eine `FilterAggregation` mit den übrigen aktiven Filtern verpackt.
- `ProductListingLoader::load()` ruft `resolveIds($clone)` (fügt `displayGroup`-Gruppierung und
  -Filter an `$clone`) und danach `productRepository->aggregate($clone)`. Der `EntityAggregator`
  setzt `resetGroupFields()` und `resetPostFilters()`, behält aber Filter, Begriff und den
  `displayGroup`-Filter. Terms-Buckets zählen `COUNT(product.id)` – Zeilen, nicht Familien; das
  Listing zeigt keine Zählung an.
- Eigenschaften-Auswertung (`process()`): Options-IDs aus `properties` ∪ `options`, Optionen laden,
  nur Gruppen mit `filterable = true`, nach Gruppe sortiert (`sortByPositions`, `sortByConfig`).
- `manufacturerId`, `propertyIds`, `optionIds` sind vererbte Felder (`Inherited`), `displayGroup`
  ist ein `StringField` (nicht vererbt). `CountAggregation` erzeugt `COUNT(DISTINCT …)`, als
  verschachtelte Aggregation einer `TermsAggregation` je Bucket.
- Kategorien: Erreichbar sind Kategorien unter Navigations-, Footer- oder Service-Wurzel
  (`CategoryListRoute`: `EqualsFilter('id', $root)` oder `ContainsFilter('path', '|root|')`;
  `NavigationRoute::validate()` mit derselben Pfadprüfung). Inaktive oder unsichtbare Kategorien
  entfernt `TreeBuildingNavigationRoute::buildTree()` bzw. `NavigationLoader` **nach** dem Laden
  (samt ihrer Unterbäume). `name` ist ein `TranslatedField`; Filter und Sortierung darauf nutzen
  `COALESCE` über die Sprachkette (`EntityDefinitionQueryHelper::getTranslationFieldAccessor`).

**Unterschiede**

| Stelle | 6.6.10.32 | 6.7.17.0 |
|---|---|---|
| `PropertyListingFilterHandler::process()` | Optionen per `RepositoryIterator` (500er-Blöcke) mit Assoziation `group` und `EqualsFilter('group.filterable', true)`, dann `groupByPropertyGroups()` | Optionen in 1000er-Blöcken ohne Gruppe; Gruppen separat mit `EqualsFilter('filterable', true)` laden; `sortByConfig($localeCode)` |
| `PriceListingFilterHandler` | `$request->get('min-price')` | `RequestParamHelper::get($request, 'min-price')` |
| `ManufacturerListingFilterHandler` | `!empty($ids)` | `$ids !== []` (gleiche Wirkung) |
| `ProductListingLoader::addGrouping()` | `NotFilter(AND, [EqualsFilter('displayGroup', null)])` | `NotEqualsFilter('displayGroup', null)` |
| Kategorie-Ebenen der Navigation | `NavigationRoute` lädt selbst (`ContainsFilter('path')` + `RangeFilter('level')`) | ausgelagert in `DefaultCategoryLevelLoader::loadLevels()` (gleiche Filter, zusätzlich Zählung sichtbarer Kinder) |

Folge für das Plugin: `get_facets` nutzt die Listing-Felder mit normalen Filtern (keine Post-Filter,
die Facetten beschreiben die gefilterte Treffermenge), zählt Familien über
`CountAggregation('product.displayGroup')` und lädt Optionen wie 6.6 (eine Abfrage mit
`group.filterable`). `get_categories` nutzt `category.repository` mit Wurzel-Pfadfilter und
`active`/`visible` als DAL-Filter – in beiden Versionen gleich.

## 9. Links zu CMS-Seiten und Gebietsschema einer Sprache (Task 3.6)

**CMS-Routen im Storefront** (`Storefront\Controller\CmsController`, 6.6.10.32 und 6.7.17.0 gleich):

| Route | Pfad | Parameter | Wirkung |
|---|---|---|---|
| `frontend.cms.page` | `/widgets/cms/{id}` | `id` (Standard `null`) | Nur das Layout ohne Seitenrahmen (`page/content/detail.html.twig`), für Modals/AJAX; `x-robots-tag: noindex` |
| `frontend.cms.page.full` | `/page/cms/{id}` | `id` (Pflicht) | Ganze Seite mit Header/Footer (`page/content/index.html.twig`); `noindex` |
| `frontend.cms.navigation.page` | `/widgets/cms/navigation/{navigationId}` | `navigationId` | Widget einer Kategorie |

- Einen Parameter `pageId` gibt es bei keiner CMS-Route; ein unbekannter Parameter landet beim
  Router als Query-String.
- SEO-URL-Routen (`Storefront\Framework\Seo\SeoUrlRoute`) gibt es nur für Produkt
  (`frontend.detail.page`), Kategorie (`frontend.navigation.page`) und Landingpage
  (`frontend.landing.page`), in beiden Versionen. Für CMS-Seiten erzeugt Shopware **keine** SEO-URL.
- `SeoUrlPlaceholderHandler::replace()` (6.6 und 6.7 gleich) sucht in `seo_url` per `path_info`
  (`is_canonical = 1`, `is_deleted = 0`, Sprache **des Kontexts**, Sales Channel des Kontexts oder
  `NULL`). Ein manuell angelegter Eintrag mit `path_info = /page/cms/<id>` wird also genutzt; sonst
  bleibt der Pfad. Signatur in beiden Versionen: `generate($name, array $parameters = []): string`,
  `replace(string $content, string $host, SalesChannelContext $context): string`.
- Ohne Storefront-Bundle kennt der Router die Route nicht: `generate()` wirft
  `Symfony\Component\Routing\Exception\RouteNotFoundException`.

**Gebietsschema einer Sprache:** `LanguageDefinition` hat `FkField('locale_id', 'localeId')` und
`ManyToOneAssociationField('locale', 'locale_id', LocaleDefinition::class)`; `LanguageEntity::getLocale():
?LocaleEntity`, `LocaleEntity::getCode(): string` (z. B. `en-GB`) – in 6.6 und 6.7 gleich. Laden über
`language.repository` mit `Criteria($ids)` und `addAssociation('locale')`.
