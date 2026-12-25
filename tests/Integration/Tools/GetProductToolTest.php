<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Tools;

use AiChat\Service\Tools\GetProductTool;
use AiChat\Service\Tools\HtmlToPlainText;
use AiChat\Service\Tools\ProductCard;
use AiChat\Service\Tools\ProductDetailLoader;
use AiChat\Service\Tools\ProductLinkBuilder;
use AiChat\Service\Tools\ProductProperty;
use AiChat\Service\Tools\ProductVariant;
use AiChat\Service\Tools\ToolResult;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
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
 * Task 3.5: get_product loads the details of one product (or the parent of a variant) through
 * sales_channel.product.repository with the visibility of search_products.
 */
#[CoversClass(GetProductTool::class)]
#[CoversClass(ProductDetailLoader::class)]
#[CoversClass(ProductCard::class)]
#[CoversClass(ProductProperty::class)]
#[CoversClass(ProductVariant::class)]
#[CoversClass(HtmlToPlainText::class)]
final class GetProductToolTest extends TestCase
{
    use KernelTestBehaviour;

    private const DOMAIN = 'https://aichat-detail.example';

    private const DESCRIPTION = '<p>Kräftiger <strong>Espresso</strong> &amp; feine Crema.</p><p>Röstung:&nbsp;mittel</p>';

    private Connection $connection;

    private string $germanId;

    private string $salesChannelId;

    /** @var array<string, string> product key => id */
    private array $products = [];

    /** @var array<string, string> option key => id */
    private array $options = [];

    /** @var list<string> */
    private array $groupIds = [];

    private SalesChannelContext $salesChannelContext;

    private GetProductTool $tool;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;

        $this->germanId = $this->germanLanguageId();
        $this->salesChannelId = $this->createSalesChannel();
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
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], $context);
    }

    public function testDetailsZumHauptproduktMitAllenFeldern(): void
    {
        $data = $this->details($this->products['espresso']);

        self::assertSame($this->products['espresso'], $data['productId']);
        self::assertSame('AiChat Espresso', $data['name']);
        self::assertSame('AICHAT-P1', $data['productNumber']);
        self::assertStringStartsWith(self::DOMAIN . '/', $data['link'], 'Der Link beginnt mit der Domain des Sales Channels.');
        self::assertEqualsWithDelta(19.99, $data['price'], 0.001, 'Stückpreis brutto wie in search_products.');
        self::assertSame('EUR', $data['currency']);
        self::assertSame('Kräftiger Espresso & feine Crema. Röstung: mittel', $data['description'], 'Reiner Text ohne Tags und Entities.');
        self::assertLessThan(1000, mb_strlen($data['description']));
        self::assertSame(
            [['name' => 'Herkunft', 'value' => 'Brasilien'], ['name' => 'Röstgrad', 'value' => 'Mittel']],
            $data['properties'],
            'Eine Zeile je Eigenschafts-Option, sortiert nach Gruppenname.'
        );
        self::assertTrue($data['available']);
        self::assertFalse($data['isEmpty']);
    }

    public function testVariantenSortiertMitOptionenInGruppenreihenfolgePreisUndOhneInaktive(): void
    {
        $data = $this->details($this->products['espresso']);

        self::assertSame(3, $data['variantCount'], 'Die inaktive Variante zählt nicht.');
        $variants = $data['variants'];
        self::assertSame(
            [$this->products['v1kg'], $this->products['v250'], $this->products['v500']],
            array_column($variants, 'id'),
            'Sortiert nach Name, dann Optionsnamen.'
        );
        self::assertSame([['1 kg', 'Bohne'], ['250 g', 'Bohne'], ['500 g', 'gemahlen']], array_column($variants, 'options'), 'Optionen in der Reihenfolge ihrer Gruppen nach Position (Packungsgröße vor Mahlgrad).');
        self::assertSame(['AiChat Espresso', 'AiChat Espresso', 'AiChat Espresso'], array_column($variants, 'name'), 'Varianten erben den übersetzten Namen.');
        foreach ([34.99, 9.99, 18.99] as $index => $price) {
            self::assertEqualsWithDelta($price, $variants[$index]['price'], 0.001, 'Stückpreis der Variante.');
        }
    }

    public function testLangeBeschreibungWirdAnWortgrenzeGekappt(): void
    {
        $long = '<p>' . str_repeat('Bohne <em>kräftig</em> geröstet. ', 120) . '</p>';
        $this->repository('product.repository')->update([[
            'id' => $this->products['espresso'],
            'translations' => [Defaults::LANGUAGE_SYSTEM => ['description' => $long], $this->germanId => ['description' => $long]],
        ]], Context::createDefaultContext());

        $description = $this->details($this->products['espresso'])['description'];

        self::assertLessThanOrEqual(1000, mb_strlen($description));
        self::assertGreaterThan(950, mb_strlen($description), 'Gekappt wird erst kurz vor 1000 Zeichen.');
        self::assertStringNotContainsString('<', $description, 'Keine Reste eines HTML-Tags.');
        self::assertStringNotContainsString('>', $description, 'Keine Reste eines HTML-Tags.');
        self::assertMatchesRegularExpression('/(Bohne|kräftig|geröstet\.)$/u', $description, 'Endet mit einem ganzen Wort.');
    }

    public function testVarianteLiefertDasHauptprodukt(): void
    {
        $data = $this->details($this->products['v500']);

        self::assertSame($this->products['espresso'], $data['productId'], 'Wie die Produktdetailseite: Hauptprodukt statt Variante.');
        self::assertSame('AICHAT-P1', $data['productNumber']);
        self::assertSame(3, $data['variantCount']);
    }

    public function testVerfuegbarkeitBeiAbverkaufFolgtDemBestand(): void
    {
        $variants = array_column($this->details($this->products['espresso'])['variants'], 'available', 'id');

        self::assertFalse($variants[$this->products['v250']], 'Bestand 0 bei Abverkauf: nicht verfügbar.');
        self::assertTrue($variants[$this->products['v1kg']], 'Mit Bestand verfügbar.');
        self::assertTrue($variants[$this->products['v500']], 'Mit Bestand verfügbar.');
    }

    public function testInDerSucheNichtSichtbaresProduktWirdNichtGefunden(): void
    {
        $result = $this->tool->execute(['id' => $this->products['linkOnly']], $this->salesChannelContext);

        self::assertSame('Product not found', $result->error);
        self::assertSame([], $result->data);
    }

    public function testUnbekannteIdWirdNichtGefunden(): void
    {
        $result = $this->tool->execute(['id' => Uuid::randomHex()], $this->salesChannelContext);

        self::assertSame('Product not found', $result->error);
    }

    public function testUngueltigeIdIstEinFehlerOhneRepositoryAufruf(): void
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::never())->method('search');

        $result = $this->createTool($repository)->execute(['id' => 'geheim-kein-hex'], $this->salesChannelContext);

        self::assertSame('Argument "id" must be a valid id.', $result->error);
        self::assertSame([], $result->data);
    }

    public function testFalscherTypDerIdIstEinFehlerOhneRepositoryAufruf(): void
    {
        $repository = $this->createMock(SalesChannelRepository::class);
        $repository->expects(self::never())->method('search');

        $result = $this->createTool($repository)->execute(['id' => 5], $this->salesChannelContext);

        self::assertSame('Argument "id" must be of type string.', $result->error);
    }

    public function testIdInGrossbuchstabenWirdAkzeptiert(): void
    {
        self::assertSame($this->products['espresso'], $this->details(strtoupper($this->products['espresso']))['productId']);
    }

    public function testRepositoryFehlerWirdZuAllgemeinerMeldung(): void
    {
        $repository = $this->createStub(SalesChannelRepository::class);
        $repository->method('search')->willThrowException(new \RuntimeException('SQL with id'));

        $result = $this->createTool($repository)->execute(['id' => $this->products['espresso']], $this->salesChannelContext);

        self::assertSame('Product detail failed', $result->error);
    }

    public function testSchemaUndNameFuerDasModell(): void
    {
        self::assertSame('get_product', $this->tool->name());
        self::assertNotSame('', $this->tool->description());
        $parameters = $this->tool->parameters();
        self::assertSame(['id'], $parameters['required']);
        self::assertSame(['id'], array_keys((array) $parameters['properties']));
    }

    public function testMehrAlsZwanzigVariantenLiefernZwanzigEintraegeUndDieGesamtzahl(): void
    {
        $this->createProductWithManyVariants(21);

        $data = $this->details($this->products['mill']);

        self::assertCount(20, $data['variants'], 'Höchstens 20 Varianten.');
        self::assertSame(21, $data['variantCount'], 'variantCount zählt alle aktiven Varianten.');
        self::assertSame(
            array_map(static fn (int $n): array => [\sprintf('Stufe %02d', $n)], range(1, 20)),
            array_column($data['variants'], 'options'),
            'Die ersten 20 nach Sortierung.'
        );
    }

    /**
     * @return array{productId: string, name: string, productNumber: string, link: string, price: float, currency: string, description: string, properties: list<array{name: string, value: string}>, variants: list<array{id: string, name: string, options: list<string>, price: float, available: bool}>, variantCount: int, available: bool, isEmpty: bool}
     */
    private function details(string $id): array
    {
        $result = $this->tool->execute(['id' => $id], $this->salesChannelContext);
        self::assertInstanceOf(ToolResult::class, $result);
        self::assertNull($result->error, 'Das Produktdetail darf keinen Fehler liefern.');
        self::assertFalse($result->isEmpty);

        /** @var array{productId: string, name: string, productNumber: string, link: string, price: float, currency: string, description: string, properties: list<array{name: string, value: string}>, variants: list<array{id: string, name: string, options: list<string>, price: float, available: bool}>, variantCount: int, available: bool, isEmpty: bool} $data */
        $data = $result->data;

        return $data;
    }

    private function createTool(SalesChannelRepository $repository): GetProductTool
    {
        $handler = self::getContainer()->get(SeoUrlPlaceholderHandlerInterface::class);
        self::assertInstanceOf(SeoUrlPlaceholderHandlerInterface::class, $handler);

        return new GetProductTool($repository, new ProductLinkBuilder($handler), new NullLogger());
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

    /**
     * Espresso (closeout) with description, two properties and three active variants plus an inactive
     * one (as children, like the variant generator); a product only visible by link.
     */
    private function createProducts(): void
    {
        foreach (['espresso', 'v1kg', 'v250', 'v500', 'inactive', 'linkOnly'] as $key) {
            $this->products[$key] = Uuid::randomHex();
        }

        $espresso = $this->product('espresso', 'AICHAT-P1', 'AiChat Espresso', 19.99, ProductVisibilityDefinition::VISIBILITY_ALL);
        $espresso['isCloseout'] = true;
        $espresso['properties'] = [['id' => $this->options['medium']], ['id' => $this->options['brazil']]];
        $espresso['children'] = [
            $this->variant('v1kg', 'AICHAT-P1-1', 34.99, 5, ['1kg', 'beans']),
            $this->variant('v250', 'AICHAT-P1-2', 9.99, 0, ['250g', 'beans']),
            $this->variant('v500', 'AICHAT-P1-3', 18.99, 3, ['500g', 'ground']),
            $this->variant('inactive', 'AICHAT-P1-4', 29.99, 5, ['1kg', 'ground']) + ['active' => false],
        ];

        $this->repository('product.repository')->create([
            $espresso,
            $this->product('linkOnly', 'AICHAT-P2', 'AiChat Geheimsorte', 30.0, ProductVisibilityDefinition::VISIBILITY_LINK),
        ], Context::createDefaultContext());
    }

    private function createProductWithManyVariants(int $count): void
    {
        $groupId = Uuid::randomHex();
        $this->groupIds[] = $groupId;
        $options = [];
        for ($n = $count; $n >= 1; --$n) {
            $this->options['step' . $n] = Uuid::randomHex();
            $options[] = ['id' => $this->options['step' . $n], 'name' => \sprintf('Stufe %02d', $n)];
        }
        $this->repository('property_group.repository')->create([['id' => $groupId, 'name' => 'Mahlstufe', 'options' => $options]], Context::createDefaultContext());

        $this->products['mill'] = Uuid::randomHex();
        $mill = $this->product('mill', 'AICHAT-P3', 'AiChat Mühle', 99.0, ProductVisibilityDefinition::VISIBILITY_ALL);
        $mill['children'] = [];
        for ($n = $count; $n >= 1; --$n) {
            $this->products['mill' . $n] = Uuid::randomHex();
            $mill['children'][] = $this->variant('mill' . $n, 'AICHAT-P3-' . $n, 99.0, 1, ['step' . $n]);
        }
        $this->repository('product.repository')->create([$mill], Context::createDefaultContext());
    }

    /**
     * @return array<string, mixed>
     */
    private function product(string $key, string $number, string $name, float $gross, int $visibility): array
    {
        $translation = ['name' => $name, 'description' => self::DESCRIPTION];

        return [
            'id' => $this->products[$key],
            'productNumber' => $number,
            'stock' => 10,
            'active' => true,
            'translations' => [Defaults::LANGUAGE_SYSTEM => $translation, $this->germanId => $translation],
            'price' => $this->price($gross),
            'taxId' => $this->firstId('tax'),
            'visibilities' => [['salesChannelId' => $this->salesChannelId, 'visibility' => $visibility]],
        ];
    }

    /**
     * @param list<string> $options option keys
     *
     * @return array<string, mixed>
     */
    private function variant(string $key, string $number, float $gross, int $stock, array $options): array
    {
        return [
            'id' => $this->products[$key],
            'productNumber' => $number,
            'stock' => $stock,
            'price' => $this->price($gross),
            'options' => array_map(fn (string $option): array => ['id' => $this->options[$option]], $options),
        ];
    }

    /**
     * @return list<array{currencyId: string, gross: float, net: float, linked: bool}>
     */
    private function price(float $gross): array
    {
        return [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 2), 'linked' => false]];
    }

    /** Two property groups for properties, two variant groups with positions (package size before grind). */
    private function createProperties(): void
    {
        foreach (['medium', 'dark', 'brazil', '1kg', '250g', '500g', 'beans', 'ground'] as $key) {
            $this->options[$key] = Uuid::randomHex();
        }
        $this->groupIds = [Uuid::randomHex(), Uuid::randomHex(), Uuid::randomHex(), Uuid::randomHex()];

        $this->repository('property_group.repository')->create([
            ['id' => $this->groupIds[0], 'name' => 'Röstgrad', 'options' => [
                ['id' => $this->options['medium'], 'name' => 'Mittel'],
                ['id' => $this->options['dark'], 'name' => 'Dunkel'],
            ]],
            ['id' => $this->groupIds[1], 'name' => 'Herkunft', 'options' => [
                ['id' => $this->options['brazil'], 'name' => 'Brasilien'],
            ]],
            // By name "Mahlgrad" would come before "Packungsgröße"; the positions say otherwise, so the
            // expected option order proves that the group position decides (like ProductVariationBuilder).
            // "position" is translated and the builder reads it in the context language only: both languages.
            ['id' => $this->groupIds[2], 'translations' => $this->groupTranslations('Mahlgrad', 2), 'options' => [
                ['id' => $this->options['beans'], 'name' => 'Bohne'],
                ['id' => $this->options['ground'], 'name' => 'gemahlen'],
            ]],
            ['id' => $this->groupIds[3], 'translations' => $this->groupTranslations('Packungsgröße', 1), 'options' => [
                ['id' => $this->options['1kg'], 'name' => '1 kg'],
                ['id' => $this->options['250g'], 'name' => '250 g'],
                ['id' => $this->options['500g'], 'name' => '500 g'],
            ]],
        ], Context::createDefaultContext());
    }

    /**
     * @return array<string, array{name: string, position: int}>
     */
    private function groupTranslations(string $name, int $position): array
    {
        $translation = ['name' => $name, 'position' => $position];

        return [Defaults::LANGUAGE_SYSTEM => $translation, $this->germanId => $translation];
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $languages = array_values(array_unique([$this->germanId, Defaults::LANGUAGE_SYSTEM]));
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat detail test',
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
