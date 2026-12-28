<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Fixed windows of 60 seconds, counted in ai_chat_rate_limit: per session and client IP (bucket key
 * SHA-256 of "session id|IP", limit 10) and per sales channel (bucket key SHA-256 of
 * "sales-channel|<id>", limit from the settings). Session id, IP and sales channel id are never stored or logged.
 * Counting and checking happen in one transaction with the row locked (SELECT … FOR UPDATE), so
 * concurrent requests of the same bucket are counted one after another. Times are stored in UTC.
 */
final readonly class RateLimiter
{
    public const WINDOW_SECONDS = 60;

    public const DEFAULT_LIMIT = 10;

    /** Creates the row of a new bucket (count 0) or leaves an existing one untouched; locks it either way. */
    private const ENSURE_ROW = 'INSERT INTO ai_chat_rate_limit (bucket_key, window_start, `count`, updated_at)
        VALUES (?, ?, 0, ?) ON DUPLICATE KEY UPDATE bucket_key = bucket_key';

    public function __construct(
        private Connection $connection,
        private AgentClockInterface $clock,
        private LoggerInterface $logger,
        private int $limit = self::DEFAULT_LIMIT,
    ) {
    }

    /** Counts one request per call; false when the session limit of the current window is reached. */
    public function isAllowed(string $sessionId, string $clientIp): bool
    {
        return $this->count(hash('sha256', $sessionId . '|' . $clientIp), $this->limit, 'AiChat rate limit reached');
    }

    /**
     * Counts one request of the sales channel per call (all sessions together); false when the limit of the
     * current window is reached. A limit of 0 switches the check off (nothing is counted).
     */
    public function isAllowedForSalesChannel(string $salesChannelId, int $limitPerMinute): bool
    {
        if ($limitPerMinute <= 0) {
            return true;
        }

        return $this->count(hash('sha256', 'sales-channel|' . $salesChannelId), $limitPerMinute, 'AiChat sales channel rate limit reached');
    }

    private function count(string $bucketKey, int $limit, string $rejectionMessage): bool
    {
        $now = $this->clock->now();
        $count = $this->connection->transactional(
            fn (Connection $connection): int => $this->countRequest($connection, $bucketKey, $now)
        );
        if ($count <= $limit) {
            return true;
        }
        $this->logger->info($rejectionMessage);

        return false;
    }

    /** @return int number of requests in the current window including this one */
    private function countRequest(Connection $connection, string $bucketKey, float $now): int
    {
        $nowUtc = self::utc($now);
        $connection->executeStatement(self::ENSURE_ROW, [$bucketKey, $nowUtc, $nowUtc]);
        $row = $connection->fetchAssociative(
            'SELECT window_start, `count` FROM ai_chat_rate_limit WHERE bucket_key = ? FOR UPDATE',
            [$bucketKey]
        );
        if (!\is_array($row) || !\is_string($row['window_start']) || !is_numeric($row['count'])) {
            throw new \RuntimeException('Rate limit row vanished after insert.');
        }

        $windowStart = $row['window_start'];
        $count = (int) $row['count'] + 1;
        if ($now - self::timestamp($windowStart) >= self::WINDOW_SECONDS) {
            $windowStart = $nowUtc;
            $count = 1;
        }
        $connection->executeStatement(
            'UPDATE ai_chat_rate_limit SET window_start = ?, `count` = ?, updated_at = ? WHERE bucket_key = ?',
            [$windowStart, $count, $nowUtc, $bucketKey]
        );

        return $count;
    }

    private static function utc(float $timestamp): string
    {
        $time = \DateTimeImmutable::createFromFormat('U.u', \sprintf('%.6F', $timestamp));
        if ($time === false) {
            throw new \RuntimeException('Clock returned an invalid timestamp.');
        }

        return $time->format('Y-m-d H:i:s.v');
    }

    private static function timestamp(string $utc): float
    {
        $time = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', $utc, new \DateTimeZone('UTC'))
            ?: \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));
        if ($time === false) {
            throw new \RuntimeException('Invalid window_start in ai_chat_rate_limit.');
        }

        return (float) $time->format('U.u');
    }
}
