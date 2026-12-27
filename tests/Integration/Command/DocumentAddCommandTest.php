<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Command;

use AiChat\Command\DocumentAddCommand;
use AiChat\Command\IndexPageCommand;
use AiChat\Command\IndexRebuildCommand;
use AiChat\Command\SalesChannelOption;
use AiChat\Message\IndexPageMessage;
use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Embedding\EmbeddingException;
use AiChat\Service\Index\Chunker;
use AiChat\Service\Index\DocumentIngestor;
use AiChat\Service\Index\DocumentWriter;
use AiChat\Service\Index\MarkdownTextExtractor;
use AiChat\Service\Retrieval\MySqlVectorStore;
use AiChat\Service\Settings\EmbeddingConfigProvider;
use AiChat\Tests\Integration\Index\FakeEmbeddingClient;
use AiChat\Tests\Integration\ScheduledTask\FakeMessageBus;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Task 2.8: console commands for (re-)indexing and the ingestion of uploaded
 * Markdown/text documents with file copy, all-or-nothing on errors.
 */
#[CoversClass(DocumentAddCommand::class)]
#[CoversClass(DocumentIngestor::class)]
#[CoversClass(IndexPageCommand::class)]
#[CoversClass(IndexRebuildCommand::class)]
#[CoversClass(SalesChannelOption::class)]
final class DocumentAddCommandTest extends TestCase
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

    private const MARKDOWN = "# Versand\nWir liefern innerhalb von **zwei** Werktagen.\n\n## Rückgabe\nRücksendungen sind 30 Tage lang möglich.\n";

    private const MARKDOWN_NEW = "# Lieferzeit\nJetzt in einem Werktag.\n";

    private Connection $connection;

    private SystemConfigService $systemConfig;

    private FakeEmbeddingClient $embeddingClient;

    private Filesystem $filesystem;

    private string $workDir;

    private string $projectDir;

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

        $this->salesChannelId = (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM sales_channel LIMIT 1');
        self::assertTrue(Uuid::isValid($this->salesChannelId), 'Die Testinstallation braucht einen Sales Channel.');

        $this->filesystem = new Filesystem();
        $this->workDir = sys_get_temp_dir() . '/aichat-document-test-' . Uuid::randomHex();
        $this->projectDir = $this->workDir . '/project';
        $this->filesystem->mkdir([$this->workDir . '/source', $this->projectDir]);
        $this->embeddingClient = new FakeEmbeddingClient();
    }

    protected function tearDown(): void
    {
        foreach (['llmBaseUrl', 'embeddingModel'] as $field) {
            $this->systemConfig->set('AiChatPlugin.config.' . $field, null, $this->salesChannelId);
        }
        if ($this->pageIds !== []) {
            $this->repository('cms_page.repository')->delete(
                array_map(static fn (string $id): array => ['id' => $id], $this->pageIds),
                Context::createDefaultContext()
            );
        }
        $this->filesystem->remove($this->workDir);
        $this->dropTables();
    }

    public function testBefehleSindImContainerRegistriert(): void
    {
        foreach ([IndexRebuildCommand::class, IndexPageCommand::class, DocumentAddCommand::class] as $class) {
            self::assertInstanceOf($class, self::getContainer()->get($class), $class . ' muss als Service registriert sein.');
        }
    }

    public function testMarkdownDateiWirdMitAbschnittenUndDateiKopieIndexiert(): void
    {
        $this->configureEndpoint();
        $path = $this->sourceFile('versand-info.md', self::MARKDOWN);
        $hash = hash('sha256', self::MARKDOWN);

        $tester = $this->addTester();
        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path, '--sales-channel' => $this->salesChannelId]), $tester->getDisplay());

        $documents = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(id)) AS id, LOWER(HEX(sales_channel_id)) AS sc, LOWER(HEX(language_id)) AS lang,
                    source_type, source_key, title, url, status, embedding_model FROM ai_chat_document'
        );
        self::assertCount(1, $documents, 'Genau ein Dokument muss entstehen.');
        self::assertSame([
            'sc' => $this->salesChannelId,
            'lang' => Defaults::LANGUAGE_SYSTEM,
            'source_type' => 'upload',
            'source_key' => $hash,
            'title' => 'versand-info',
            'url' => null,
            'status' => 'indexed',
            'embedding_model' => self::MODEL,
        ], array_diff_key($documents[0], ['id' => true]), 'Upload-Dokument: Typ upload, Schlüssel sha256, Titel ohne Endung, Sprache Standard.');

        self::assertSame(
            [['heading' => 'Versand', 'content' => 'Wir liefern innerhalb von zwei Werktagen.'], ['heading' => 'Rückgabe', 'content' => 'Rücksendungen sind 30 Tage lang möglich.']],
            $this->connection->fetchAllAssociative('SELECT heading, content FROM ai_chat_chunk ORDER BY position'),
            'Je Überschrift ein Chunk, Auszeichnung bereinigt.'
        );

        $storagePath = 'files/aichat/' . $hash . '.md';
        $files = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(document_id)) AS document_id, file_name, storage_path, mime, size FROM ai_chat_document_file'
        );
        self::assertSame([[
            'document_id' => $documents[0]['id'],
            'file_name' => 'versand-info.md',
            'storage_path' => $storagePath,
            'mime' => 'text/markdown',
            'size' => \strlen(self::MARKDOWN),
        ]], array_map(static fn (array $row): array => array_merge($row, ['size' => (int) $row['size']]), $files), 'Datei-Metadaten müssen gespeichert sein.');
        self::assertFileExists($this->projectDir . '/' . $storagePath, 'Die Datei muss in den Zielordner kopiert sein.');
        self::assertSame(self::MARKDOWN, file_get_contents($this->projectDir . '/' . $storagePath));
    }

    public function testGleicheDateiErneutErsetztChunksOhneZweitesDokument(): void
    {
        $this->configureEndpoint();
        $path = $this->sourceFile('versand-info.md', self::MARKDOWN);
        $tester = $this->addTester();
        $tester->execute(['path' => $path, '--sales-channel' => $this->salesChannelId]);
        $firstChunkIds = $this->connection->fetchFirstColumn('SELECT id FROM ai_chat_chunk');

        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path, '--sales-channel' => $this->salesChannelId]), $tester->getDisplay());

        self::assertSame(1, $this->rowCount('ai_chat_document'), 'Eindeutig über source_key: kein zweites Dokument.');
        self::assertSame(1, $this->rowCount('ai_chat_document_file'), 'Die Datei-Metadaten werden ersetzt, nicht verdoppelt.');
        $secondChunkIds = $this->connection->fetchFirstColumn('SELECT id FROM ai_chat_chunk');
        self::assertCount(2, $secondChunkIds);
        self::assertSame([], array_intersect($firstChunkIds, $secondChunkIds), 'Die Chunks müssen ersetzt sein.');
    }

    public function testGleicherDateinameMitNeuemInhaltErsetztDasDokument(): void
    {
        $this->configureEndpoint();
        $path = $this->sourceFile('versand-info.md', self::MARKDOWN);
        $tester = $this->addTester();
        $tester->execute(['path' => $path, '--sales-channel' => $this->salesChannelId]);
        $oldFile = $this->projectDir . '/files/aichat/' . hash('sha256', self::MARKDOWN) . '.md';
        self::assertFileExists($oldFile);

        $this->sourceFile('versand-info.md', self::MARKDOWN_NEW);
        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path, '--sales-channel' => $this->salesChannelId]), $tester->getDisplay());

        $newHash = hash('sha256', self::MARKDOWN_NEW);
        self::assertSame([$newHash], $this->connection->fetchFirstColumn('SELECT source_key FROM ai_chat_document'), 'Eindeutig je Dateiname: das alte Dokument ist ersetzt, source_key ist der neue Hash.');
        self::assertSame(
            [['heading' => 'Lieferzeit', 'content' => 'Jetzt in einem Werktag.']],
            $this->connection->fetchAllAssociative('SELECT heading, content FROM ai_chat_chunk ORDER BY position'),
            'Nur die Chunks des neuen Inhalts bleiben.'
        );
        self::assertSame(
            ['files/aichat/' . $newHash . '.md'],
            $this->connection->fetchFirstColumn('SELECT storage_path FROM ai_chat_document_file'),
            'Die Datei-Metadaten zeigen auf die neue Datei.'
        );
        self::assertFileDoesNotExist($oldFile, 'Die alte Datei wird entfernt.');
        self::assertFileExists($this->projectDir . '/files/aichat/' . $newHash . '.md');
    }

    public function testAndererDateinameErzeugtEinWeiteresDokument(): void
    {
        $this->configureEndpoint();
        $tester = $this->addTester();
        $tester->execute(['path' => $this->sourceFile('versand-info.md', self::MARKDOWN), '--sales-channel' => $this->salesChannelId]);
        $tester->execute(['path' => $this->sourceFile('lieferzeit.md', self::MARKDOWN_NEW), '--sales-channel' => $this->salesChannelId]);

        self::assertSame(2, $this->rowCount('ai_chat_document'), 'Verschiedene Dateinamen sind verschiedene Dokumente.');
        self::assertSame(2, $this->rowCount('ai_chat_document_file'));
    }

    public function testErsetzteDateiBleibtWennEinAndererScopeSieNutzt(): void
    {
        $this->configureEndpoint();
        $otherLanguage = Uuid::randomHex();
        $tester = $this->addTester();
        $path = $this->sourceFile('versand-info.md', self::MARKDOWN);
        $tester->execute(['path' => $path, '--sales-channel' => $this->salesChannelId, '--language' => $otherLanguage]);
        $tester->execute(['path' => $path, '--sales-channel' => $this->salesChannelId]);

        $this->sourceFile('versand-info.md', self::MARKDOWN_NEW);
        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path, '--sales-channel' => $this->salesChannelId]));

        self::assertSame(
            [hash('sha256', self::MARKDOWN), hash('sha256', self::MARKDOWN_NEW)],
            $this->connection->fetchFirstColumn('SELECT source_key FROM ai_chat_document ORDER BY language_id = ? DESC', [hex2bin($otherLanguage)]),
            'Nur das Dokument im eigenen Scope (Sales Channel, Sprache) wird ersetzt.'
        );
        self::assertFileExists(
            $this->projectDir . '/files/aichat/' . hash('sha256', self::MARKDOWN) . '.md',
            'Eine Datei, auf die ein anderer Scope noch zeigt, bleibt liegen.'
        );
    }

    public function testUngueltigeEndungEndetMitFehlerOhneZeilen(): void
    {
        $this->configureEndpoint();

        foreach (['handbuch.pdf', 'setup.exe'] as $name) {
            $tester = $this->addTester();
            $exitCode = $tester->execute(['path' => $this->sourceFile($name, 'Text'), '--sales-channel' => $this->salesChannelId]);

            self::assertSame(Command::FAILURE, $exitCode, $name . ' muss abgelehnt werden.');
            self::assertStringContainsString('.md', $tester->getDisplay(), 'Die Meldung nennt die erlaubten Endungen.');
        }
        $this->assertNoRows();
        self::assertSame(0, $this->embeddingClient->calls, 'Ungültige Dateien werden nicht eingebettet.');
    }

    public function testFehlendeDateiEndetMitFehler(): void
    {
        $this->configureEndpoint();
        $tester = $this->addTester();

        self::assertSame(Command::FAILURE, $tester->execute(['path' => $this->workDir . '/fehlt.md', '--sales-channel' => $this->salesChannelId]));
        $this->assertNoRows();
    }

    public function testEndpointFehlerHinterlaesstKeineZeilenUndKeineDatei(): void
    {
        $this->configureEndpoint();
        $this->embeddingClient->failWith = EmbeddingException::connectionFailed('Connection refused');
        $tester = $this->addTester();

        $exitCode = $tester->execute(['path' => $this->sourceFile('versand-info.md', self::MARKDOWN), '--sales-channel' => $this->salesChannelId]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Connection refused', $tester->getDisplay(), 'Die Konsolenmeldung nennt die Ursache.');
        $this->assertNoRows();
        self::assertDirectoryDoesNotExist($this->projectDir . '/files/aichat', 'Ohne Embeddings wird keine Datei kopiert.');
    }

    public function testOhneEndpointEndetMitFehler(): void
    {
        $tester = $this->addTester();

        $exitCode = $tester->execute(['path' => $this->sourceFile('versand-info.md', self::MARKDOWN), '--sales-channel' => $this->salesChannelId]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString(EmbeddingConfigProvider::MISSING_ENDPOINT, $tester->getDisplay());
        $this->assertNoRows();
    }

    public function testUnbekannterSalesChannelEndetMitFehler(): void
    {
        $tester = $this->addTester();

        foreach (['kein-uuid', Uuid::randomHex()] as $salesChannelId) {
            $exitCode = $tester->execute(['path' => $this->sourceFile('versand-info.md', self::MARKDOWN), '--sales-channel' => $salesChannelId]);
            self::assertSame(Command::FAILURE, $exitCode, 'Ungültige oder unbekannte Sales-Channel-Ids werden abgelehnt.');
        }
        $this->assertNoRows();
    }

    public function testIndexPageMitUnbekannterSeiteEndetMitFehler(): void
    {
        $bus = new FakeMessageBus();
        $tester = new CommandTester(new IndexPageCommand($this->repository('cms_page.repository'), $bus, $this->salesChannelOption()));

        $exitCode = $tester->execute(['pageId' => Uuid::randomHex(), '--sales-channel' => $this->salesChannelId]);

        self::assertSame(Command::FAILURE, $exitCode, 'Eine nicht existierende Seite ergibt Exit-Code 1.');
        self::assertSame([], $bus->messages, 'Es wird nichts eingeplant.');
    }

    public function testIndexPagePlantDieSeiteEin(): void
    {
        $bus = new FakeMessageBus();
        $pageId = $this->createPage();
        $tester = new CommandTester(new IndexPageCommand($this->repository('cms_page.repository'), $bus, $this->salesChannelOption()));

        self::assertSame(Command::SUCCESS, $tester->execute(['pageId' => $pageId, '--sales-channel' => $this->salesChannelId]));

        self::assertEquals([new IndexPageMessage($pageId, $this->salesChannelId)], $bus->messages);
        self::assertStringContainsString('eingeplant', $tester->getDisplay());
    }

    public function testRebuildPlantAlleSeitenEin(): void
    {
        $bus = new FakeMessageBus();
        $this->createPage();
        $this->createPage();
        $total = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cms_page');
        $tester = new CommandTester(new IndexRebuildCommand($this->repository('cms_page.repository'), $bus, $this->salesChannelOption()));

        self::assertSame(Command::SUCCESS, $tester->execute(['--sales-channel' => $this->salesChannelId]));

        self::assertCount($total, $bus->messages, 'Jede CMS-Seite wird genau einmal eingeplant, ohne Filter auf den Layout-Typ.');
        foreach ($bus->messages as $message) {
            self::assertInstanceOf(IndexPageMessage::class, $message);
            self::assertSame($this->salesChannelId, $message->salesChannelId);
        }
        self::assertStringContainsString((string) $total, $tester->getDisplay(), 'Die Ausgabe nennt die Anzahl.');
    }

    public function testRebuildOhneSalesChannelEndetMitFehler(): void
    {
        $bus = new FakeMessageBus();
        $tester = new CommandTester(new IndexRebuildCommand($this->repository('cms_page.repository'), $bus, $this->salesChannelOption()));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame([], $bus->messages);
    }

    private function addTester(): CommandTester
    {
        $ingestor = new DocumentIngestor(
            new MarkdownTextExtractor(),
            new Chunker(),
            $this->embeddingClient,
            new EmbeddingConfigProvider($this->systemConfig),
            new DocumentWriter($this->connection, new MySqlVectorStore($this->connection)),
            $this->connection,
            $this->projectDir,
        );

        return new CommandTester(new DocumentAddCommand($ingestor, $this->salesChannelOption()));
    }

    private function salesChannelOption(): SalesChannelOption
    {
        return new SalesChannelOption($this->connection);
    }

    private function configureEndpoint(): void
    {
        $this->systemConfig->set('AiChatPlugin.config.llmBaseUrl', 'https://embedding.invalid/v1', $this->salesChannelId);
        $this->systemConfig->set('AiChatPlugin.config.embeddingModel', self::MODEL, $this->salesChannelId);
    }

    private function sourceFile(string $name, string $content): string
    {
        $path = $this->workDir . '/source/' . $name;
        $this->filesystem->dumpFile($path, $content);

        return $path;
    }

    private function assertNoRows(): void
    {
        foreach (['ai_chat_document', 'ai_chat_chunk', 'ai_chat_document_file'] as $table) {
            self::assertSame(0, $this->rowCount($table), 'Keine halben Zeilen in ' . $table . '.');
        }
    }

    private function rowCount(string $table): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `' . $table . '`');
    }

    private function createPage(): string
    {
        $id = Uuid::randomHex();
        $this->repository('cms_page.repository')->create(
            [['id' => $id, 'type' => 'landingpage', 'name' => 'Command test page']],
            Context::createDefaultContext()
        );
        $this->pageIds[] = $id;

        return $id;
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
