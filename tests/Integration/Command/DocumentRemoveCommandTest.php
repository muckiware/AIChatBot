<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Command;

use AiChat\Command\DocumentAddCommand;
use AiChat\Command\DocumentRemoveCommand;
use AiChat\Command\SalesChannelOption;
use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Index\Chunker;
use AiChat\Service\Index\DocumentIngestor;
use AiChat\Service\Index\DocumentRemover;
use AiChat\Service\Index\DocumentWriter;
use AiChat\Service\Index\MarkdownTextExtractor;
use AiChat\Service\Retrieval\MySqlVectorStore;
use AiChat\Service\Settings\EmbeddingConfigProvider;
use AiChat\Tests\Integration\Index\FakeEmbeddingClient;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Task 5.6a: ai-chat:document:remove deletes an uploaded document (from ai-chat:document:add) with its
 * chunks, file row and file copy, found by file hash or title; without a match it ends with an error.
 */
#[CoversClass(DocumentRemoveCommand::class)]
#[CoversClass(DocumentRemover::class)]
final class DocumentRemoveCommandTest extends TestCase
{
    use KernelTestBehaviour;

    private const TABLES = ['ai_chat_document', 'ai_chat_chunk', 'ai_chat_document_file'];

    private const SHIPPING = "# Versand\nWir liefern innerhalb von zwei Werktagen.\n";

    private const RETURNS = "# Rückgabe\nRücksendungen sind 30 Tage lang möglich.\n";

    private Connection $connection;

    private SystemConfigService $systemConfig;

    private Filesystem $filesystem;

    private string $workDir;

    private string $projectDir;

    private string $salesChannelId;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $systemConfig = self::getContainer()->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $systemConfig);
        $this->systemConfig = $systemConfig;

        $this->dropTables();
        (new Migration1767225600AiChatTables())->update($this->connection);

        $this->salesChannelId = (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM sales_channel LIMIT 1');
        self::assertTrue(Uuid::isValid($this->salesChannelId), 'Die Testinstallation braucht einen Sales Channel.');
        $this->systemConfig->set('AiChatPlugin.config.llmBaseUrl', 'https://embedding.invalid/v1', $this->salesChannelId);

        $this->filesystem = new Filesystem();
        $this->workDir = sys_get_temp_dir() . '/aichat-document-remove-' . Uuid::randomHex();
        $this->projectDir = $this->workDir . '/project';
        $this->filesystem->mkdir([$this->workDir . '/source', $this->projectDir]);
    }

    protected function tearDown(): void
    {
        $this->systemConfig->set('AiChatPlugin.config.llmBaseUrl', null, $this->salesChannelId);
        $this->filesystem->remove($this->workDir);
        $this->dropTables();
    }

    public function testBefehlIstImContainerRegistriert(): void
    {
        self::assertInstanceOf(DocumentRemoveCommand::class, self::getContainer()->get(DocumentRemoveCommand::class));
    }

    public function testEntferntDokumentChunksDateizeileUndDateiPerHash(): void
    {
        $this->add('versand.md', self::SHIPPING);
        $this->add('rueckgabe.md', self::RETURNS);
        $hash = hash('sha256', self::SHIPPING);

        $tester = $this->removeTester();
        self::assertSame(Command::SUCCESS, $tester->execute(['sales-channel-id' => $this->salesChannelId, 'document' => strtoupper($hash)]), $tester->getDisplay());

        self::assertSame([hash('sha256', self::RETURNS)], $this->connection->fetchFirstColumn('SELECT source_key FROM ai_chat_document'), 'Nur das genannte Dokument entfällt.');
        self::assertSame(1, $this->rowCount('ai_chat_chunk'), 'Die Chunks des Dokuments entfallen.');
        self::assertSame(['rueckgabe.md'], $this->connection->fetchFirstColumn('SELECT file_name FROM ai_chat_document_file'), 'Die Dateizeile entfällt.');
        self::assertFileDoesNotExist($this->storedFile(self::SHIPPING), 'Die kopierte Datei wird gelöscht.');
        self::assertFileExists($this->storedFile(self::RETURNS), 'Die Datei des anderen Dokuments bleibt.');
        self::assertStringContainsString('versand', $tester->getDisplay(), 'Die Ausgabe nennt das entfernte Dokument.');
    }

    public function testEntferntDokumentPerTitel(): void
    {
        $this->add('versand.md', self::SHIPPING);

        $tester = $this->removeTester();
        self::assertSame(Command::SUCCESS, $tester->execute(['sales-channel-id' => $this->salesChannelId, 'document' => 'versand']), $tester->getDisplay());

        foreach (self::TABLES as $table) {
            self::assertSame(0, $this->rowCount($table), 'Keine Zeilen mehr in ' . $table . '.');
        }
        self::assertFileDoesNotExist($this->storedFile(self::SHIPPING));
    }

    public function testOhneTrefferEndetMitFehlerUndLaesstAllesStehen(): void
    {
        $this->add('versand.md', self::SHIPPING);

        $tester = $this->removeTester();
        self::assertSame(Command::FAILURE, $tester->execute(['sales-channel-id' => $this->salesChannelId, 'document' => 'unbekannt']));
        self::assertStringContainsString('Kein hochgeladenes Dokument', $tester->getDisplay());

        self::assertSame(1, $this->rowCount('ai_chat_document'), 'Ohne Treffer bleibt das Dokument.');
        self::assertFileExists($this->storedFile(self::SHIPPING));
    }

    public function testCmsSeitenUndAndereSalesChannelsWerdenNichtGetroffen(): void
    {
        $this->insertCmsDocument('versand');
        $this->add('versand.md', self::SHIPPING);
        $otherSalesChannel = $this->otherSalesChannelId();

        $tester = $this->removeTester();
        self::assertSame(Command::FAILURE, $tester->execute(['sales-channel-id' => $otherSalesChannel, 'document' => 'versand']), 'Im anderen Sales Channel gibt es kein solches Dokument.');
        self::assertSame(Command::SUCCESS, $tester->execute(['sales-channel-id' => $this->salesChannelId, 'document' => 'versand']), $tester->getDisplay());

        self::assertSame(['cms_page'], $this->connection->fetchFirstColumn('SELECT source_type FROM ai_chat_document'), 'Indexierte CMS-Seiten mit gleichem Titel bleiben.');
    }

    public function testHashEntferntDieDateiInAllenSprachen(): void
    {
        $otherLanguage = Uuid::randomHex();
        $this->add('versand.md', self::SHIPPING);
        $this->add('versand.md', self::SHIPPING, $otherLanguage);
        self::assertSame(2, $this->rowCount('ai_chat_document'));

        $tester = $this->removeTester();
        self::assertSame(Command::SUCCESS, $tester->execute(['sales-channel-id' => $this->salesChannelId, 'document' => hash('sha256', self::SHIPPING)]), $tester->getDisplay());

        self::assertSame(0, $this->rowCount('ai_chat_document'), 'Der Hash nennt die Datei: alle Sprachen entfallen.');
        self::assertFileDoesNotExist($this->storedFile(self::SHIPPING));
    }

    public function testMehrdeutigerTitelEndetMitFehlerUndNenntDieHashes(): void
    {
        $this->add('faq.md', self::SHIPPING);
        $this->add('faq.md', self::RETURNS, Uuid::randomHex());

        $tester = $this->removeTester();
        self::assertSame(Command::FAILURE, $tester->execute(['sales-channel-id' => $this->salesChannelId, 'document' => 'faq']));

        self::assertStringContainsString(hash('sha256', self::SHIPPING), $tester->getDisplay(), 'Die Meldung nennt die Hashes zur Auswahl.');
        self::assertSame(2, $this->rowCount('ai_chat_document'), 'Bei mehrdeutigem Titel wird nichts gelöscht.');
    }

    public function testUngueltigerOderUnbekannterSalesChannelEndetMitFehler(): void
    {
        $tester = $this->removeTester();

        self::assertSame(Command::FAILURE, $tester->execute(['sales-channel-id' => 'kein-hex', 'document' => 'versand']));
        self::assertSame(Command::FAILURE, $tester->execute(['sales-channel-id' => Uuid::randomHex(), 'document' => 'versand']));
    }

    private function add(string $name, string $content, ?string $languageId = null): void
    {
        $path = $this->workDir . '/source/' . $name;
        $this->filesystem->dumpFile($path, $content);
        $ingestor = new DocumentIngestor(
            new MarkdownTextExtractor(),
            new Chunker(),
            new FakeEmbeddingClient(),
            new EmbeddingConfigProvider($this->systemConfig),
            new DocumentWriter($this->connection, new MySqlVectorStore($this->connection)),
            $this->connection,
            $this->projectDir,
        );
        $tester = new CommandTester(new DocumentAddCommand($ingestor, new SalesChannelOption($this->connection)));
        $arguments = ['path' => $path, '--sales-channel' => $this->salesChannelId];
        if ($languageId !== null) {
            $arguments['--language'] = $languageId;
        }
        self::assertSame(Command::SUCCESS, $tester->execute($arguments), $tester->getDisplay());
    }

    private function removeTester(): CommandTester
    {
        $remover = new DocumentRemover(
            new DocumentWriter($this->connection, new MySqlVectorStore($this->connection)),
            $this->connection,
            $this->projectDir,
        );

        return new CommandTester(new DocumentRemoveCommand($remover, new SalesChannelOption($this->connection)));
    }

    private function storedFile(string $content): string
    {
        return $this->projectDir . '/files/aichat/' . hash('sha256', $content) . '.md';
    }

    private function insertCmsDocument(string $title): void
    {
        $this->connection->executeStatement(
            'INSERT INTO ai_chat_document (id, sales_channel_id, language_id, source_type, source_key, title, content_hash, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))',
            [Uuid::randomBytes(), Uuid::fromHexToBytes($this->salesChannelId), Uuid::randomBytes(), 'cms_page', Uuid::randomHex(), $title, str_repeat('a', 64), 'indexed']
        );
    }

    private function otherSalesChannelId(): string
    {
        $id = $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM sales_channel WHERE id <> ? LIMIT 1', [Uuid::fromHexToBytes($this->salesChannelId)]);
        self::assertIsString($id, 'Die Testinstallation braucht einen zweiten Sales Channel.');

        return $id;
    }

    private function rowCount(string $table): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `' . $table . '`');
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
}
