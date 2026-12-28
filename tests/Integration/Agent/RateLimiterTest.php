<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Agent;

use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Agent\RateLimiter;
use AiChat\Tests\Integration\Tools\RecordingLogger;
use AiChat\Tests\Unit\Service\Agent\ManualClock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Task 4.4: fixed window of 60 seconds per hash of session and IP, counted and checked in one
 * locked step; neither session id nor IP are stored or logged.
 */
#[CoversClass(RateLimiter::class)]
final class RateLimiterTest extends TestCase
{
    use KernelTestBehaviour;

    private const IP = '203.0.113.77';

    private const OTHER_IP = '198.51.100.23';

    private Connection $connection;

    private ManualClock $clock;

    private RecordingLogger $logger;

    private string $sessionId;

    private const SALES_CHANNEL = '0195cce0723e7128be4e1133c729e679';

    private const OTHER_SALES_CHANNEL = '98432def39fc4624b33213a56b8c944d';

    /** @var list<string> */
    private array $usedKeys = [];

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        (new Migration1767225600AiChatTables())->update($this->connection);

        $this->clock = new ManualClock(1_780_000_000.25);
        $this->logger = new RecordingLogger();
        $this->sessionId = 'sess-' . Uuid::randomHex();
    }

    protected function tearDown(): void
    {
        if ($this->usedKeys === []) {
            return;
        }
        $this->connection->executeStatement(
            'DELETE FROM ai_chat_rate_limit WHERE bucket_key IN (?)',
            [$this->usedKeys],
            [ArrayParameterType::STRING]
        );
    }

    public function testZehnAnfragenImFensterSindErlaubtDieElfteUndZwoelfteNicht(): void
    {
        $limiter = $this->limiter();

        for ($i = 1; $i <= 10; ++$i) {
            self::assertTrue($this->ask($limiter, $this->sessionId, self::IP), "Anfrage {$i} ist erlaubt.");
            $this->clock->advance(1.0);
        }

        self::assertFalse($this->ask($limiter, $this->sessionId, self::IP), 'Die elfte Anfrage ist nicht erlaubt.');
        self::assertFalse($this->ask($limiter, $this->sessionId, self::IP), 'Die zwölfte Anfrage ist auch nicht erlaubt.');
    }

    public function testAndereSitzungOderAndereIpHatEinenEigenenZaehler(): void
    {
        $limiter = $this->limiter();
        for ($i = 0; $i < 11; ++$i) {
            $this->ask($limiter, $this->sessionId, self::IP);
        }
        self::assertFalse($this->ask($limiter, $this->sessionId, self::IP), 'Der Zähler der Sitzung ist erschöpft.');

        $otherSession = 'sess-' . Uuid::randomHex();
        self::assertTrue($this->ask($limiter, $otherSession, self::IP), 'Eine andere Sitzung hat einen eigenen Zähler.');
        self::assertTrue($this->ask($limiter, $this->sessionId, self::OTHER_IP), 'Eine andere IP hat einen eigenen Zähler.');
    }

    public function testNachEinundsechzigSekundenBeginntEinNeuesFenster(): void
    {
        $limiter = $this->limiter();
        for ($i = 0; $i < 11; ++$i) {
            $this->ask($limiter, $this->sessionId, self::IP);
        }
        self::assertFalse($this->ask($limiter, $this->sessionId, self::IP), 'Im alten Fenster ist das Limit erreicht.');

        $this->clock->advance(61.0);

        self::assertTrue($this->ask($limiter, $this->sessionId, self::IP), 'Nach 61 Sekunden ist die Anfrage wieder erlaubt.');
        $row = $this->row($this->sessionId, self::IP);
        self::assertSame('1', (string) $row['count'], 'Der Zähler beginnt im neuen Fenster bei 1.');
        self::assertSame($this->utc($this->clock->now()), $row['window_start'], 'window_start steht im neuen Fenster.');

        for ($i = 2; $i <= 10; ++$i) {
            self::assertTrue($this->ask($limiter, $this->sessionId, self::IP), "Anfrage {$i} im neuen Fenster ist erlaubt.");
        }
        self::assertFalse($this->ask($limiter, $this->sessionId, self::IP), 'Die elfte Anfrage im neuen Fenster ist nicht erlaubt.');
    }

    public function testDieTabelleEnthaeltNurDenHash(): void
    {
        $this->ask($this->limiter(), $this->sessionId, self::IP);

        $row = $this->row($this->sessionId, self::IP);
        self::assertSame(hash('sha256', $this->sessionId . '|' . self::IP), $row['bucket_key'], 'Schlüssel ist der SHA-256-Hash aus Sitzung|IP.');
        $stored = serialize($this->connection->fetchAllAssociative('SELECT * FROM ai_chat_rate_limit'));
        self::assertStringNotContainsString($this->sessionId, $stored, 'Die Sitzungs-ID steht nicht in der Tabelle.');
        self::assertStringNotContainsString(self::IP, $stored, 'Die IP steht nicht in der Tabelle.');
    }

    public function testAblehnungLoggtWederSitzungNochIpNochHash(): void
    {
        $limiter = $this->limiter();
        for ($i = 0; $i < 11; ++$i) {
            $this->ask($limiter, $this->sessionId, self::IP);
        }

        self::assertCount(1, $this->logger->records, 'Genau eine Logzeile für die eine Ablehnung.');
        self::assertSame('info', $this->logger->records[0]['level'], 'Die Ablehnung wird auf info geloggt.');
        self::assertSame('AiChat rate limit reached', $this->logger->records[0]['message']);
        $log = serialize($this->logger->records);
        self::assertStringNotContainsString($this->sessionId, $log, 'Keine Sitzungs-ID im Log.');
        self::assertStringNotContainsString(self::IP, $log, 'Keine IP im Log.');
        self::assertStringNotContainsString(hash('sha256', $this->sessionId . '|' . self::IP), $log, 'Kein Hash im Log.');
    }

    public function testFuenfundzwanzigAnfragenJeSalesChannelSindErlaubtDieSechsundzwanzigsteNicht(): void
    {
        $limiter = $this->limiter();

        for ($i = 1; $i <= 25; ++$i) {
            self::assertTrue($this->askSalesChannel($limiter, self::SALES_CHANNEL, 25), "Anfrage {$i} des Sales Channels ist erlaubt.");
        }

        self::assertFalse($this->askSalesChannel($limiter, self::SALES_CHANNEL, 25), 'Die 26. Anfrage ist nicht erlaubt.');
        self::assertSame('AiChat sales channel rate limit reached', $this->logger->records[0]['message'] ?? null);
        self::assertStringNotContainsString(self::SALES_CHANNEL, serialize($this->logger->records), 'Keine Sales-Channel-ID im Log.');
    }

    public function testAndererSalesChannelHatEinenEigenenZaehler(): void
    {
        $limiter = $this->limiter();
        for ($i = 0; $i < 26; ++$i) {
            $this->askSalesChannel($limiter, self::SALES_CHANNEL, 25);
        }
        self::assertFalse($this->askSalesChannel($limiter, self::SALES_CHANNEL, 25), 'Der Zähler des Sales Channels ist erschöpft.');

        self::assertTrue($this->askSalesChannel($limiter, self::OTHER_SALES_CHANNEL, 25), 'Ein anderer Sales Channel hat einen eigenen Zähler.');
        self::assertTrue($this->ask($limiter, $this->sessionId, self::IP), 'Das Sitzungslimit zählt getrennt vom Limit des Sales Channels.');
    }

    public function testNullSchaltetDasLimitJeSalesChannelAb(): void
    {
        $limiter = $this->limiter();

        for ($i = 1; $i <= 40; ++$i) {
            self::assertTrue($this->askSalesChannel($limiter, self::SALES_CHANNEL, 0), "Mit 0 ist Anfrage {$i} erlaubt.");
        }
        self::assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ai_chat_rate_limit WHERE bucket_key = ?',
            [hash('sha256', 'sales-channel|' . self::SALES_CHANNEL)]
        ), 'Mit 0 wird nichts gezählt.');
    }

    public function testSchluesselDesSalesChannelsIstEinHashOhneIp(): void
    {
        $limiter = $this->limiter();
        $this->askSalesChannel($limiter, self::SALES_CHANNEL, 25);
        $this->askSalesChannel($limiter, self::SALES_CHANNEL, 25);

        $count = $this->connection->fetchOne(
            'SELECT `count` FROM ai_chat_rate_limit WHERE bucket_key = ?',
            [hash('sha256', 'sales-channel|' . self::SALES_CHANNEL)]
        );
        self::assertSame('2', (string) $count, 'Der Zähler steht unter dem Hash aus der Sales-Channel-ID.');
    }

    private function askSalesChannel(RateLimiter $limiter, string $salesChannelId, int $limit): bool
    {
        $this->usedKeys[] = hash('sha256', 'sales-channel|' . $salesChannelId);

        return $limiter->isAllowedForSalesChannel($salesChannelId, $limit);
    }

    private function limiter(): RateLimiter
    {
        return new RateLimiter($this->connection, $this->clock, $this->logger);
    }

    private function ask(RateLimiter $limiter, string $sessionId, string $ip): bool
    {
        $this->usedKeys[] = hash('sha256', $sessionId . '|' . $ip);

        return $limiter->isAllowed($sessionId, $ip);
    }

    /** @return array<string, mixed> */
    private function row(string $sessionId, string $ip): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT bucket_key, window_start, `count` FROM ai_chat_rate_limit WHERE bucket_key = ?',
            [hash('sha256', $sessionId . '|' . $ip)]
        );
        self::assertIsArray($row, 'Es gibt einen Eintrag für Sitzung und IP.');

        return $row;
    }

    private function utc(float $timestamp): string
    {
        $time = \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $timestamp));
        self::assertInstanceOf(\DateTimeImmutable::class, $time);

        return $time->format('Y-m-d H:i:s.v');
    }
}
