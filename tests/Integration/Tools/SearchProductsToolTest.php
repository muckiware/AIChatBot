<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Tools;

use AiChat\Service\Tools\ProductCard;
use AiChat\Service\Tools\ProductLinkBuilder;
use AiChat\Service\Tools\ProductSearchCriteriaBuilder;
use AiChat\Service\Tools\ProductTermWordsFilter;
use AiChat\Service\Tools\SearchProductsTool;
use AiChat\Service\Tools\ToolResult;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Task 3.3: search_products searches the sales channel's products through
 * sales_channel.product.repository, one item per product family.
 */
#[CoversClass(SearchProductsTool::class)]
#[CoversClass(ProductSearchCriteriaBuilder::class)]
#[CoversClass(ProductTermWordsFilter::class)]
#[CoversClass(ProductLinkBuilder::class)]
#[CoversClass(ProductCard::class)]
final class SearchProductsToolTest extends TestCase
{
    use KernelTestBehaviour;

    private const DOMAIN = 'https://aichat-search.example';

    private Connection $connection;

    private string $germanId;

    private string $salesChannelId;

    private string $categoryId;

    private string $childCategoryId;

    /** @var array<string, string> product key => id */
    private array $products = [];

    /** @var array<string, string> option key => id */
    private array $options = [];

    /** @var list<string> */
    private array $groupIds = [];

    /** @var array<string, string> manufacturer key => id */
    private array $manufacturers = [];

    private SalesChannelContext $salesChannelContext;

    private SearchProductsTool $tool;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;

        $this->germanId = $this->germanLanguageId();
        $this->salesChannelId = $this->createSalesChannel();
        $this->childCategoryId = Uuid::randomHex();
        $this->categoryId = $this->createCategory();
        $this->createProperties();
        $this->createProducts();
        $this->salesChannelContext = $this->createSalesChannelContext();
        $this->tool = $this->createTool($this->productRepository());
    }

    protected function tearDown(): void
    {
        $context = Context::createDefaultContext();
        $this->repository('product.repository')->delete(
            array_map(static fn (string $id): array => ['id' => $id], array_values($this->products)),
            $context
        );
        $this->repository('property_group.repository')->delete(
            array_map(static fn (string $id): array => ['id' => $id], $this->groupIds),
            $context
        );
        $this->repository('product_manufacturer.repository')->delete(
            array_map(static fn (string $id): array => ['id' => $id], array_values($this->manufacturers)),
            $context
        );
        $this->repository('category.repository')->delete([['id' => $this->categoryId]], $context);
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], $context);
    }

    public function testSucheOhneFilterLiefertAlleDreiProduktfamilienMitBruttopreisWaehrungUndLink(): void
    {
        $data = $this->search(['term' => 'Kaffee']);

        self::assertSame(3, $data['total'], 'total zählt Produktfamilien; das nur per Link sichtbare Produkt fehlt.');
        self::assertSame(8, $data['limit'], 'Ohne limit gilt der Standard 8.');
        self::assertFalse($data['isEmpty']);
        $items = $this->itemsByFamily($data);
        self::assertSame(['AICHAT-1', 'AICHAT-2', 'AICHAT-3'], array_keys($items), 'Je Produktfamilie genau ein Item.');

        $expectedPrices = $this->grossPrices();
        foreach ($items as $item) {
            self::assertEqualsWithDelta($expectedPrices[$item['productNumber']], $item['price'], 0.001, 'Der Preis ist der Bruttopreis des Produkts.');
            self::assertSame('EUR', $item['currency']);
            self::assertStringStartsWith(self::DOMAIN . '/', $item['link'], 'Der Link beginnt mit der Domain des Sales Channels.');
            self::assertStringContainsString('Kaffee', $item['name'], 'Der Name ist übersetzt (Variante erbt ihn).');
        }
        self::assertContains($items['AICHAT-1']['productId'], [$this->products['coffee1'], $this->products['variant']]);
    }

    public function testPreisobergrenzeLiefertNurProdukteBisFuenfzigEuro(): void
    {
        $data = $this->search(['term' => 'Kaffee', 'price_max' => 50]);

        self::assertSame(2, $data['total']);
        $items = $this->itemsByFamily($data);
        self::assertSame(['AICHAT-1', 'AICHAT-2'], array_keys($items));
        foreach ($items as $item) {
            self::assertLessThanOrEqual(50.0, $item['price'], 'Alle Preise liegen bei höchstens 50 €.');
        }
    }

    public function testPreisuntergrenzeLiefertNurTeurereProdukte(): void
    {
        $data = $this->search(['term' => 'Kaffee', 'price_min' => 40, 'price_max' => 100]);

        self::assertSame(['AICHAT-2', 'AICHAT-3'], array_keys($this->itemsByFamily($data)));
    }

    public function testLimitEinsLiefertEinItemAberDieGesamtzahl(): void
    {
        $data = $this->search(['term' => 'Kaffee', 'limit' => 1]);

        self::assertCount(1, $data['items']);
        self::assertSame(3, $data['total'], 'total nennt alle Treffer, nicht nur die gelieferten.');
        self::assertSame(1, $data['limit']);
    }

    public function testKeinTrefferIstLeer(): void
    {
        $result = $this->tool->execute(['term' => 'Zzz'], $this->salesChannelContext);

        self::assertNull($result->error);
        self::assertTrue($result->isEmpty, 'Ohne Treffer ist das Ergebnis als leer markiert.');
        self::assertSame(['total' => 0, 'items' => [], 'limit' => 8, 'isEmpty' => true], $result->data);
    }

    public function testProProduktfamilieGenauEinItemKeineDublette(): void
    {
        // Single word: the DAL term search OR-combines words, "Kaffee Crema" would match all coffees.
        $data = $this->search(['term' => 'Crema']);

        self::assertSame(1, $data['total'], 'Elternteil und Variante bilden eine Familie.');
        self::assertCount(1, $data['items'], 'Elternteil und Variante erscheinen nicht beide.');
        // Which row represents the family is Shopware's choice (6.7: variant, 6.6 with a later added variant: parent).
        self::assertContains($data['items'][0]['productId'], [$this->products['coffee1'], $this->products['variant']]);
    }

    public function testMehrwortbegriffVerlangtAlleWoerter(): void
    {
        // With OR, "Kaffee Crema" matched all three coffee families (every name contains "Kaffee").
        $data = $this->search(['term' => 'Kaffee Crema']);

        self::assertSame(1, $data['total'], 'Nur die Familie, deren Name beide Wörter enthält, trifft zu.');
        self::assertSame(['AICHAT-1'], array_keys($this->itemsByFamily($data)));
    }

    public function testMehrwortbegriffOhneGemeinsamenTrefferIstLeer(): void
    {
        // With OR, "Crema Espresso" matched two families, each containing one of the words.
        $data = $this->search(['term' => 'Crema Espresso']);

        self::assertSame(0, $data['total'], 'Kein Produkt enthält beide Wörter.');
        self::assertTrue($data['isEmpty']);
    }

    public function testWortTrifftAuchUeberDieProduktnummerZu(): void
    {
        $data = $this->search(['term' => 'Espresso AICHAT-2']);

        self::assertSame(['AICHAT-2'], array_keys($this->itemsByFamily($data)), 'Ein Wort trifft wie die Shop-Suche auch über die Produktnummer zu.');
    }

    public function testVonMehrAlsVierWoerternZaehlenDieErstenVier(): void
    {
        // Fifth word "Zzz" matches nothing; it is ignored, the first four all match family AICHAT-1.
        $data = $this->search(['term' => 'Kaffee Crema AICHAT-1 AICHAT Zzz']);

        self::assertSame(['AICHAT-1'], array_keys($this->itemsByFamily($data)), 'Nur die ersten vier Wörter müssen zutreffen.');
    }

    public function testOhneSuchbegriffLiefertAlleProduktfamilienNachNameSortiert(): void
    {
        $data = $this->search([]);

        self::assertSame(4, $data['total'], 'Ohne term: alle per Suche sichtbaren Produktfamilien des Sales Channels.');
        self::assertSame(
            ['Grüner Tee', 'Kaffee Bohnen Premium', 'Kaffee Crema', 'Kaffee Espresso'],
            array_column($data['items'], 'name'),
            'Ohne Suchbegriff (kein Score) sind die Treffer nach Name sortiert.'
        );
    }

    public function testLeererSuchbegriffEntfaelltFilterUndLimitGeltenWeiter(): void
    {
        $data = $this->search(['term' => '   ', 'price_max' => 30, 'limit' => 1]);

        self::assertSame(2, $data['total'], 'Nur der Preisfilter wirkt: Grüner Tee (10 €) und Kaffee Crema (25 €).');
        self::assertSame(['Grüner Tee'], array_column($data['items'], 'name'), 'limit 1 liefert den ersten Treffer nach Name.');
    }

    public function testUngueltigeArgumenteRufenDasRepositoryNichtAuf(): void
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::never())->method('search');

        $result = $this->createTool($repository)->execute(['term' => 'Kaffee', 'limit' => '5'], $this->salesChannelContext);

        self::assertSame('Argument "limit" must be of type integer.', $result->error);
        self::assertSame([], $result->data);
    }

    public function testLimitAusserhalbDesBereichsIstEinFehler(): void
    {
        $result = $this->tool->execute(['term' => 'Kaffee', 'limit' => 21], $this->salesChannelContext);

        self::assertSame('Argument "limit" must be <= 20.', $result->error);
    }

    public function testKategorieFilterSchliesstUnterkategorienEin(): void
    {
        $data = $this->search(['term' => 'Kaffee', 'category_ids' => [$this->categoryId]]);

        self::assertSame(['AICHAT-2'], array_keys($this->itemsByFamily($data)), 'Produkt 2 liegt in einer Unterkategorie.');
    }

    public function testEigenschaftenSindInnerhalbEinerGruppeOderVerknuepft(): void
    {
        $data = $this->search(['term' => 'Kaffee', 'properties' => [$this->options['dark'], $this->options['light']]]);

        self::assertSame(3, $data['total'], 'dunkel ODER hell trifft alle drei Familien.');
    }

    public function testEigenschaftenVerschiedenerGruppenSindUndVerknuepft(): void
    {
        $data = $this->search(['term' => 'Kaffee', 'properties' => [$this->options['dark'], $this->options['brazil']]]);

        self::assertSame(['AICHAT-1'], array_keys($this->itemsByFamily($data)), 'dunkel UND Brasilien trifft nur Familie 1.');
    }

    public function testHerstellerFilterLiefertNurProdukteDiesesHerstellers(): void
    {
        $data = $this->search(['term' => 'Kaffee', 'manufacturer_ids' => [$this->manufacturers['roastery']]]);

        self::assertSame(['AICHAT-1', 'AICHAT-2'], array_keys($this->itemsByFamily($data)), 'Nur die Familien der Rösterei.');
    }

    public function testMehrereHerstellerSindOderVerknuepft(): void
    {
        $data = $this->search(['term' => 'Kaffee', 'manufacturer_ids' => [$this->manufacturers['roastery'], strtoupper($this->manufacturers['estate'])]]);

        self::assertSame(3, $data['total'], 'Rösterei ODER Plantage trifft alle drei Familien (IDs auch in Großbuchstaben).');
    }

    public function testUngueltigeHerstellerIdIstEinFehlerOhneRepositoryAufruf(): void
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::never())->method('search');

        $result = $this->createTool($repository)->execute(
            ['term' => 'Kaffee', 'manufacturer_ids' => [$this->manufacturers['roastery'], 'geheim']],
            $this->salesChannelContext
        );

        self::assertSame('Argument "manufacturer_ids" must contain only valid ids.', $result->error);
        self::assertStringNotContainsString('geheim', (string) $result->error);
    }

    public function testUnbekannteEigenschaftLiefertKeinenTreffer(): void
    {
        $data = $this->search(['term' => 'Kaffee', 'properties' => [Uuid::randomHex()]]);

        self::assertSame(0, $data['total'], 'Eine unbekannte Option darf den Filter nicht aufheben.');
    }

    public function testUngueltigeIdsSindEinFehlerOhneWert(): void
    {
        $result = $this->tool->execute(['term' => 'Kaffee', 'category_ids' => ['geheim']], $this->salesChannelContext);

        self::assertSame('Argument "category_ids" must contain only valid ids.', $result->error);
        self::assertStringNotContainsString('geheim', (string) $result->error);
    }

    public function testRepositoryFehlerWirdZuAllgemeinerMeldung(): void
    {
        $repository = $this->createStub(SalesChannelRepository::class);
        $repository->method('search')->willThrowException(new \RuntimeException('SQL with Kaffee'));

        $result = $this->createTool($repository)->execute(['term' => 'Kaffee'], $this->salesChannelContext);

        self::assertSame('Product search failed', $result->error);
    }

    public function testSchemaUndNameFuerDasModell(): void
    {
        self::assertSame('search_products', $this->tool->name());
        self::assertNotSame('', $this->tool->description());
        $parameters = $this->tool->parameters();
        self::assertSame([], $parameters['required'], 'term ist optional (allgemeine Fragen ohne Suchbegriff).');
        self::assertStringContainsString('Optional', $parameters['properties']['term']['description'] ?? '', 'Die Beschreibung von term nennt ihn optional.');
        self::assertSame(['term', 'category_ids', 'properties', 'manufacturer_ids', 'price_min', 'price_max', 'limit'],array_keys((array) $parameters['properties']));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{total: int, items: list<array{productId: string, name: string, productNumber: string, link: string, price: float, currency: string}>, limit: int, isEmpty: bool}
     */
    private function search(array $arguments): array
    {
        $result = $this->tool->execute($arguments, $this->salesChannelContext);
        self::assertInstanceOf(ToolResult::class, $result);
        self::assertNull($result->error, 'Die Suche darf keinen Fehler liefern.');

        /** @var array{total: int, items: list<array{productId: string, name: string, productNumber: string, link: string, price: float, currency: string}>, limit: int, isEmpty: bool} $data */
        $data = $result->data;
        self::assertSame($data['total'] === 0, $result->isEmpty);

        return $data;
    }

    /**
     * @param array{items: list<array{productNumber: string, productId: string, name: string, link: string, price: float, currency: string}>} $data
     *
     * @return array<string, array{productNumber: string, productId: string, name: string, link: string, price: float, currency: string}> keyed by family (parent product number)
     */
    private function itemsByFamily(array $data): array
    {
        $items = [];
        foreach ($data['items'] as $item) {
            $family = preg_replace('/-V$/', '', $item['productNumber']);
            self::assertArrayNotHasKey($family, $items, 'Eine Produktfamilie darf nur einmal vorkommen.');
            $items[$family] = $item;
        }
        ksort($items);

        return $items;
    }

    /** @return array<string, float> product number => gross price, read through product.repository (inheritance on) */
    private function grossPrices(): array
    {
        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(true);
        $products = $this->repository('product.repository')->search(new Criteria(array_values($this->products)), $context);

        $prices = [];
        foreach ($products->getEntities() as $product) {
            self::assertInstanceOf(ProductEntity::class, $product);
            $price = $product->getPrice()?->first();
            self::assertNotNull($price);
            $prices[$product->getProductNumber()] = $price->getGross();
        }

        return $prices;
    }

    private function createTool(SalesChannelRepository $repository): SearchProductsTool
    {
        $handler = self::getContainer()->get(SeoUrlPlaceholderHandlerInterface::class);
        self::assertInstanceOf(SeoUrlPlaceholderHandlerInterface::class, $handler);

        return new SearchProductsTool(
            $repository,
            new ProductSearchCriteriaBuilder($this->connection, $this->termWordsFilter()),
            new ProductLinkBuilder($handler),
            new NullLogger(),
        );
    }

    private function termWordsFilter(): ProductTermWordsFilter
    {
        $filter = self::getContainer()->get(ProductTermWordsFilter::class);
        self::assertInstanceOf(ProductTermWordsFilter::class, $filter);

        return $filter;
    }

    private function productRepository(): SalesChannelRepository
    {
        $repository = self::getContainer()->get('sales_channel.product.repository');
        self::assertInstanceOf(SalesChannelRepository::class, $repository);

        return $repository;
    }

    private function createSalesChannelContext(): SalesChannelContext
    {
        $factory = self::getContainer()->get(SalesChannelContextFactory::class);
        self::assertInstanceOf(AbstractSalesChannelContextFactory::class, $factory);

        return $factory->create(Uuid::randomHex(), $this->salesChannelId);
    }

    private function createProducts(): void
    {
        $this->products = [
            'coffee1' => Uuid::randomHex(),
            'variant' => Uuid::randomHex(),
            'coffee2' => Uuid::randomHex(),
            'coffee3' => Uuid::randomHex(),
            'tea' => Uuid::randomHex(),
            'linkOnly' => Uuid::randomHex(),
        ];
        $search = ProductVisibilityDefinition::VISIBILITY_ALL;
        $link = ProductVisibilityDefinition::VISIBILITY_LINK;
        $this->manufacturers = ['roastery' => Uuid::randomHex(), 'estate' => Uuid::randomHex()];
        $this->repository('product_manufacturer.repository')->create([
            ['id' => $this->manufacturers['roastery'], 'name' => 'AiChat Rösterei'],
            ['id' => $this->manufacturers['estate'], 'name' => 'AiChat Plantage'],
        ], Context::createDefaultContext());

        $this->repository('product.repository')->create([
            $this->product('coffee1', 'AICHAT-1', 'Kaffee Crema', 25.0, $search, ['dark', 'brazil'], [], 'roastery'),
            $this->product('coffee2', 'AICHAT-2', 'Kaffee Espresso', 45.0, $search, ['light', 'brazil'], [['id' => $this->childCategoryId]], 'roastery'),
            $this->product('coffee3', 'AICHAT-3', 'Kaffee Bohnen Premium', 80.0, $search, ['dark', 'colombia'], [], 'estate'),
            $this->product('tea', 'AICHAT-4', 'Grüner Tee', 10.0, $search, []),
            $this->product('linkOnly', 'AICHAT-5', 'Kaffee Geheimsorte', 30.0, $link, [], [], 'roastery'),
        ], Context::createDefaultContext());

        $this->repository('product.repository')->create([[
            'id' => $this->products['variant'],
            'parentId' => $this->products['coffee1'],
            'productNumber' => 'AICHAT-1-V',
            'stock' => 10,
        ]], Context::createDefaultContext());
    }

    /**
     * @param list<string> $options
     * @param list<array{id: string}> $categories
     *
     * @return array<string, mixed>
     */
    private function product(string $key, string $number, string $name, float $gross, int $visibility, array $options, array $categories = [], ?string $manufacturer = null): array
    {
        return [
            'manufacturerId' => $manufacturer === null ? null : $this->manufacturers[$manufacturer],
            'id' => $this->products[$key],
            'productNumber' => $number,
            'stock' => 10,
            'active' => true,
            'translations' => [Defaults::LANGUAGE_SYSTEM => ['name' => $name], $this->germanId => ['name' => $name]],
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 2), 'linked' => false]],
            'taxId' => $this->firstId('tax'),
            'visibilities' => [['salesChannelId' => $this->salesChannelId, 'visibility' => $visibility]],
            'properties' => array_map(fn (string $option): array => ['id' => $this->options[$option]], $options),
            'categories' => $categories,
        ];
    }

    private function createProperties(): void
    {
        $this->options = ['dark' => Uuid::randomHex(), 'light' => Uuid::randomHex(), 'brazil' => Uuid::randomHex(), 'colombia' => Uuid::randomHex()];
        $this->groupIds = [Uuid::randomHex(), Uuid::randomHex()];

        $this->repository('property_group.repository')->create([
            ['id' => $this->groupIds[0], 'name' => 'Röstung', 'options' => [
                ['id' => $this->options['dark'], 'name' => 'dunkel'],
                ['id' => $this->options['light'], 'name' => 'hell'],
            ]],
            ['id' => $this->groupIds[1], 'name' => 'Herkunft', 'options' => [
                ['id' => $this->options['brazil'], 'name' => 'Brasilien'],
                ['id' => $this->options['colombia'], 'name' => 'Kolumbien'],
            ]],
        ], Context::createDefaultContext());
    }

    /** Parent category (filtered) with a child category the product is assigned to. */
    private function createCategory(): string
    {
        $parentId = Uuid::randomHex();
        $this->repository('category.repository')->create([[
            'id' => $parentId,
            'name' => 'AiChat Kaffee',
            'children' => [['id' => $this->childCategoryId, 'name' => 'AiChat Espresso']],
        ]], Context::createDefaultContext());

        return $parentId;
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $languages = array_values(array_unique([$this->germanId, Defaults::LANGUAGE_SYSTEM]));
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat search test',
            'active' => true,
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'languageId' => $this->germanId,
            'currencyId' => Defaults::CURRENCY,
            'paymentMethodId' => $this->firstId('payment_method'),
            'shippingMethodId' => $this->firstId('shipping_method'),
            'countryId' => $this->firstId('country'),
            'customerGroupId' => $this->firstId('customer_group'),
            'navigationCategoryId' => (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM category WHERE parent_id IS NULL LIMIT 1'),
            'languages' => array_map(static fn (string $languageId): array => ['id' => $languageId], $languages),
            'currencies' => [['id' => Defaults::CURRENCY]],
            'domains' => [[
                'url' => self::DOMAIN,
                'languageId' => $this->germanId,
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->firstId('snippet_set'),
            ]],
        ]], Context::createDefaultContext());

        return $id;
    }

    private function germanLanguageId(): string
    {
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(language.id)) FROM language INNER JOIN locale ON locale.id = language.locale_id WHERE locale.code = ?',
            ['de-DE']
        );
        self::assertIsString($id, 'Die Testinstallation braucht die Sprache de-DE.');

        return $id;
    }

    private function firstId(string $table): string
    {
        return (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM `' . $table . '` LIMIT 1');
    }

    private function repository(string $id): EntityRepository
    {
        $repository = self::getContainer()->get($id);
        self::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
