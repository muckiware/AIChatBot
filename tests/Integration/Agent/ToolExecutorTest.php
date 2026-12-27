<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Agent;

use AiChat\Service\Agent\SystemAgentClock;
use AiChat\Service\Agent\ToolCallRecord;
use AiChat\Service\Agent\ToolExecutor;
use AiChat\Service\Tools\GetCategoriesTool;
use AiChat\Service\Tools\ToolInterface;
use AiChat\Service\Tools\ToolResult;
use AiChat\Tests\Integration\Tools\RecordingLogger;
use AiChat\Tests\Unit\Service\Agent\ManualClock;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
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
 * Task 4.3: the tool executor checks the arguments, runs a real tool in the sales channel context,
 * turns every exception into an error result and logs name, duration and hits, never arguments.
 */
#[CoversClass(ToolExecutor::class)]
#[CoversClass(SystemAgentClock::class)]
#[CoversClass(ToolCallRecord::class)]
final class ToolExecutorTest extends TestCase
{
    use KernelTestBehaviour;

    private const SECRET_TERM = 'Executor Grills';

    private Connection $connection;

    private string $rootCategoryId;

    private string $salesChannelId;

    private SalesChannelContext $salesChannelContext;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;

        $this->rootCategoryId = $this->createCategories();
        $this->salesChannelId = $this->createSalesChannel();
        $this->salesChannelContext = $this->createSalesChannelContext();
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        $context = Context::createDefaultContext();
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], $context);
        $this->repository('category.repository')->delete([['id' => $this->rootCategoryId]], $context);
    }

    public function testGueltigeArgumenteLiefernDatenDesWerkzeugs(): void
    {
        $tool = $this->categoriesTool($this->repository('category.repository'));

        $result = $this->executor()->execute($tool, ['term' => self::SECRET_TERM]);

        self::assertNull($result->error);
        self::assertFalse($result->isEmpty);
        self::assertSame(1, $result->data['total'] ?? null, 'Die Kategorie des Sales Channels wird gefunden.');
        self::assertCount(1, $this->logger->records, 'Ein Log-Eintrag je Ausführung.');
        $context = $this->logger->records[0]['context'];
        self::assertSame('get_categories', $context['tool'] ?? null, 'Das Log nennt das Werkzeug.');
        self::assertIsInt($context['durationMs'] ?? null, 'Das Log nennt die Dauer.');
        self::assertSame(1, $context['hits'] ?? null, 'Das Log nennt die Treffer.');
        self::assertStringNotContainsString(self::SECRET_TERM, serialize($this->logger->records), 'Keine Argumente im Log.');
    }

    public function testUngueltigeArgumenteSindEinFehlerergebnisOhneRepositoryAufruf(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::never())->method('search');
        $repository->expects(self::never())->method('searchIds');

        $result = $this->executor()->execute($this->categoriesTool($repository), ['term' => 5]);

        self::assertSame('Argument "term" must be of type string.', $result->error);
        self::assertSame([], $result->data);
        self::assertSame('invalid_arguments', $this->logger->records[0]['context']['outcome'] ?? null);
    }

    public function testGeworfeneExceptionWirdZumFehlerergebnisUndLogtNurDieKlasse(): void
    {
        $tool = new class(self::SECRET_TERM) implements ToolInterface {
            public function __construct(private readonly string $secret)
            {
            }

            public function name(): string
            {
                return 'exploding_tool';
            }

            public function description(): string
            {
                return 'Always fails.';
            }

            public function parameters(): array
            {
                return ['type' => 'object', 'properties' => ['term' => ['type' => 'string']], 'required' => ['term']];
            }

            public function execute(array $arguments, SalesChannelContext $context): ToolResult
            {
                throw new \LogicException('Kaputt bei ' . $this->secret);
            }
        };

        $result = $this->executor()->execute($tool, ['term' => self::SECRET_TERM]);

        self::assertSame(ToolExecutor::FAILED_MESSAGE, $result->error);
        self::assertSame([], $result->data);
        $log = serialize($this->logger->records);
        self::assertStringNotContainsString(self::SECRET_TERM, $log, 'Weder Argumente noch die Meldung der Exception im Log.');
        self::assertSame(\LogicException::class, $this->logger->records[0]['context']['exception'] ?? null, 'Ins Log kommt die Exception-Klasse.');
        self::assertSame('exploding_tool', $this->logger->records[0]['context']['tool'] ?? null);
    }

    public function testFehlerergebnisDesWerkzeugsWirdDurchgereicht(): void
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('search')->willThrowException(new \RuntimeException('SQL ' . self::SECRET_TERM));

        $result = (new ToolExecutor($this->salesChannelContext, $this->logger))->execute($this->categoriesTool($repository), ['term' => self::SECRET_TERM]);

        self::assertSame('Category search failed', $result->error, 'Das Werkzeug fängt eigene Fehler und meldet sie selbst.');
        self::assertSame('error', $this->logger->records[0]['context']['outcome'] ?? null);
        self::assertStringNotContainsString(self::SECRET_TERM, serialize($this->logger->records));
    }

    public function testJederAufrufWirdMitNameArgumentenTrefferzahlDauerUndStatusAufgezeichnet(): void
    {
        $recorder = new RecordingToolCallRecorder();
        $clock = new ManualClock(100.0);
        $executor = new ToolExecutor($this->salesChannelContext, $this->logger, $clock, $recorder);
        $tool = $this->categoriesTool($this->repository('category.repository'));

        $executor->execute($tool, ['term' => self::SECRET_TERM]);
        $executor->execute($tool, ['term' => 'Gibt es nicht ' . Uuid::randomHex()]);
        $executor->execute($tool, ['term' => 5]);

        self::assertSame([
            ['get_categories', ['term' => self::SECRET_TERM], 1, 0, 'ok'],
            ['get_categories', ['term' => $recorder->records[1]->arguments['term'] ?? null], 0, 0, 'empty'],
            ['get_categories', ['term' => 5], null, 0, 'invalid'],
        ], array_map(static fn (ToolCallRecord $record): array => [
            $record->tool, $record->arguments, $record->resultCount, $record->durationMs, $record->status,
        ], $recorder->records), 'Je Aufruf ein Eintrag; ungültige Argumente ohne Trefferzahl.');
    }

    public function testExceptionWirdAlsStatusExceptionAufgezeichnet(): void
    {
        $recorder = new RecordingToolCallRecorder();
        $repository = $this->createStub(EntityRepository::class);
        $tool = new class implements ToolInterface {
            public function name(): string
            {
                return 'exploding_tool';
            }

            public function description(): string
            {
                return 'Always fails.';
            }

            public function parameters(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $arguments, SalesChannelContext $context): ToolResult
            {
                throw new \LogicException('Kaputt');
            }
        };

        (new ToolExecutor($this->salesChannelContext, $this->logger, new SystemAgentClock(), $recorder))->execute($tool, []);
        (new ToolExecutor($this->salesChannelContext, $this->logger, new SystemAgentClock(), $recorder))->execute($this->failingCategoriesTool($repository), ['term' => 'x']);

        self::assertSame(['exception', 'error'], array_map(static fn (ToolCallRecord $record): string => $record->status, $recorder->records));
        self::assertSame([null, null], array_map(static fn (ToolCallRecord $record): ?int => $record->resultCount, $recorder->records), 'Fehler haben keine Trefferzahl.');
    }

    private function failingCategoriesTool(EntityRepository&\PHPUnit\Framework\MockObject\Stub $repository): GetCategoriesTool
    {
        $repository->method('search')->willThrowException(new \RuntimeException('SQL'));

        return $this->categoriesTool($repository);
    }

    private function executor(): ToolExecutor
    {
        return new ToolExecutor($this->salesChannelContext, $this->logger, new SystemAgentClock());
    }

    private function categoriesTool(EntityRepository $repository): GetCategoriesTool
    {
        $systemConfig = self::getContainer()->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $systemConfig);

        return new GetCategoriesTool($repository, $systemConfig, new NullLogger());
    }

    private function createCategories(): string
    {
        $rootId = Uuid::randomHex();
        $this->repository('category.repository')->create([[
            'id' => $rootId,
            'name' => 'AiChat Executor Root',
            'active' => true,
            'visible' => true,
            'children' => [['id' => Uuid::randomHex(), 'name' => 'AiChat ' . self::SECRET_TERM, 'active' => true, 'visible' => true]],
        ]], Context::createDefaultContext());

        return $rootId;
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat executor test',
            'active' => true,
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'currencyId' => Defaults::CURRENCY,
            'paymentMethodId' => $this->firstId('payment_method'),
            'shippingMethodId' => $this->firstId('shipping_method'),
            'countryId' => $this->firstId('country'),
            'customerGroupId' => $this->firstId('customer_group'),
            'navigationCategoryId' => $this->rootCategoryId,
            'languages' => [['id' => Defaults::LANGUAGE_SYSTEM]],
            'currencies' => [['id' => Defaults::CURRENCY]],
        ]], Context::createDefaultContext());

        return $id;
    }

    private function createSalesChannelContext(): SalesChannelContext
    {
        $factory = self::getContainer()->get(SalesChannelContextFactory::class);
        self::assertInstanceOf(AbstractSalesChannelContextFactory::class, $factory);

        return $factory->create(Uuid::randomHex(), $this->salesChannelId);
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
