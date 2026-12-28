<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Tools;

use AiChat\Service\Tools\Facet;
use AiChat\Service\Tools\FacetAggregations;
use AiChat\Service\Tools\FacetLoader;
use AiChat\Service\Tools\FacetOption;
use AiChat\Service\Tools\GetFacetsTool;
use AiChat\Service\Tools\IdListArgumentValidator;
use AiChat\Service\Tools\ProductSearchCriteriaBuilder;
use AiChat\Service\Tools\ProductTermWordsFilter;
use AiChat\Service\Tools\ToolResult;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Task 3.4: get_facets returns manufacturers, property groups and the price range of the products
 * matching a term, counted per product family, with the base rules of search_products.
 */
#[CoversClass(GetFacetsTool::class)]
#[CoversClass(FacetAggregations::class)]
#[CoversClass(FacetLoader::class)]
#[CoversClass(Facet::class)]
#[CoversClass(FacetOption::class)]
#[CoversClass(IdListArgumentValidator::class)]
#[CoversClass(ProductSearchCriteriaBuilder::class)]
#[CoversClass(ProductTermWordsFilter::class)]
final class GetFacetsToolTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    private string $germanId;

    private string $salesChannelId;

    /** @var array<string, string> key => id (products, manufacturers, groups, options) */
    private array $ids = [];

    private SalesChannelContext $salesChannelContext;

    private GetFacetsTool $tool;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;

        $this->germanId = $this->germanLanguageId();
        $this->salesChannelId = $this->createSalesChannel();
        $this->createManufacturersAndProperties();
        $this->createProducts();
        $this->salesChannelContext = $this->createSalesChannelContext();
        $this->tool = $this->createTool($this->productRepository());
    }

    protected function tearDown(): void
    {
        $context = Context::createDefaultContext();
        $this->delete('product.repository', ['coffee1', 'coffee2', 'coffee3', 'hidden', 'tea'], $context);
        $this->delete('property_group.repository', ['roast', 'size', 'internal'], $context);
        $this->delete('product_manufacturer.repository', ['roastery', 'estate'], $context);
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], $context);
    }

    public function testFacettenFuerKaffeeMitHerstellernEigenschaftenUndPreis(): void
    {
        $data = $this->facets(['term' => 'Kaffee']);

        self::assertSame(3, $data['total'], 'Drei Produktfamilien; das nur per Link sichtbare Produkt fehlt.');
        self::assertFalse($data['isEmpty']);
        self::assertSame(['manufacturer', 'Größe', 'Röstgrad'], array_column($data['facets'], 'name'), 'Hersteller zuerst, dann Gruppen nach Name; die nicht filterbare Gruppe fehlt.');
        self::assertSame(
            [['id' => $this->ids['roastery'], 'name' => 'AiChat Rösterei', 'count' => 2], ['id' => $this->ids['estate'], 'name' => 'AiChat Plantage', 'count' => 1]],
            $this->facet($data, 'manufacturer'),
            'Hersteller mit ID, übersetztem Namen und Zahl der Familien, absteigend sortiert.'
        );
        self::assertSame(
            [['id' => $this->ids['medium'], 'name' => 'Mittel', 'count' => 2], ['id' => $this->ids['dark'], 'name' => 'Dunkel', 'count' => 1]],
            $this->facet($data, 'Röstgrad'),
            'Options-IDs mit Zählung je Familie.'
        );
        self::assertSame(['min' => 25.0, 'max' => 80.0, 'currency' => 'EUR'], $data['price']);
    }

    public function testPreisobergrenzeZaehltNurDieTreffer(): void
    {
        $data = $this->facets(['term' => 'Kaffee', 'price_max' => 50]);

        self::assertSame(2, $data['total']);
        self::assertSame([['id' => $this->ids['roastery'], 'name' => 'AiChat Rösterei', 'count' => 2]], $this->facet($data, 'manufacturer'), 'Die Plantage (80 €) entfällt.');
        self::assertSame(
            [['id' => $this->ids['dark'], 'name' => 'Dunkel', 'count' => 1], ['id' => $this->ids['medium'], 'name' => 'Mittel', 'count' => 1]],
            $this->facet($data, 'Röstgrad'),
            'Gleiche Zählung: nach Name sortiert.'
        );
        self::assertSame(['min' => 25.0, 'max' => 45.0, 'currency' => 'EUR'], $data['price']);
    }

    public function testVariantenZaehlenAlsEineFamilie(): void
    {
        $data = $this->facets(['term' => 'Crema']);

        self::assertSame(1, $data['total'], 'Elternteil und zwei Varianten bilden eine Familie.');
        self::assertSame([['id' => $this->ids['roastery'], 'name' => 'AiChat Rösterei', 'count' => 1]], $this->facet($data, 'manufacturer'), 'Geerbter Hersteller zählt die Familie einmal.');
        self::assertSame([['id' => $this->ids['medium'], 'name' => 'Mittel', 'count' => 1]], $this->facet($data, 'Röstgrad'), 'Geerbte Eigenschaft zählt die Familie einmal.');
        self::assertSame(
            [['id' => $this->ids['kg1'], 'name' => '1 kg', 'count' => 1], ['id' => $this->ids['g500'], 'name' => '500 g', 'count' => 1]],
            $this->facet($data, 'Größe'),
            'Variantenoptionen erscheinen als Eigenschaften der Familie.'
        );
    }

    public function testInDerSucheNichtSichtbaresProduktFehltInAllenZaehlungen(): void
    {
        $data = $this->facets(['term' => 'Geheimsorte']);

        self::assertTrue($data['isEmpty'], 'Das nur per Link sichtbare Produkt wird nicht gezählt.');
    }

    public function testKategorieFilterWirkt(): void
    {
        $data = $this->facets(['term' => 'Kaffee', 'category_ids' => [Uuid::randomHex()]]);

        self::assertSame(0, $data['total'], 'Eine Kategorie ohne Produkte liefert keine Treffer.');
    }

    public function testMehrwortbegriffZaehltNurProdukteMitAllenWoertern(): void
    {
        // With OR, "Kaffee Espresso" counted all three coffee families.
        $data = $this->facets(['term' => 'Kaffee Espresso']);

        self::assertSame(1, $data['total'], 'Nur die Familie mit beiden Wörtern im Namen zählt.');
        self::assertSame([['id' => $this->ids['roastery'], 'name' => 'AiChat Rösterei', 'count' => 1]], $this->facet($data, 'manufacturer'));
        self::assertSame(['min' => 45.0, 'max' => 45.0, 'currency' => 'EUR'], $data['price']);
    }

    public function testMehrwortbegriffOhneGemeinsamenTrefferIstLeer(): void
    {
        $result = $this->tool->execute(['term' => 'Crema Espresso'], $this->salesChannelContext);

        self::assertNull($result->error);
        self::assertTrue($result->isEmpty, 'Kein Produkt enthält beide Wörter.');
    }

    public function testKeinTrefferIstLeer(): void
    {
        $result = $this->tool->execute(['term' => 'Zzz'], $this->salesChannelContext);

        self::assertNull($result->error);
        self::assertTrue($result->isEmpty);
        self::assertSame(['total' => 0, 'facets' => [], 'price' => null, 'isEmpty' => true], $result->data);
    }

    public function testUngueltigeArgumenteRufenDasRepositoryNichtAuf(): void
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::never())->method('searchIds');
        $repository->expects(self::never())->method('aggregate');
        $repository->expects(self::never())->method('search');

        $tool = $this->createTool($repository);
        $result = $tool->execute(['term' => 'Kaffee', 'price_min' => 'viel'], $this->salesChannelContext);
        self::assertSame('Argument "price_min" must be of type number.', $result->error);
        self::assertSame([], $result->data);

        $result = $tool->execute(['term' => 'Kaffee', 'category_ids' => ['geheim']], $this->salesChannelContext);
        self::assertSame('Argument "category_ids" must contain only valid ids.', $result->error);
    }

    public function testFremdeArgumenteWerdenNichtAlsFilterGenutzt(): void
    {
        $data = $this->facets(['term' => 'Kaffee', 'properties' => ['kein-hex'], 'manufacturer_ids' => [Uuid::randomHex()]]);

        self::assertSame(3, $data['total'], 'get_facets kennt nur term, category_ids und Preisgrenzen.');
    }

    public function testRepositoryFehlerWirdZuAllgemeinerMeldung(): void
    {
        $repository = $this->createStub(SalesChannelRepository::class);
        $repository->method('searchIds')->willThrowException(new \RuntimeException('SQL with Kaffee'));

        $result = $this->createTool($repository)->execute(['term' => 'Kaffee'], $this->salesChannelContext);

        self::assertSame('Facet search failed', $result->error);
        self::assertSame([], $result->data);
    }

    public function testSchemaUndNameFuerDasModell(): void
    {
        self::assertSame('get_facets', $this->tool->name());
        self::assertNotSame('', $this->tool->description());
        $parameters = $this->tool->parameters();
        self::assertSame(['term'], $parameters['required']);
        self::assertSame(['term', 'category_ids', 'price_min', 'price_max'], array_keys((array) $parameters['properties']));
        $term = ((array) $parameters['properties'])['term'];
        self::assertIsArray($term);
        self::assertIsString($term['description']);
        self::assertStringContainsString('never a manufacturer, property or category name', $term['description'], 'Namen gehören in die Filter, nicht in den Suchbegriff (Task 3.7).');
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{total: int, facets: list<array{name: string, options: list<array{id: string, name: string, count: int}>}>, price: array{min: float, max: float, currency: string}|null, isEmpty: bool}
     */
    private function facets(array $arguments): array
    {
        $result = $this->tool->execute($arguments, $this->salesChannelContext);
        self::assertInstanceOf(ToolResult::class, $result);
        self::assertNull($result->error, 'Die Facettensuche darf keinen Fehler liefern.');

        /** @var array{total: int, facets: list<array{name: string, options: list<array{id: string, name: string, count: int}>}>, price: array{min: float, max: float, currency: string}|null, isEmpty: bool} $data */
        $data = $result->data;
        self::assertSame($data['total'] === 0, $result->isEmpty);

        return $data;
    }

    /**
     * @param array{facets: list<array{name: string, options: list<array{id: string, name: string, count: int}>}>} $data
     *
     * @return list<array{id: string, name: string, count: int}>
     */
    private function facet(array $data, string $name): array
    {
        foreach ($data['facets'] as $facet) {
            if ($facet['name'] === $name) {
                return $facet['options'];
            }
        }
        self::fail(\sprintf('Facette "%s" fehlt.', $name));
    }

    private function createTool(SalesChannelRepository $repository): GetFacetsTool
    {
        return new GetFacetsTool(
            $repository,
            new ProductSearchCriteriaBuilder($this->connection, $this->termWordsFilter()),
            new FacetLoader($this->repository('product_manufacturer.repository'), $this->repository('property_group_option.repository')),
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

    private function createManufacturersAndProperties(): void
    {
        foreach (['roastery', 'estate', 'roast', 'size', 'internal', 'medium', 'dark', 'g500', 'kg1', 'secret'] as $key) {
            $this->ids[$key] = Uuid::randomHex();
        }
        $context = Context::createDefaultContext();

        $this->repository('product_manufacturer.repository')->create([
            ['id' => $this->ids['roastery'], 'name' => 'AiChat Rösterei'],
            ['id' => $this->ids['estate'], 'name' => 'AiChat Plantage'],
        ], $context);

        $this->repository('property_group.repository')->create([
            $this->group('roast', 'Röstgrad', true, ['medium' => 'Mittel', 'dark' => 'Dunkel']),
            $this->group('size', 'Größe', true, ['g500' => '500 g', 'kg1' => '1 kg']),
            $this->group('internal', 'Intern', false, ['secret' => 'Lager B']),
        ], $context);
    }

    /**
     * @param array<string, string> $options key => name
     *
     * @return array<string, mixed>
     */
    private function group(string $key, string $name, bool $filterable, array $options): array
    {
        $rows = [];
        foreach ($options as $optionKey => $optionName) {
            $rows[] = ['id' => $this->ids[$optionKey], 'name' => $optionName];
        }

        return ['id' => $this->ids[$key], 'name' => $name, 'filterable' => $filterable, 'options' => $rows];
    }

    private function createProducts(): void
    {
        foreach (['coffee1', 'variant1', 'variant2', 'coffee2', 'coffee3', 'hidden', 'tea'] as $key) {
            $this->ids[$key] = Uuid::randomHex();
        }
        $all = ProductVisibilityDefinition::VISIBILITY_ALL;

        // Two variants of one family: inherited manufacturer and properties, own variant options. Written
        // together with the parent like the variant generator does; in 6.6 the VariantListingUpdater sets
        // the variants' displayGroup only when the parent is part of the write.
        $family = $this->product('coffee1', 'AICHAT-F1', 'Kaffee Crema', 25.0, $all, 'roastery', ['medium']);
        $family['children'] = [
            ['id' => $this->ids['variant1'], 'productNumber' => 'AICHAT-F1-1', 'stock' => 10, 'options' => [['id' => $this->ids['g500']]]],
            ['id' => $this->ids['variant2'], 'productNumber' => 'AICHAT-F1-2', 'stock' => 10, 'options' => [['id' => $this->ids['kg1']]]],
        ];

        $this->repository('product.repository')->create([
            $family,
            $this->product('coffee2', 'AICHAT-F2', 'Kaffee Espresso', 45.0, $all, 'roastery', ['dark', 'secret']),
            $this->product('coffee3', 'AICHAT-F3', 'Kaffee Premium', 80.0, $all, 'estate', ['medium']),
            $this->product('hidden', 'AICHAT-F4', 'Kaffee Geheimsorte', 30.0, ProductVisibilityDefinition::VISIBILITY_LINK, 'estate', ['dark']),
            $this->product('tea', 'AICHAT-F5', 'Grüner Tee', 10.0, $all, 'estate', []),
        ], Context::createDefaultContext());
    }

    /**
     * @param list<string> $options
     *
     * @return array<string, mixed>
     */
    private function product(string $key, string $number, string $name, float $gross, int $visibility, string $manufacturer, array $options): array
    {
        return [
            'id' => $this->ids[$key],
            'productNumber' => $number,
            'stock' => 10,
            'active' => true,
            'manufacturerId' => $this->ids[$manufacturer],
            'translations' => [Defaults::LANGUAGE_SYSTEM => ['name' => $name], $this->germanId => ['name' => $name]],
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 2), 'linked' => false]],
            'taxId' => $this->firstId('tax'),
            'visibilities' => [['salesChannelId' => $this->salesChannelId, 'visibility' => $visibility]],
            'properties' => array_map(fn (string $option): array => ['id' => $this->ids[$option]], $options),
        ];
    }

    private function createSalesChannelContext(): SalesChannelContext
    {
        $factory = self::getContainer()->get(SalesChannelContextFactory::class);
        self::assertInstanceOf(AbstractSalesChannelContextFactory::class, $factory);

        return $factory->create(Uuid::randomHex(), $this->salesChannelId);
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $languages = array_values(array_unique([$this->germanId, Defaults::LANGUAGE_SYSTEM]));
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat facets test',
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

    /**
     * @param list<string> $keys
     */
    private function delete(string $repository, array $keys, Context $context): void
    {
        $this->repository($repository)->delete(array_map(fn (string $key): array => ['id' => $this->ids[$key]], $keys), $context);
    }

    private function repository(string $id): EntityRepository
    {
        $repository = self::getContainer()->get($id);
        self::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
