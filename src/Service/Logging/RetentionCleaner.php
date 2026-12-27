<?php declare(strict_types=1);

namespace AiChat\Service\Logging;

use AiChat\Service\Agent\AgentClockInterface;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Per sales channel with sessions, deletes the sessions whose last_activity_at (UTC) is older than
 * AiChatPlugin.config.retentionDays of that sales channel (whole number of days, at least 1, default 30),
 * first their messages and tool calls, then the session, in one transaction per sales channel.
 * Logs the number of deleted sessions once per run, without ids.
 */
final readonly class RetentionCleaner implements RetentionCleanerInterface
{
    public const RETENTION_DAYS_KEY = 'AiChatPlugin.config.retentionDays';

    public const DEFAULT_RETENTION_DAYS = 30;

    private const DAY_SECONDS = 86400;

    public function __construct(
        private Connection $connection,
        private SystemConfigService $systemConfig,
        private AgentClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function run(): int
    {
        $salesChannelIds = $this->connection->fetchFirstColumn('SELECT DISTINCT LOWER(HEX(sales_channel_id)) FROM ai_chat_session');

        $deleted = 0;
        foreach ($salesChannelIds as $salesChannelId) {
            $deleted += $this->cleanSalesChannel((string) $salesChannelId);
        }
        $this->logger->info('AiChat: retention removed expired chat sessions', ['sessions' => $deleted]);

        return $deleted;
    }

    private function cleanSalesChannel(string $salesChannelId): int
    {
        $cutoff = UtcTime::format($this->clock->now() - $this->retentionDays($salesChannelId) * self::DAY_SECONDS);
        $params = [Uuid::fromHexToBytes($salesChannelId), $cutoff];

        return $this->connection->transactional(function (Connection $connection) use ($params): int {
            foreach (['ai_chat_message', 'ai_chat_tool_call'] as $table) {
                $connection->executeStatement(
                    'DELETE t FROM ' . $table . ' t INNER JOIN ai_chat_session s ON s.id = t.session_id
                     WHERE s.sales_channel_id = ? AND s.last_activity_at < ?',
                    $params
                );
            }

            return (int) $connection->executeStatement(
                'DELETE FROM ai_chat_session WHERE sales_channel_id = ? AND last_activity_at < ?',
                $params
            );
        });
    }

    /** Whole number of at least 1 (also as numeric string); anything else falls back to 30. */
    private function retentionDays(string $salesChannelId): int
    {
        $value = $this->systemConfig->get(self::RETENTION_DAYS_KEY, $salesChannelId);
        if (\is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1) {
            $value = (int) $value;
        }

        return \is_int($value) && $value >= 1 ? $value : self::DEFAULT_RETENTION_DAYS;
    }
}
