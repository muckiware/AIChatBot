<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Logging;

use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Logging\RetentionCleaner;
use AiChat\Tests\Integration\Tools\RecordingLogger;
use AiChat\Tests\Unit\Service\Agent\ManualClock;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Task 4.5: sessions whose last activity is older than AiChatPlugin.config.retentionDays (per sales channel,
 * default 30) are deleted together with their messages and tool calls.
 */
#[CoversClass(RetentionCleaner::class)]
final class RetentionCleanerTest extends TestCase
{
    use KernelTestBehaviour;

    private const RETENTION_DAYS = 'AiChatPlugin.config.retentionDays';

    private const DAY = 86400;

    private Connection $connection;

    private SystemConfigService $systemConfig;

    private ManualClock $clock;

    private RecordingLogger $logger;

    private SalesChannelFixture $salesChannels;

    private string $salesChannelId;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $systemConfig = $container->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $systemConfig);
        $this->systemConfig = $systemConfig;
        $salesChannelRepository = $container->get('sales_channel.repository');
        self::assertInstanceOf(EntityRepository::class, $salesChannelRepository);

        (new Migration1767225600AiChatTables())->update($this->connection);
        $this->clearLogTables();
        $this->salesChannels = new SalesChannelFixture($this->connection, $salesChannelRepository, $systemConfig);
        $this->salesChannelId = $this->salesChannels->create();
        $this->clock = new ManualClock(1_780_000_000.0);
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        $this->salesChannels->cleanUp();
        $this->clearLogTables();
    }

    public function testAbgelaufeneSitzungWirdMitNachrichtenUndWerkzeugaufrufenGeloescht(): void
    {
        $this->salesChannels->setConfig(self::RETENTION_DAYS, 7, $this->salesChannelId);
        $expired = $this->insertSession($this->salesChannelId, 7 * self::DAY + 1);
        $fresh = $this->insertSession($this->salesChannelId, 7 * self::DAY - 60);

        $deleted = $this->cleaner()->run();

        self::assertSame(1, $deleted, 'Genau die abgelaufene Sitzung wird gelöscht.');
        self::assertFalse($this->sessionExists($expired), 'Die Sitzung älter als die Frist ist gelöscht.');
        self::assertSame(0, $this->rowCount('ai_chat_message', $expired), 'Ihre Nachrichten sind gelöscht.');
        self::assertSame(0, $this->rowCount('ai_chat_tool_call', $expired), 'Ihre Werkzeugaufrufe sind gelöscht.');
        self::assertTrue($this->sessionExists($fresh), 'Die frische Sitzung bleibt.');
        self::assertSame(1, $this->rowCount('ai_chat_message', $fresh), 'Die Nachrichten der frischen Sitzung bleiben.');
        self::assertSame(1, $this->rowCount('ai_chat_tool_call', $fresh), 'Die Werkzeugaufrufe der frischen Sitzung bleiben.');
    }

    public function testFristGiltJeSalesChannel(): void
    {
        $otherSalesChannelId = $this->salesChannels->create();
        $this->salesChannels->setConfig(self::RETENTION_DAYS, 1, $this->salesChannelId);
        $this->salesChannels->setConfig(self::RETENTION_DAYS, 30, $otherSalesChannelId);
        $short = $this->insertSession($this->salesChannelId, 2 * self::DAY);
        $long = $this->insertSession($otherSalesChannelId, 2 * self::DAY);

        $this->cleaner()->run();

        self::assertFalse($this->sessionExists($short), 'Bei einem Tag Frist verschwindet die zwei Tage alte Sitzung.');
        self::assertTrue($this->sessionExists($long), 'Bei 30 Tagen Frist bleibt die zwei Tage alte Sitzung.');
    }

    public function testUngueltigeFristFaelltAufDreissigTage(): void
    {
        $textSalesChannelId = $this->salesChannels->create();
        $unsetSalesChannelId = $this->salesChannels->create();
        $this->salesChannels->setConfig(self::RETENTION_DAYS, 0, $this->salesChannelId);
        $this->salesChannels->setConfig(self::RETENTION_DAYS, 'abc', $textSalesChannelId);

        $kept = [];
        $expired = [];
        foreach ([$this->salesChannelId, $textSalesChannelId, $unsetSalesChannelId] as $salesChannelId) {
            $kept[] = $this->insertSession($salesChannelId, 29 * self::DAY);
            $expired[] = $this->insertSession($salesChannelId, 31 * self::DAY);
        }

        $deleted = $this->cleaner()->run();

        self::assertSame(3, $deleted, 'Je Sales Channel wird nur die 31 Tage alte Sitzung gelöscht.');
        foreach ($kept as $id) {
            self::assertTrue($this->sessionExists($id), 'Bei Frist 0, Text oder ohne Wert gelten 30 Tage: 29 Tage alt bleibt.');
        }
        foreach ($expired as $id) {
            self::assertFalse($this->sessionExists($id), 'Bei Frist 0, Text oder ohne Wert gelten 30 Tage: 31 Tage alt wird gelöscht.');
        }
    }

    public function testRueckgabeIstDieZahlDerGeloeschtenSitzungenUndWirdOhneIdsGeloggt(): void
    {
        $otherSalesChannelId = $this->salesChannels->create();
        $this->salesChannels->setConfig(self::RETENTION_DAYS, 1, $this->salesChannelId);
        $ids = [
            $this->insertSession($this->salesChannelId, 3 * self::DAY),
            $this->insertSession($this->salesChannelId, 5 * self::DAY),
            $this->insertSession($otherSalesChannelId, 40 * self::DAY),
        ];
        $this->insertSession($otherSalesChannelId, 3 * self::DAY);

        self::assertSame(3, $this->cleaner()->run(), 'Die Rückgabe zählt die gelöschten Sitzungen aller Sales Channels.');
        self::assertSame(1, $this->sessionCount(), 'Nur die Sitzung innerhalb der Frist bleibt.');

        self::assertCount(1, $this->logger->records, 'Ein Logeintrag je Lauf.');
        self::assertSame(3, $this->logger->records[0]['context']['sessions'] ?? null, 'Der Logeintrag nennt die Zahl der gelöschten Sitzungen.');
        $log = serialize($this->logger->records);
        foreach ([...$ids, $this->salesChannelId, $otherSalesChannelId] as $id) {
            self::assertStringNotContainsString($id, $log, 'Im Log stehen keine IDs.');
        }

        self::assertSame(0, $this->cleaner()->run(), 'Ein zweiter Lauf findet nichts mehr.');
    }

    private function cleaner(): RetentionCleaner
    {
        return new RetentionCleaner($this->connection, $this->systemConfig, $this->clock, $this->logger);
    }

    /** Inserts a session whose last activity lies $ageSeconds before the clock, with one message and one tool call. */
    private function insertSession(string $salesChannelId, int $ageSeconds): string
    {
        $id = Uuid::randomHex();
        $lastActivity = $this->utc($this->clock->now() - $ageSeconds);
        $this->connection->insert('ai_chat_session', [
            'id' => Uuid::fromHexToBytes($id),
            'sales_channel_id' => Uuid::fromHexToBytes($salesChannelId),
            'session_hash' => hash('sha256', $id),
            'started_at' => $lastActivity,
            'last_activity_at' => $lastActivity,
            'created_at' => $lastActivity,
            'updated_at' => $lastActivity,
        ]);
        $this->connection->insert('ai_chat_message', [
            'id' => Uuid::randomBytes(),
            'session_id' => Uuid::fromHexToBytes($id),
            'role' => 'user',
            'created_at' => $lastActivity,
        ]);
        $this->connection->insert('ai_chat_tool_call', [
            'id' => Uuid::randomBytes(),
            'session_id' => Uuid::fromHexToBytes($id),
            'tool' => 'search_products',
            'duration_ms' => 10,
            'status' => 'ok',
            'created_at' => $lastActivity,
        ]);

        return $id;
    }

    private function sessionExists(string $id): bool
    {
        return $this->rowCount('ai_chat_session', $id, 'id') === 1;
    }

    private function rowCount(string $table, string $sessionId, string $column = 'session_id'): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM `' . $table . '` WHERE `' . $column . '` = ?',
            [Uuid::fromHexToBytes($sessionId)]
        );
    }

    private function sessionCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ai_chat_session');
    }

    private function utc(float $timestamp): string
    {
        $time = \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $timestamp));
        self::assertInstanceOf(\DateTimeImmutable::class, $time);

        return $time->format('Y-m-d H:i:s.v');
    }

    private function clearLogTables(): void
    {
        foreach (['ai_chat_tool_call', 'ai_chat_message', 'ai_chat_session'] as $table) {
            $this->connection->executeStatement('DELETE FROM `' . $table . '`');
        }
    }
}
