<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Tools;

use AiChat\Service\Tools\CategoryCriteriaBuilder;
use AiChat\Service\Tools\CategoryMapping;
use AiChat\Service\Tools\CategoryNavigationFilter;
use AiChat\Service\Tools\GetCategoriesTool;
use AiChat\Service\Tools\ToolResult;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Task 3.4: get_categories finds reachable categories of the sales channel by term; categories of the
 * configured mapping come first.
 */
#[CoversClass(GetCategoriesTool::class)]
#[CoversClass(CategoryCriteriaBuilder::class)]
#[CoversClass(CategoryMapping::class)]
#[CoversClass(CategoryNavigationFilter::class)]
final class GetCategoriesToolTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    private string $germanId;

    private string $salesChannelId;

    /** @var array<string, string> category key => id */
    private array $categories = [];

    private SalesChannelContext $salesChannelContext;

    private SystemConfigService $systemConfig;

    private GetCategoriesTool $tool;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $systemConfig = self::getContainer()->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $systemConfig);
        $this->systemConfig = $systemConfig;

        $this->germanId = $this->germanLanguageId();
        $this->createCategories();
        $this->salesChannelId = $this->createSalesChannel();
        $this->salesChannelContext = $this->createSalesChannelContext();
        $this->tool = $this->createTool($this->repository('category.repository'));
    }

    protected function tearDown(): void
    {
        $context = Context::createDefaultContext();
        $this->systemConfig->set(GetCategoriesTool::MAPPING_CONFIG_KEY, null, $this->salesChannelId);
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], $context);
        $this->repository('category.repository')->delete([['id' => $this->categories['root']], ['id' => $this->categories['foreignRoot']]], $context);
    }

    public function testBegriffLiefertKategorieUndUnterkategorieMitEltern(): void
    {
        $data = $this->categories(['term' => 'grill']);

        self::assertSame(2, $data['total']);
        self::assertFalse($data['isEmpty']);
        self::assertSame([
            ['categoryId' => $this->categories['grills'], 'name' => 'Grills', 'parentId' => $this->categories['root'], 'parentName' => 'AiChat Wurzel', 'mapped' => false],
            ['categoryId' => $this->categories['charcoal'], 'name' => 'Holzkohle Grills', 'parentId' => $this->categories['grills'], 'parentName' => 'Grills', 'mapped' => false],
        ], $data['items'], 'Nach Name sortiert, mit übersetztem Namen und Elternteil.');
    }

    public function testInaktiveUnsichtbareUndFremdeKategorienFehlen(): void
    {
        $names = array_column($this->categories(['term' => 'grill'])['items'], 'name');

        self::assertNotContains('Grillzubehör', $names, 'Inaktive Kategorie fehlt.');
        self::assertNotContains('Grillkurse', $names, 'Unsichtbare Kategorie fehlt.');
        self::assertNotContains('Fremdgrill', $names, 'Kategorie eines anderen Sales Channels fehlt.');
    }

    public function testSichtbareKategorieUnterUnsichtbarerUeberkategorieFehlt(): void
    {
        $names = array_column($this->categories(['term' => 'grill'])['items'], 'name');

        self::assertNotContains('Gasgrills', $names, 'Kategorie unter einer unsichtbaren Überkategorie (zwei Ebenen höher) fehlt wie in der Navigation.');
    }

    public function testNachDemFilternVerdeckterZweigeWirdDieListeAufZehnAufgefuellt(): void
    {
        $hiddenParentId = Uuid::randomHex();
        $children = [];
        foreach (['01', '02'] as $number) {
            $children[] = ['id' => Uuid::randomHex(), 'name' => 'Füllkategorie ' . $number];
        }
        $visible = [];
        for ($i = 3; $i <= 12; ++$i) {
            $id = Uuid::randomHex();
            $visible[] = $id;
            $children[] = ['id' => $id, 'name' => \sprintf('Füllkategorie %02d', $i)];
        }
        $this->repository('category.repository')->create([
            ['id' => $hiddenParentId, 'parentId' => $this->categories['root'], 'name' => 'Verborgen', 'visible' => false, 'children' => \array_slice($children, 0, 2)],
            ...array_map(fn (array $child): array => $child + ['parentId' => $this->categories['root']], \array_slice($children, 2)),
        ], Context::createDefaultContext());

        $data = $this->categories(['term' => 'Füllkategorie']);

        self::assertSame(10, $data['total'], 'Zwei verdeckte Treffer entfallen, die übrigen zehn erreichbaren werden nachgeladen.');
        self::assertSame($visible, array_column($data['items'], 'categoryId'), 'Nur erreichbare Kategorien, nach Name sortiert.');
    }

    public function testKategorieVomTypLinkFehlt(): void
    {
        $names = array_column($this->categories(['term' => 'grill'])['items'], 'name');

        self::assertNotContains('Grill-Angebote', $names, 'Eine Weiterleitung (Typ link) ist keine erreichbare Produktkategorie.');
    }

    public function testOrdnerKategorieBleibt(): void
    {
        $names = array_column($this->categories(['term' => 'Themenwelt'])['items'], 'name');

        self::assertSame(['Themenwelt'], $names, 'Eine Kategorie vom Typ folder bleibt erhalten.');
    }

    public function testZugeordneteKategorieStehtZuerst(): void
    {
        $this->setMapping(['Holzkohle Grill' => [$this->categories['charcoal']]]);

        $items = $this->categories(['term' => 'grill'])['items'];

        self::assertSame(
            [[$this->categories['charcoal'], true], [$this->categories['grills'], false]],
            array_map(static fn (array $item): array => [$item['categoryId'], $item['mapped']], $items),
            'Die zugeordnete Kategorie steht zuerst (mapped), danach die Begriffssuche ohne Dublette.'
        );
    }

    public function testUngueltigeTeileDerZuordnungEntfallenOhneFehler(): void
    {
        $this->setMapping([
            'Holzkohle Grill' => [Uuid::randomHex(), 'kein-hex', $this->categories['inactive'], $this->categories['foreign'], strtoupper($this->categories['charcoal'])],
            'Grill' => 'keine Liste',
        ]);

        $items = $this->categories(['term' => 'grill'])['items'];

        self::assertSame(
            [[$this->categories['charcoal'], true], [$this->categories['grills'], false]],
            array_map(static fn (array $item): array => [$item['categoryId'], $item['mapped']], $items),
            'Unbekannte, ungültige und nicht erreichbare IDs sowie die Nicht-Liste entfallen still.'
        );
    }

    public function testKaputteZuordnungLiefertNurDieBegriffssuche(): void
    {
        $this->systemConfig->set(GetCategoriesTool::MAPPING_CONFIG_KEY, '{kein json', $this->salesChannelId);

        self::assertSame(2, $this->categories(['term' => 'grill'])['total']);
    }

    public function testKeinTrefferIstLeer(): void
    {
        $result = $this->tool->execute(['term' => 'Zzz'], $this->salesChannelContext);

        self::assertNull($result->error);
        self::assertTrue($result->isEmpty);
        self::assertSame(['total' => 0, 'items' => [], 'isEmpty' => true], $result->data);
    }

    public function testUngueltigeArgumenteRufenDasRepositoryNichtAuf(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::never())->method('search');

        $result = $this->createTool($repository)->execute(['term' => 5], $this->salesChannelContext);

        self::assertSame('Argument "term" must be of type string.', $result->error);
        self::assertSame([], $result->data);
    }

    public function testRepositoryFehlerWirdZuAllgemeinerMeldung(): void
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('search')->willThrowException(new \RuntimeException('SQL with grill'));

        $result = $this->createTool($repository)->execute(['term' => 'grill'], $this->salesChannelContext);

        self::assertSame('Category search failed', $result->error);
    }

    public function testSchemaUndNameFuerDasModell(): void
    {
        self::assertSame('get_categories', $this->tool->name());
        self::assertNotSame('', $this->tool->description());
        $parameters = $this->tool->parameters();
        self::assertSame(['term'], $parameters['required']);
        self::assertSame(['term'], array_keys((array) $parameters['properties']));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{total: int, items: list<array{categoryId: string, name: string, parentId: string, parentName: string, mapped: bool}>, isEmpty: bool}
     */
    private function categories(array $arguments): array
    {
        $result = $this->tool->execute($arguments, $this->salesChannelContext);
        self::assertInstanceOf(ToolResult::class, $result);
        self::assertNull($result->error, 'Die Kategoriesuche darf keinen Fehler liefern.');

        /** @var array{total: int, items: list<array{categoryId: string, name: string, parentId: string, parentName: string, mapped: bool}>, isEmpty: bool} $data */
        $data = $result->data;
        self::assertSame(\count($data['items']), $data['total']);

        return $data;
    }

    /** @param array<string, mixed> $mapping */
    private function setMapping(array $mapping): void
    {
        $this->systemConfig->set(GetCategoriesTool::MAPPING_CONFIG_KEY, json_encode($mapping, \JSON_THROW_ON_ERROR), $this->salesChannelId);
    }

    private function createTool(EntityRepository $repository): GetCategoriesTool
    {
        return new GetCategoriesTool($repository, $this->systemConfig, new NullLogger());
    }

    /**
     * Own navigation root with reachable, inactive and invisible children, a category two levels below an
     * invisible ancestor, a link and a folder; a second root stands for another sales channel.
     */
    private function createCategories(): void
    {
        foreach (['root', 'grills', 'charcoal', 'inactive', 'hidden', 'archive', 'season', 'gas', 'link', 'folder', 'foreignRoot', 'foreign'] as $key) {
            $this->categories[$key] = Uuid::randomHex();
        }

        $this->repository('category.repository')->create([
            ['id' => $this->categories['root'], 'name' => 'AiChat Wurzel', 'children' => [
                ['id' => $this->categories['grills'], 'name' => 'Grills', 'children' => [
                    ['id' => $this->categories['charcoal'], 'name' => 'Holzkohle Grills'],
                ]],
                ['id' => $this->categories['inactive'], 'name' => 'Grillzubehör', 'active' => false],
                ['id' => $this->categories['hidden'], 'name' => 'Grillkurse', 'visible' => false],
                ['id' => $this->categories['archive'], 'name' => 'Archiv', 'visible' => false, 'children' => [
                    ['id' => $this->categories['season'], 'name' => 'Saison', 'children' => [
                        ['id' => $this->categories['gas'], 'name' => 'Gasgrills'],
                    ]],
                ]],
                ['id' => $this->categories['link'], 'name' => 'Grill-Angebote', 'type' => CategoryDefinition::TYPE_LINK, 'linkType' => CategoryDefinition::LINK_TYPE_EXTERNAL, 'externalLink' => 'https://aichat-link.example'],
                ['id' => $this->categories['folder'], 'name' => 'Themenwelt', 'type' => CategoryDefinition::TYPE_FOLDER],
            ]],
            ['id' => $this->categories['foreignRoot'], 'name' => 'AiChat fremde Wurzel', 'children' => [
                ['id' => $this->categories['foreign'], 'name' => 'Fremdgrill'],
            ]],
        ], Context::createDefaultContext());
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
            'name' => 'AiChat categories test',
            'active' => true,
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'languageId' => $this->germanId,
            'currencyId' => Defaults::CURRENCY,
            'paymentMethodId' => $this->firstId('payment_method'),
            'shippingMethodId' => $this->firstId('shipping_method'),
            'countryId' => $this->firstId('country'),
            'customerGroupId' => $this->firstId('customer_group'),
            'navigationCategoryId' => $this->categories['root'],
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

    private function repository(string $id): EntityRepository
    {
        $repository = self::getContainer()->get($id);
        self::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
