<?php declare(strict_types=1);

namespace AiChat\Service\Logging;

use AiChat\Service\Agent\AgentClockInterface;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Writes dialogue turns into ai_chat_session, ai_chat_message and ai_chat_tool_call.
 *
 * The widget session is recognised by the SHA-256 hash of its id; the id itself is never stored.
 * Message contents and tool arguments are only stored when AiChatPlugin.config.logMessages is enabled
 * for the sales channel of the session (acceptance criterion A7); role, tool name, result count,
 * duration and status are always stored. logMessage() returns the id of the message row, which
 * logToolCall() takes as message id; recentTurns() reads the stored contents back for the next turn.
 * Nothing is written to a PSR logger. Times are UTC.
 */
final readonly class ChatLogger
{
    public const LOG_MESSAGES_KEY = 'AiChatPlugin.config.logMessages';

    public const MAX_CONTENT_LENGTH = 2000;

    private const UPSERT_SESSION = 'INSERT INTO ai_chat_session
            (id, sales_channel_id, session_hash, locale, prompt_tokens, completion_tokens,
             started_at, last_activity_at, created_at, updated_at)
        VALUES (:id, :salesChannelId, :hash, :locale, 0, 0, :now, :now, :now, :now)
        ON DUPLICATE KEY UPDATE last_activity_at = VALUES(last_activity_at),
            locale = COALESCE(VALUES(locale), locale), updated_at = VALUES(updated_at)';

    public function __construct(
        private Connection $connection,
        private SystemConfigService $systemConfig,
        private AgentClockInterface $clock,
    ) {
    }

    /** Opens the session of a turn or refreshes it; returns the hex id of the row in ai_chat_session. */
    public function startSession(string $salesChannelId, string $clientSessionId, ?string $locale): string
    {
        $hash = hash('sha256', $clientSessionId);
        $this->connection->executeStatement(self::UPSERT_SESSION, [
            'id' => Uuid::randomBytes(),
            'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
            'hash' => $hash,
            'locale' => $locale === null ? null : mb_substr($locale, 0, 10),
            'now' => $this->now(),
        ]);

        $id = $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM ai_chat_session WHERE session_hash = ?', [$hash]);
        if (!\is_string($id)) {
            throw new \RuntimeException('Session row vanished after upsert.');
        }

        return $id;
    }

    /** Stores one message of the turn; returns the hex id of the row in ai_chat_message (for logToolCall). */
    public function logMessage(string $sessionId, string $role, ?string $content, ?string $toolName): string
    {
        $id = Uuid::randomHex();
        $storeContent = $content !== null && $this->contentAllowed($sessionId);
        $this->connection->insert('ai_chat_message', [
            'id' => Uuid::fromHexToBytes($id),
            'session_id' => Uuid::fromHexToBytes($sessionId),
            'role' => mb_substr($role, 0, 16),
            'content' => $storeContent ? mb_substr($content, 0, self::MAX_CONTENT_LENGTH) : null,
            'tool_name' => $toolName === null ? null : mb_substr($toolName, 0, 64),
            'created_at' => $this->now(),
        ]);

        return $id;
    }

    /**
     * Last messages of customer and assistant with stored content (only with logMessages), oldest first;
     * input for the earlier turns of the agent. Within the same millisecond the question comes before
     * the answer.
     *
     * @return list<array{role: 'user'|'assistant', text: string}>
     */
    public function recentTurns(string $sessionId, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT role, content FROM ai_chat_message
             WHERE session_id = ? AND role IN (\'user\', \'assistant\') AND content IS NOT NULL AND TRIM(content) <> \'\'
             ORDER BY created_at DESC, role = \'assistant\' DESC LIMIT ' . $limit,
            [Uuid::fromHexToBytes($sessionId)]
        );

        $turns = [];
        foreach (array_reverse($rows) as $row) {
            $role = $row['role'] === 'assistant' ? 'assistant' : 'user';
            $turns[] = ['role' => $role, 'text' => (string) $row['content']];
        }

        return $turns;
    }

    /** @param array<array-key, mixed>|null $arguments */
    public function logToolCall(string $sessionId, ?string $messageId, string $tool, ?array $arguments, ?int $resultCount, int $durationMs, string $status): void
    {
        $storeArguments = $arguments !== null && $this->contentAllowed($sessionId);
        $this->connection->insert('ai_chat_tool_call', [
            'id' => Uuid::randomBytes(),
            'session_id' => Uuid::fromHexToBytes($sessionId),
            'message_id' => $messageId === null ? null : Uuid::fromHexToBytes($messageId),
            'tool' => mb_substr($tool, 0, 64),
            'arguments' => $storeArguments ? json_encode($arguments, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE) : null,
            'result_count' => $resultCount,
            'duration_ms' => max(0, $durationMs),
            'status' => mb_substr($status, 0, 16),
            'created_at' => $this->now(),
        ]);
    }

    public function addUsage(string $sessionId, int $promptTokens, int $completionTokens): void
    {
        $this->connection->executeStatement(
            'UPDATE ai_chat_session
             SET prompt_tokens = prompt_tokens + ?, completion_tokens = completion_tokens + ?, updated_at = ?
             WHERE id = ?',
            [max(0, $promptTokens), max(0, $completionTokens), $this->now(), Uuid::fromHexToBytes($sessionId)]
        );
    }

    /** Reads logMessages for the sales channel of the session; an unknown session stores no content. */
    private function contentAllowed(string $sessionId): bool
    {
        $salesChannelId = $this->connection->fetchOne(
            'SELECT LOWER(HEX(sales_channel_id)) FROM ai_chat_session WHERE id = ?',
            [Uuid::fromHexToBytes($sessionId)]
        );

        return \is_string($salesChannelId) && $this->systemConfig->getBool(self::LOG_MESSAGES_KEY, $salesChannelId);
    }

    private function now(): string
    {
        return UtcTime::format($this->clock->now());
    }
}
