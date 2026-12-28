<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Removes the chat log of an evaluation run: tool calls, messages and sessions (with their token
 * counters) of the given client session ids. Sessions are found by the SHA-256 hash of the id, as the
 * chat log stores them (ChatLogger). The content index is not touched.
 */
final readonly class EvalSessionCleaner
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param list<string> $clientSessionIds
     *
     * @return int number of removed sessions
     */
    public function remove(array $clientSessionIds): int
    {
        if ($clientSessionIds === []) {
            return 0;
        }
        $hashes = array_map(static fn (string $id): string => hash('sha256', $id), $clientSessionIds);
        $sessionIds = $this->connection->fetchFirstColumn(
            'SELECT id FROM ai_chat_session WHERE session_hash IN (:hashes)',
            ['hashes' => $hashes],
            ['hashes' => ArrayParameterType::STRING]
        );
        if ($sessionIds === []) {
            return 0;
        }

        $params = ['ids' => $sessionIds];
        $types = ['ids' => ArrayParameterType::BINARY];
        $this->connection->executeStatement('DELETE FROM ai_chat_tool_call WHERE session_id IN (:ids)', $params, $types);
        $this->connection->executeStatement('DELETE FROM ai_chat_message WHERE session_id IN (:ids)', $params, $types);

        return (int) $this->connection->executeStatement('DELETE FROM ai_chat_session WHERE id IN (:ids)', $params, $types);
    }
}
