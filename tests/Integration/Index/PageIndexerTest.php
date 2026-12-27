<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Index;

use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Embedding\EmbeddingException;
use AiChat\Service\Index\Chunker;
use AiChat\Service\Index\CmsTextExtractor;
use AiChat\Service\Index\DocumentWriter;
use AiChat\Service\Index\PageIndexer;
use AiChat\Service\Retrieval\MySqlVectorStore;
use AiChat\Service\Settings\EmbeddingConfigProvider;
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
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Task 2.6: a CMS page is indexed per language of the sales channel; unchanged
 * content is skipped, failures are recorded on the document without retrying.
 */
#[CoversClass(PageIndexer::class)]
#[CoversClass(DocumentWriter::class)]
#[CoversClass(EmbeddingConfigProvider::class)]
final class PageIndexerTest extends TestCase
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

    private const TEXT_SYSTEM = 'Wir liefern innerhalb von zwei Werktagen.';

    private const TEXT_OTHER = 'We deliver within two working days.';

    private Connection $connection;

    private SystemConfigService $systemConfig;

    private FakeEmbeddingClient $embeddingClient;

    private PageIndexer $indexer;

    private string $otherLanguageId;

    private string $salesChannelId;

    private string $pageId;

    private string $textSlotId;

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

        $this->otherLanguageId = $this->findOtherLanguageId();
        $this->salesChannelId = $this->createSalesChannel();
        $this->pageId = Uuid::randomHex();
        $this->textSlotId = Uuid::randomHex();
        $this->createCmsPage();

        $this->embeddingClient = new FakeEmbeddingClient();
        $this->indexer = new PageIndexer(
            $this->repository('sales_channel.repository'),
            $this->repository('cms_page.repository'),
            new CmsTextExtractor(),
            new Chunker(),
            $this->embeddingClient,
            new EmbeddingConfigProvider($this->systemConfig),
            new DocumentWriter($this->connection, new MySqlVectorStore($this->connection)),
            new NullLogger(),
        );
    }

    protected function tearDown(): void
    {
        foreach (['llmBaseUrl', 'embeddingModel'] as $field) {
            $this->systemConfig->set('AiChatPlugin.config.' . $field, null, $this->salesChannelId);
        }
        $context = Context::createDefaultContext();
        $this->repository('cms_page.repository')->delete([['id' => $this->pageId]], $context);
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], $context);
        $this->dropTables();
    }

    public function testIndexiertDieSeiteJeSpracheDesSalesChannels(): void
    {
        $this->configureEndpoint();

        $this->indexer->index($this->pageId, $this->salesChannelId);

        $documents = $this->documents();
        self::assertCount(2, $documents, 'Je Sprache des Sales Channels muss ein Dokument entstehen.');
        $expected = [
            Defaults::LANGUAGE_SYSTEM => ['Versandseite', 'Versand', self::TEXT_SYSTEM],
            $this->otherLanguageId => ['Shipping page', 'Shipping', self::TEXT_OTHER],
        ];
        foreach ($expected as $languageId => [$title, $heading, $text]) {
            $document = $documents[$languageId] ?? null;
            self::assertNotNull($document, 'Für jede Sprache muss ein Dokument existieren.');
            self::assertSame('indexed', $document['status']);
            self::assertSame($title, $document['title'], 'Der Titel ist der übersetzte Seitenname.');
            self::assertSame(self::MODEL, $document['embedding_model'], 'Das Modell stammt aus der Konfiguration.');
            self::assertSame(1024, (int) $document['embedding_dims']);
            self::assertSame('cms_page', $document['source_type']);
            self::assertSame($this->pageId, $document['source_key']);
            self::assertNull($document['error']);
            self::assertNotNull($document['indexed_at']);

            $chunks = $this->chunks($document['id']);
            self::assertCount(1, $chunks, 'Nur der Text-Slot liefert Chunks, das Listing nicht.');
            self::assertSame($heading, $chunks[0]['heading'], 'Die Überschrift steht im heading des Chunks.');
            self::assertSame($text, $chunks[0]['content']);
            self::assertNotNull($chunks[0]['vector'], 'Der Vektor muss gespeichert sein.');
        }
        self::assertSame(2, $this->embeddingClient->calls, 'Für zwei Sprachen werden zwei Embedding-Anfragen gestellt.');
    }

    public function testZweiterLaufOhneAenderungRuftDenEndpointNichtErneutAuf(): void
    {
        $this->configureEndpoint();
        $this->indexer->index($this->pageId, $this->salesChannelId);
        $callsAfterFirstRun = $this->embeddingClient->calls;
        $chunkCount = $this->totalChunkCount();
        $hashes = array_column($this->documents(), 'content_hash', 'language_id');

        $this->indexer->index($this->pageId, $this->salesChannelId);

        self::assertSame($callsAfterFirstRun, $this->embeddingClient->calls, 'Unveränderter Inhalt darf keine Embeddings anfordern.');
        self::assertSame($chunkCount, $this->totalChunkCount(), 'Die Anzahl der Chunks bleibt gleich.');
        self::assertSame($hashes, array_column($this->documents(), 'content_hash', 'language_id'));
    }

    public function testGeaenderterSlotInhaltWirdNeuIndexiert(): void
    {
        $this->configureEndpoint();
        $this->indexer->index($this->pageId, $this->salesChannelId);
        $hashBefore = $this->documents()[Defaults::LANGUAGE_SYSTEM]['content_hash'];

        $this->repository('cms_slot.repository')->update([[
            'id' => $this->textSlotId,
            'config' => $this->textConfig('Versand', 'Neu: Lieferung am nächsten Tag.'),
        ]], Context::createDefaultContext());
        $this->indexer->index($this->pageId, $this->salesChannelId);

        $document = $this->documents()[Defaults::LANGUAGE_SYSTEM];
        $chunks = $this->chunks($document['id']);
        self::assertCount(1, $chunks);
        self::assertSame('Neu: Lieferung am nächsten Tag.', $chunks[0]['content'], 'Der Chunk enthält den neuen Text.');
        self::assertNotSame($hashBefore, $document['content_hash'], 'Der content_hash muss sich ändern.');
        self::assertSame('indexed', $document['status']);
    }

    public function testOhneEndpointWirdDasDokumentAlsFehlgeschlagenMarkiert(): void
    {
        $this->indexer->index($this->pageId, $this->salesChannelId);

        $documents = $this->documents();
        self::assertCount(2, $documents);
        foreach ($documents as $document) {
            self::assertSame('failed', $document['status']);
            self::assertStringContainsString('Kein Embedding-Endpoint konfiguriert', (string) $document['error']);
            self::assertStringNotContainsString('liefern', (string) $document['error'], 'Der Fehler darf keinen Seitentext enthalten.');
            self::assertStringNotContainsString('deliver', (string) $document['error'], 'Der Fehler darf keinen Seitentext enthalten.');
        }
        self::assertSame(0, $this->embeddingClient->calls, 'Ohne Endpoint wird kein Embedding angefordert.');
        self::assertSame(0, $this->totalChunkCount());
    }

    public function testEmbeddingFehlerWirdGekuerztGespeichertUndNichtGeworfen(): void
    {
        $this->configureEndpoint();
        $this->embeddingClient->failWith = EmbeddingException::connectionFailed(str_repeat('timeout ', 100));

        $this->indexer->index($this->pageId, $this->salesChannelId);

        $documents = $this->documents();
        self::assertCount(2, $documents);
        foreach ($documents as $document) {
            self::assertSame('failed', $document['status']);
            $error = (string) $document['error'];
            self::assertStringStartsWith('EmbeddingException', $error, 'Der Fehler nennt die Exception-Klasse.');
            self::assertLessThanOrEqual(200, mb_strlen($error), 'Der Fehlertext ist auf 200 Zeichen gekürzt.');
        }
        self::assertSame(0, $this->totalChunkCount(), 'Bei einem Embedding-Fehler werden keine Chunks gespeichert.');
    }

    public function testInaktiverSalesChannelBekommtKeinDokument(): void
    {
        $this->repository('sales_channel.repository')->update(
            [['id' => $this->salesChannelId, 'active' => false]],
            Context::createDefaultContext()
        );
        $this->configureEndpoint();

        $this->indexer->index($this->pageId, $this->salesChannelId);

        self::assertSame([], $this->documents(), 'Ein inaktiver Sales Channel darf kein Dokument erhalten.');
        self::assertSame(0, $this->totalChunkCount(), 'Für einen inaktiven Sales Channel entstehen keine Chunks.');
        self::assertSame(0, $this->embeddingClient->calls, 'Für einen inaktiven Sales Channel wird kein Embedding angefordert.');
    }

    private function configureEndpoint(): void
    {
        $this->systemConfig->set('AiChatPlugin.config.llmBaseUrl', 'https://embedding.invalid/v1', $this->salesChannelId);
        $this->systemConfig->set('AiChatPlugin.config.embeddingModel', self::MODEL, $this->salesChannelId);
    }

    /** @return array<string, array<string, mixed>> keyed by language id (hex) */
    private function documents(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(id)) AS id, LOWER(HEX(language_id)) AS language_id, source_type, source_key, title,
                    content_hash, embedding_model, embedding_dims, status, error, indexed_at
             FROM ai_chat_document WHERE sales_channel_id = ?',
            [hex2bin($this->salesChannelId)]
        );

        return array_column($rows, null, 'language_id');
    }

    /** @return list<array<string, mixed>> */
    private function chunks(string $documentId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT heading, content, vector FROM ai_chat_chunk WHERE document_id = ? ORDER BY position',
            [hex2bin($documentId)]
        );
    }

    private function totalChunkCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ai_chat_chunk');
    }

    private function findOtherLanguageId(): string
    {
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(id)) FROM language WHERE id <> ? ORDER BY created_at LIMIT 1',
            [hex2bin(Defaults::LANGUAGE_SYSTEM)]
        );
        self::assertIsString($id, 'Die Testinstallation braucht eine zweite Sprache (de-DE/en-GB).');

        return $id;
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat indexer test',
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
            'languages' => [['id' => Defaults::LANGUAGE_SYSTEM], ['id' => $this->otherLanguageId]],
            'currencies' => [['id' => Defaults::CURRENCY]],
        ]], Context::createDefaultContext());

        return $id;
    }

    private function firstId(string $table): string
    {
        return (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM `' . $table . '` LIMIT 1');
    }

    private function createCmsPage(): void
    {
        $this->repository('cms_page.repository')->create([[
            'id' => $this->pageId,
            'type' => 'landingpage',
            'translations' => [
                Defaults::LANGUAGE_SYSTEM => ['name' => 'Versandseite'],
                $this->otherLanguageId => ['name' => 'Shipping page'],
            ],
            'sections' => [[
                'position' => 0,
                'type' => 'default',
                'blocks' => [
                    [
                        'position' => 0,
                        'type' => 'text',
                        'slots' => [[
                            'id' => $this->textSlotId,
                            'type' => 'text',
                            'slot' => 'content',
                            'translations' => [
                                Defaults::LANGUAGE_SYSTEM => ['config' => $this->textConfig('Versand', self::TEXT_SYSTEM)],
                                $this->otherLanguageId => ['config' => $this->textConfig('Shipping', self::TEXT_OTHER)],
                            ],
                        ]],
                    ],
                    [
                        'position' => 1,
                        'type' => 'product-listing',
                        'slots' => [[
                            'type' => 'product-listing',
                            'slot' => 'content',
                            'config' => ['boxLayout' => ['source' => 'static', 'value' => 'standard']],
                        ]],
                    ],
                ],
            ]],
        ]], Context::createDefaultContext());
    }

    /** @return array<string, array{source: string, value: string}> */
    private function textConfig(string $heading, string $text): array
    {
        return ['content' => ['source' => 'static', 'value' => '<h2>' . $heading . '</h2><p>' . $text . '</p>']];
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
