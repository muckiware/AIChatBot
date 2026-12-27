<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\ScheduledTask;

use AiChat\Message\IndexPageMessage;
use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\ScheduledTask\IndexRefreshTask;
use AiChat\ScheduledTask\IndexRefreshTaskHandler;
use AiChat\Service\Embedding\EmbeddingException;
use AiChat\Service\Index\Chunker;
use AiChat\Service\Index\DocumentIngestor;
use AiChat\Service\Index\DocumentWriter;
use AiChat\Service\Index\MarkdownTextExtractor;
use AiChat\Service\Retrieval\MySqlVectorStore;
use AiChat\Service\Settings\EmbeddingConfigProvider;
use AiChat\Tests\Integration\Index\FakeEmbeddingClient;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Registry\TaskRegistry;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Task 2.7: the daily refresh marks documents of another embedding model as stale,
 * queues stale and failed documents once per page, removes orphans and logs the run.
 */
#[CoversClass(IndexRefreshTask::class)]
#[CoversClass(IndexRefreshTaskHandler::class)]
final class IndexRefreshTaskHandlerTest extends TestCase
{
    use KernelTestBehaviour;

    private const TABLES = [
        'ai_chat_document',
        'ai_chat_chunk',
        'ai_chat_document_file',
        'ai_chat_session',
        'ai_chat_message',
        'ai_chat_tool_call',
        'ai_chat_index_run',
        'ai_chat_rate_limit',
    ];

    private const MODEL = 'test-embedding-model';

    private Connection $connection;

    private SystemConfigService $systemConfig;

    private FakeMessageBus $bus;

    private FakeEmbeddingClient $embeddingClient;

    private IndexRefreshTaskHandler $handler;

    private string $salesChannelId;

    /** @var list<string> */
    private array $pageIds = [];

    protected function setUp(): void
    {
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $systemConfig = $container->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $systemConfig);
        $this->systemConfig = $systemConfig;

        $this->dropTables();
        (new Migration1767225600AiChatTables())->update($this->connection);
        $this->salesChannelId = $this->createSalesChannel();

        $this->bus = new FakeMessageBus();
        $this->embeddingClient = new FakeEmbeddingClient();
        $configProvider = new EmbeddingConfigProvider($this->systemConfig);
        $this->handler = new IndexRefreshTaskHandler(
            $this->repository('scheduled_task.repository'),
            new NullLogger(),
            $this->repository('sales_channel.repository'),
            $this->repository('cms_page.repository'),
            $configProvider,
            $this->connection,
            $this->bus,
            new DocumentIngestor(
                new MarkdownTextExtractor(),
                new Chunker(),
                $this->embeddingClient,
                $configProvider,
                new DocumentWriter($this->connection, new MySqlVectorStore($this->connection)),
                $this->connection,
                sys_get_temp_dir(),
            ),
        );
    }

    protected function tearDown(): void
    {
        foreach (['llmBaseUrl', 'embeddingModel'] as $field) {
            $this->systemConfig->set('AiChatPlugin.config.' . $field, null, $this->salesChannelId);
        }
        $context = Context::createDefaultContext();
        if ($this->pageIds !== []) {
            $this->repository('cms_page.repository')->delete(
                array_map(static fn (string $id): array => ['id' => $id], $this->pageIds),
                $context
            );
        }
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], $context);
        $this->dropTables();
    }

    public function testTaskIstMitNameUndTaeglichemIntervallRegistriert(): void
    {
        self::assertSame('aichat.index.refresh', IndexRefreshTask::getTaskName());
        self::assertSame(86400, IndexRefreshTask::getDefaultInterval(), 'Der Task läuft täglich.');

        $registry = self::getContainer()->get(TaskRegistry::class);
        self::assertInstanceOf(TaskRegistry::class, $registry);
        $registry->registerTasks();

        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM scheduled_task WHERE name = ?',
            [IndexRefreshTask::getTaskName()]
        ), 'Der Task muss in scheduled_task eingetragen sein.');
        self::assertInstanceOf(
            IndexRefreshTaskHandler::class,
            self::getContainer()->get(IndexRefreshTaskHandler::class),
            'Der Handler muss im Container registriert sein.'
        );
    }

    public function testStaleUndFailedWerdenJeSeiteGenauEinmalEingeplant(): void
    {
        $this->configureEndpoint();
        $stalePage = $this->createPage();
        $failedPage = $this->createPage();
        $this->insertDocument($stalePage, 'stale', self::MODEL, Defaults::LANGUAGE_SYSTEM);
        $this->insertDocument($stalePage, 'stale', self::MODEL, Uuid::randomHex());
        $this->insertDocument($failedPage, 'failed', null);
        $this->insertDocument($this->createPage(), 'indexed', self::MODEL);

        $this->handler->run();

        self::assertEqualsCanonicalizing(
            [$stalePage, $failedPage],
            $this->queuedPageIds(),
            'Je Seite mit stale/failed wird genau eine Nachricht versendet, aktuelle Seiten nicht.'
        );
    }

    public function testAnderesEmbeddingModellWirdStaleUndEingeplant(): void
    {
        $this->configureEndpoint();
        $pageId = $this->createPage();
        $documentId = $this->insertDocument($pageId, 'indexed', 'old-model');

        $this->handler->run();

        self::assertSame('stale', $this->documentStatus($documentId), 'Ein Dokument mit anderem Modell wird stale.');
        self::assertSame([$pageId], $this->queuedPageIds(), 'Das veraltete Dokument wird neu eingeplant.');
    }

    public function testOhneEndpointWirdDerSalesChannelUebersprungen(): void
    {
        $pageId = $this->createPage();
        $documentId = $this->insertDocument($pageId, 'indexed', 'old-model');

        $this->handler->run();

        self::assertSame('indexed', $this->documentStatus($documentId), 'Ohne Endpoint bleibt der Status unverändert.');
        self::assertSame([], $this->queuedPageIds(), 'Ohne Endpoint wird nichts eingeplant.');
    }

    public function testDokumentOhneExistierendeSeiteWirdMitChunksEntfernt(): void
    {
        $this->configureEndpoint();
        $orphanId = $this->insertDocument(Uuid::randomHex(), 'failed', null);
        $this->insertChunk($orphanId);
        $keptId = $this->insertDocument($this->createPage(), 'indexed', self::MODEL);
        $this->insertChunk($keptId);

        $this->handler->run();

        self::assertNull($this->documentStatus($orphanId), 'Das Dokument ohne Seite muss gelöscht sein.');
        self::assertSame(0, $this->chunkCount($orphanId), 'Die Chunks des Orphans müssen gelöscht sein.');
        self::assertSame('indexed', $this->documentStatus($keptId), 'Dokumente existierender Seiten bleiben.');
        self::assertSame(1, $this->chunkCount($keptId));
        self::assertSame([], $this->queuedPageIds(), 'Ein Orphan wird nicht neu eingeplant.');
    }

    public function testDokumenteEinesGeloeschtenSalesChannelsWerdenMitChunksEntfernt(): void
    {
        $deletedChannel = hex2bin(Uuid::randomHex());
        $pageDocumentId = $this->insertDocumentRow([
            'sales_channel_id' => $deletedChannel,
            'source_key' => $this->createPage(),
        ]);
        $this->insertChunk($pageDocumentId);
        $otherTypeId = $this->insertDocumentRow([
            'sales_channel_id' => $deletedChannel,
            'source_type' => 'document_file',
            'source_key' => 'versand.pdf',
        ]);
        $this->insertChunk($otherTypeId);
        $keptId = $this->insertDocument($this->createPage(), 'indexed', self::MODEL);

        $this->handler->run();

        foreach ([$pageDocumentId, $otherTypeId] as $documentId) {
            self::assertNull($this->documentStatus($documentId), 'Dokumente gelöschter Sales Channels werden entfernt, unabhängig vom source_type.');
            self::assertSame(0, $this->chunkCount($documentId), 'Auch ihre Chunks werden entfernt.');
        }
        self::assertSame('indexed', $this->documentStatus($keptId), 'Dokumente existierender Sales Channels bleiben.');
    }

    public function testInaktiverSalesChannelBehaeltDokumenteOhneNeuIndexierung(): void
    {
        $this->configureEndpoint();
        $this->repository('sales_channel.repository')->update(
            [['id' => $this->salesChannelId, 'active' => false]],
            Context::createDefaultContext()
        );
        $documentId = $this->insertDocument($this->createPage(), 'failed', 'old-model');
        $this->insertChunk($documentId);

        $this->handler->run();

        self::assertSame('failed', $this->documentStatus($documentId), 'Dokumente inaktiver Sales Channels bleiben unverändert.');
        self::assertSame(1, $this->chunkCount($documentId));
        self::assertSame([], $this->queuedPageIds(), 'Für inaktive Sales Channels wird nichts eingeplant.');
    }

    public function testUploadMitAnderemModellWirdAusVorhandenenChunksNeuEingebettet(): void
    {
        $this->configureEndpoint();
        $documentId = $this->insertDocumentRow([
            'source_type' => 'upload',
            'source_key' => hash('sha256', 'versand.md'),
            'embedding_model' => 'old-model',
        ]);
        $this->insertUploadChunk($documentId, 0, 'Versand', 'Wir liefern in zwei Tagen.');
        $this->insertUploadChunk($documentId, 1, null, 'Rückgabe 30 Tage.');
        $oldChunkIds = $this->connection->fetchFirstColumn('SELECT id FROM ai_chat_chunk');
        $current = $this->insertDocumentRow(['source_type' => 'upload', 'source_key' => hash('sha256', 'aktuell.md')]);

        $this->handler->run();

        $document = $this->connection->fetchAssociative(
            'SELECT status, embedding_model, embedding_dims, indexed_at FROM ai_chat_document WHERE id = ?',
            [hex2bin($documentId)]
        );
        self::assertIsArray($document);
        self::assertSame('indexed', $document['status'], 'Nach dem Neueinbetten ist das Dokument wieder indexed.');
        self::assertSame(self::MODEL, $document['embedding_model'], 'Das konfigurierte Modell wird übernommen.');
        self::assertSame(1024, (int) $document['embedding_dims']);
        self::assertNotNull($document['indexed_at']);
        self::assertSame(1, $this->embeddingClient->calls, 'Nur das Dokument mit anderem Modell wird eingebettet.');

        $chunks = $this->connection->fetchAllAssociative(
            'SELECT id, position, heading, content, vector IS NOT NULL AS has_vector FROM ai_chat_chunk WHERE document_id = ? ORDER BY position',
            [hex2bin($documentId)]
        );
        self::assertSame(
            [[0, 'Versand', 'Wir liefern in zwei Tagen.', 1], [1, null, 'Rückgabe 30 Tage.', 1]],
            array_map(static fn (array $c): array => [(int) $c['position'], $c['heading'] === '' ? null : $c['heading'], $c['content'], (int) $c['has_vector']], $chunks),
            'Text, Überschrift und Reihenfolge der Chunks bleiben, jeder Chunk hat einen Vektor.'
        );
        self::assertSame([], array_intersect($oldChunkIds, array_column($chunks, 'id')), 'Die Chunks wurden über replaceDocument ersetzt.');
        self::assertSame('indexed', $this->documentStatus($current), 'Aktuelle Uploads bleiben unverändert.');
        self::assertSame([], $this->bus->messages, 'Für Uploads wird keine IndexPageMessage versendet.');

        $run = $this->connection->fetchAssociative('SELECT processed, failed FROM ai_chat_index_run');
        self::assertSame(['processed' => 1, 'failed' => 0], array_map('intval', (array) $run), 'Neu eingebettete Uploads zählen als processed.');
    }

    public function testFehlgeschlagenesNeueinbettenLaesstUploadStaleUndZaehltAlsFailed(): void
    {
        $this->configureEndpoint();
        $this->embeddingClient->failWith = EmbeddingException::connectionFailed('Connection refused');
        $documentId = $this->insertDocumentRow(['source_type' => 'upload', 'embedding_model' => 'old-model']);
        $this->insertUploadChunk($documentId, 0, 'Versand', 'Text');

        $this->handler->run();

        self::assertSame('stale', $this->documentStatus($documentId), 'Das Dokument bleibt stale und wird beim nächsten Lauf wiederholt.');
        self::assertSame(1, $this->chunkCount($documentId), 'Die alten Chunks bleiben erhalten.');
        $run = $this->connection->fetchAssociative('SELECT processed, failed FROM ai_chat_index_run');
        self::assertSame(['processed' => 0, 'failed' => 1], array_map('intval', (array) $run));
    }

    public function testLaufWirdMitAnzahlEingeplanterDokumenteProtokolliert(): void
    {
        $this->configureEndpoint();
        $this->insertDocument($this->createPage(), 'stale', self::MODEL);
        $this->insertDocument($this->createPage(), 'failed', null);

        $this->handler->run();

        $runs = $this->connection->fetchAllAssociative(
            'SELECT trigger_type, processed, failed, started_at, finished_at FROM ai_chat_index_run'
        );
        self::assertCount(1, $runs, 'Je Lauf entsteht genau eine Zeile.');
        self::assertSame('scheduled', $runs[0]['trigger_type']);
        self::assertSame(2, (int) $runs[0]['processed'], 'processed zählt die eingeplanten Seiten.');
        self::assertSame(0, (int) $runs[0]['failed']);
        self::assertNotNull($runs[0]['started_at']);
        self::assertNotNull($runs[0]['finished_at']);
        self::assertGreaterThanOrEqual($runs[0]['started_at'], $runs[0]['finished_at']);
    }

    private function configureEndpoint(): void
    {
        $this->systemConfig->set('AiChatPlugin.config.llmBaseUrl', 'https://embedding.invalid/v1', $this->salesChannelId);
        $this->systemConfig->set('AiChatPlugin.config.embeddingModel', self::MODEL, $this->salesChannelId);
    }

    /** @return list<string> page ids of the IndexPageMessages for the test sales channel */
    private function queuedPageIds(): array
    {
        $pageIds = [];
        foreach ($this->bus->messages as $message) {
            self::assertInstanceOf(IndexPageMessage::class, $message);
            if ($message->salesChannelId === $this->salesChannelId) {
                $pageIds[] = $message->pageId;
            }
        }

        return $pageIds;
    }

    private function insertDocument(string $pageId, string $status, ?string $model, string $languageId = Defaults::LANGUAGE_SYSTEM): string
    {
        return $this->insertDocumentRow([
            'source_key' => $pageId,
            'status' => $status,
            'embedding_model' => $model,
            'language_id' => hex2bin($languageId),
        ]);
    }

    /** @param array<string, mixed> $overrides column => value (ids as bytes) */
    private function insertDocumentRow(array $overrides): string
    {
        $id = Uuid::randomHex();
        $this->connection->insert('ai_chat_document', array_merge([
            'id' => hex2bin($id),
            'sales_channel_id' => hex2bin($this->salesChannelId),
            'language_id' => hex2bin(Defaults::LANGUAGE_SYSTEM),
            'source_type' => 'cms_page',
            'source_key' => Uuid::randomHex(),
            'title' => 'Testseite',
            'content_hash' => hash('sha256', $id),
            'embedding_model' => self::MODEL,
            'status' => 'indexed',
            'created_at' => '2026-01-01 00:00:00.000',
            'updated_at' => '2026-01-01 00:00:00.000',
        ], $overrides));

        return $id;
    }

    private function insertChunk(string $documentId): void
    {
        $this->connection->executeStatement(
            'INSERT INTO ai_chat_chunk (id, document_id, position, heading, content, token_estimate, vector, created_at)
             VALUES (?, ?, 0, NULL, \'Text\', 1, NULL, NOW(3))',
            [Uuid::randomBytes(), hex2bin($documentId)]
        );
    }

    private function insertUploadChunk(string $documentId, int $position, ?string $heading, string $content): void
    {
        $this->connection->executeStatement(
            'INSERT INTO ai_chat_chunk (id, document_id, position, heading, content, token_estimate, vector, created_at)
             VALUES (?, ?, ?, ?, ?, 1, NULL, NOW(3))',
            [Uuid::randomBytes(), hex2bin($documentId), $position, $heading, $content]
        );
    }

    private function documentStatus(string $documentId): ?string
    {
        $status = $this->connection->fetchOne('SELECT status FROM ai_chat_document WHERE id = ?', [hex2bin($documentId)]);

        return \is_string($status) ? $status : null;
    }

    private function chunkCount(string $documentId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ai_chat_chunk WHERE document_id = ?',
            [hex2bin($documentId)]
        );
    }

    private function createPage(): string
    {
        $id = Uuid::randomHex();
        $this->repository('cms_page.repository')->create(
            [['id' => $id, 'type' => 'landingpage', 'name' => 'Refresh test page']],
            Context::createDefaultContext()
        );
        $this->pageIds[] = $id;

        return $id;
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat refresh test',
            'active' => true,
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'currencyId' => Defaults::CURRENCY,
            'paymentMethodId' => $this->firstId('payment_method'),
            'shippingMethodId' => $this->firstId('shipping_method'),
            'countryId' => $this->firstId('country'),
            'customerGroupId' => $this->firstId('customer_group'),
            'navigationCategoryId' => (string) $this->connection->fetchOne(
                'SELECT LOWER(HEX(id)) FROM category WHERE parent_id IS NULL LIMIT 1'
            ),
            'languages' => [['id' => Defaults::LANGUAGE_SYSTEM]],
            'currencies' => [['id' => Defaults::CURRENCY]],
        ]], Context::createDefaultContext());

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

    private function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
}
