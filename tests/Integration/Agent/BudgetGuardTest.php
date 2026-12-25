<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Agent;

use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Agent\BudgetGuard;
use AiChat\Tests\Unit\Service\Agent\ManualClock;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Task 4.4: tokens of all sessions of a sales channel whose last activity is today (server time
 * zone) are summed up and compared with the daily budget.
 */
#[CoversClass(BudgetGuard::class)]
final class BudgetGuardTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    private ManualClock $clock;

    private \DateTimeImmutable $todayStart;

    private string $salesChannelId;

    private string $otherSalesChannelId;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        (new Migration1767225600AiChatTables())->update($this->connection);

        $now = new \DateTimeImmutable('2026-06-15 12:00:00');
        $this->todayStart = $now->setTime(0, 0);
        $this->clock = new ManualClock((float) $now->getTimestamp());
        $this->salesChannelId = Uuid::randomHex();
        $this->otherSalesChannelId = Uuid::randomHex();
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM ai_chat_session WHERE sales_channel_id IN (?)',
            [[Uuid::fromHexToBytes($this->salesChannelId), Uuid::fromHexToBytes($this->otherSalesChannelId)]],
            [ArrayParameterType::BINARY]
        );
    }

    public function testOhneSitzungenNullTokenUndNichtUeberschritten(): void
    {
        $guard = $this->guard();

        self::assertSame(0, $guard->usedTokens($this->salesChannelId), 'Ohne Sitzungen sind 0 Token verbraucht.');
        self::assertFalse($guard->isExceeded($this->salesChannelId, 1000), 'Ohne Sitzungen ist das Budget nicht überschritten.');
    }

    public function testNurSitzungenVonHeuteWerdenGezaehlt(): void
    {
        $this->insertSession($this->salesChannelId, 100, 50, $this->todayStart);
        $this->insertSession($this->salesChannelId, 200, 25, $this->todayStart->setTime(11, 30));
        $this->insertSession($this->salesChannelId, 5000, 5000, $this->todayStart->modify('-1 second'));

        self::assertSame(375, $this->guard()->usedTokens($this->salesChannelId), 'Nur die beiden heutigen Sitzungen zählen, die von gestern nicht.');
    }

    public function testSitzungEinesAnderenSalesChannelsZaehltNicht(): void
    {
        $this->insertSession($this->salesChannelId, 10, 5, $this->todayStart->setTime(9, 0));
        $this->insertSession($this->otherSalesChannelId, 700, 300, $this->todayStart->setTime(9, 0));

        self::assertSame(15, $this->guard()->usedTokens($this->salesChannelId), 'Die Sitzung des anderen Sales Channels zählt nicht.');
    }

    public function testGenauAmBudgetUeberschrittenEinTokenDarunterNicht(): void
    {
        $this->insertSession($this->salesChannelId, 600, 400, $this->todayStart->setTime(10, 0));
        $guard = $this->guard();

        self::assertTrue($guard->isExceeded($this->salesChannelId, 1000), 'Genau am Budget ist es überschritten.');
        self::assertFalse($guard->isExceeded($this->salesChannelId, 1001), 'Ein Token unter dem Budget ist es nicht überschritten.');
    }

    public function testBudgetNullIstNieUeberschritten(): void
    {
        $this->insertSession($this->salesChannelId, 600, 400, $this->todayStart->setTime(10, 0));
        $guard = $this->guard();

        self::assertFalse($guard->isExceeded($this->salesChannelId, 0), 'Budget 0 bedeutet kein Budget.');
        self::assertFalse($guard->isExceeded($this->salesChannelId, -5), 'Ein negatives Budget bedeutet kein Budget.');
    }

    private function guard(): BudgetGuard
    {
        return new BudgetGuard($this->connection, $this->clock);
    }

    private function insertSession(string $salesChannelId, int $prompt, int $completion, \DateTimeImmutable $lastActivity): void
    {
        $utc = $lastActivity->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        $this->connection->insert('ai_chat_session', [
            'id' => Uuid::randomBytes(),
            'sales_channel_id' => Uuid::fromHexToBytes($salesChannelId),
            'session_hash' => hash('sha256', Uuid::randomHex()),
            'locale' => 'de-DE',
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'started_at' => $utc,
            'last_activity_at' => $utc,
            'created_at' => $utc,
            'updated_at' => $utc,
        ]);
    }
}
