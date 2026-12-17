<?php declare(strict_types=1);

namespace AiChat\Service\Retrieval;

use AiChat\Service\Index\Chunk;

interface VectorStoreInterface
{
    /**
     * Replaces all chunks of a document in one transaction.
     *
     * @param list<Chunk> $chunks
     * @param list<list<float>> $vectors same order and count as $chunks
     */
    public function replaceDocument(string $documentId, array $chunks, array $vectors): void;

    /**
     * @param list<float> $queryVector
     *
     * @return list<VectorHit> ordered by score descending, at most $limit, only score >= $minScore
     */
    public function search(string $salesChannelId, string $languageId, array $queryVector, int $limit, float $minScore): array;
}
