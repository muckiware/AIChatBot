<?php declare(strict_types=1);

namespace AiChat\Service\Retrieval;

use AiChat\Service\Index\Chunk;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Stores chunk vectors as 32-bit float BLOBs in ai_chat_chunk and ranks them by
 * cosine similarity in PHP.
 */
final readonly class MySqlVectorStore implements VectorStoreInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function replaceDocument(string $documentId, array $chunks, array $vectors): void
    {
        if (\count($chunks) !== \count($vectors)) {
            throw new \InvalidArgumentException('Chunks and vectors must have the same count.');
        }
        $documentBytes = self::toBytes($documentId);

        $this->connection->transactional(function (Connection $connection) use ($documentBytes, $chunks, $vectors): void {
            $connection->executeStatement('DELETE FROM ai_chat_chunk WHERE document_id = ?', [$documentBytes]);
            foreach ($chunks as $index => $chunk) {
                $this->insertChunk($connection, $documentBytes, $chunk, $vectors[$index]);
            }
        });
    }

    public function search(string $salesChannelId, string $languageId, array $queryVector, int $limit, float $minScore): array
    {
        if ($limit < 1) {
            return [];
        }

        $hits = [];
        foreach ($this->fetchCandidates($salesChannelId, $languageId) as $row) {
            $hit = $this->score($row, $queryVector);
            if ($hit !== null && $hit->score >= $minScore) {
                $hits[] = $hit;
            }
        }

        usort($hits, static fn (VectorHit $a, VectorHit $b): int => $b->score <=> $a->score);

        return \array_slice($hits, 0, $limit);
    }

    /** @param list<float> $vector */
    private function insertChunk(Connection $connection, string $documentBytes, Chunk $chunk, array $vector): void
    {
        $connection->executeStatement(
            'INSERT INTO ai_chat_chunk (id, document_id, position, heading, content, token_estimate, vector, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW(3))',
            [
                self::toBytes(Uuid::randomHex()),
                $documentBytes,
                $chunk->position,
                $chunk->heading,
                $chunk->content,
                $chunk->tokenEstimate,
                pack('f*', ...$vector),
            ]
        );
    }

    /** @return list<array<string, mixed>> */
    private function fetchCandidates(string $salesChannelId, string $languageId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT d.id AS document_id, d.title, d.url, d.language_id, d.source_type, d.source_key,
                    c.id AS chunk_id, c.heading, c.content, c.vector
             FROM ai_chat_chunk c
             INNER JOIN ai_chat_document d ON d.id = c.document_id
             WHERE d.sales_channel_id = ? AND d.language_id = ? AND d.status = \'indexed\' AND c.vector IS NOT NULL',
            [self::toBytes($salesChannelId), self::toBytes($languageId)]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param list<float> $queryVector
     */
    private function score(array $row, array $queryVector): ?VectorHit
    {
        $vector = self::unpackVector((string) $row['vector']);
        if ($vector === null || \count($vector) !== \count($queryVector)) {
            return null;
        }

        return new VectorHit(
            bin2hex((string) $row['chunk_id']),
            bin2hex((string) $row['document_id']),
            (string) $row['title'],
            (string) ($row['url'] ?? ''),
            (string) ($row['heading'] ?? ''),
            (string) $row['content'],
            Cosine::similarity($vector, $queryVector),
            bin2hex((string) $row['language_id']),
            (string) $row['source_type'],
            (string) $row['source_key'],
        );
    }

    /** @return list<float>|null */
    private static function unpackVector(string $blob): ?array
    {
        if ($blob === '') {
            return null;
        }
        $values = unpack('f*', $blob);
        if ($values === false) {
            return null;
        }

        return array_values(array_map(static fn (mixed $value): float => (float) $value, $values));
    }

    private static function toBytes(string $hexId): string
    {
        $bytes = \strlen($hexId) === 32 && ctype_xdigit($hexId) ? hex2bin($hexId) : false;
        if ($bytes === false) {
            throw new \InvalidArgumentException('Expected a 32 character hex id.');
        }

        return $bytes;
    }
}
