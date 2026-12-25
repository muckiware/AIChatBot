<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Daily token budget of a sales channel: sums prompt and completion tokens of all sessions whose
 * last_activity_at (UTC) lies today, the day starting at midnight in the server time zone
 * (date_default_timezone_get()).
 *
 * Known inaccuracy: a session keeps its tokens in total, not per day. A session that reaches
 * over midnight is counted in full on both days.
 */
final readonly class BudgetGuard
{
    /** Served by idx.ai_chat_session.activity (sales_channel_id, last_activity_at). */
    private const USED_TOKENS = 'SELECT COALESCE(SUM(prompt_tokens + completion_tokens), 0)
        FROM ai_chat_session
        WHERE sales_channel_id = ? AND last_activity_at >= ? AND last_activity_at < ?';

    public function __construct(
        private Connection $connection,
        private AgentClockInterface $clock,
    ) {
    }

    /** Tokens used today by all sessions of the sales channel. */
    public function usedTokens(string $salesChannelId): int
    {
        [$dayStart, $nextDayStart] = $this->today();
        $sum = $this->connection->fetchOne(
            self::USED_TOKENS,
            [Uuid::fromHexToBytes($salesChannelId), $dayStart, $nextDayStart]
        );

        return is_numeric($sum) ? (int) $sum : 0;
    }

    /** True when today's tokens reach the budget; a budget of 0 or less means no budget. */
    public function isExceeded(string $salesChannelId, int $dailyTokenBudget): bool
    {
        if ($dailyTokenBudget <= 0) {
            return false;
        }

        return $this->usedTokens($salesChannelId) >= $dailyTokenBudget;
    }

    /** @return array{string, string} start of today and of tomorrow in the server time zone, as UTC */
    private function today(): array
    {
        $serverZone = new \DateTimeZone(date_default_timezone_get());
        $utc = new \DateTimeZone('UTC');
        $now = (new \DateTimeImmutable('@' . (int) floor($this->clock->now())))->setTimezone($serverZone);
        $dayStart = $now->setTime(0, 0);
        $nextDayStart = $dayStart->add(new \DateInterval('P1D'))->setTime(0, 0);

        return [
            $dayStart->setTimezone($utc)->format('Y-m-d H:i:s.v'),
            $nextDayStart->setTimezone($utc)->format('Y-m-d H:i:s.v'),
        ];
    }
}
