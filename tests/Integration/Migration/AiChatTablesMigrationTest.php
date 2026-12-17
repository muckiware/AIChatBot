<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Migration;

use Doctrine\DBAL\Connection;
use AiChat\Migration\Migration1767225600AiChatTables;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * Task 2.1: the migration creates the eight plugin tables, can be run twice
 * (IF NOT EXISTS) and declares nothing destructive.
 */
#[CoversClass(Migration1767225600AiChatTables::class)]
final class AiChatTablesMigrationTest extends TestCase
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

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->dropTables();
    }

    protected function tearDown(): void
    {
        $this->dropTables();
    }

    public function testCreatesTheEightPluginTables(): void
    {
        (new Migration1767225600AiChatTables())->update($this->connection);

        $found = $this->connection->fetchFirstColumn(
            'SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE \'ai\\_chat\\_%\''
        );
        $expected = self::TABLES;
        sort($found);
        sort($expected);

        self::assertSame($expected, $found);
    }

    public function testCanBeRunTwice(): void
    {
        $migration = new Migration1767225600AiChatTables();

        $migration->update($this->connection);
        $migration->update($this->connection);
        $migration->updateDestructive($this->connection);

        self::assertCount(
            8,
            $this->connection->fetchFirstColumn(
                'SELECT TABLE_NAME FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE \'ai\\_chat\\_%\''
            )
        );
    }

    public function testChunkStoresAVectorBlobAndDocumentIsUniquePerScopeAndSource(): void
    {
        (new Migration1767225600AiChatTables())->update($this->connection);

        $chunkColumns = $this->connection->fetchAllAssociative(
            'SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'ai_chat_chunk\''
        );
        $vectorType = null;
        foreach ($chunkColumns as $column) {
            if ($column['COLUMN_NAME'] === 'vector') {
                $vectorType = $column['DATA_TYPE'];
            }
        }
        self::assertSame('mediumblob', $vectorType);

        $documentIndexes = $this->connection->fetchAllKeyValue(
            'SELECT DISTINCT INDEX_NAME, NON_UNIQUE FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'ai_chat_document\''
        );
        self::assertArrayHasKey('uniq.ai_chat_document.source', $documentIndexes);
        self::assertSame(0, (int) $documentIndexes['uniq.ai_chat_document.source']);
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
}
