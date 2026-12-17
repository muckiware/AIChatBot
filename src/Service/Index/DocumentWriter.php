<?php declare(strict_types=1);

namespace AiChat\Service\Index;

use AiChat\Service\Retrieval\VectorStoreInterface;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

/** Reads and writes ai_chat_document rows; chunks go through the vector store. */
final readonly class DocumentWriter
{
    public const STATUS_INDEXED = 'indexed';
    public const STATUS_FAILED = 'failed';

    private const UPSERT = 'INSERT INTO ai_chat_document
            (id, sales_channel_id, language_id, source_type, source_key, title, url, content_hash,
             embedding_model, embedding_dims, status, error, indexed_at, created_at, updated_at)
        VALUES (:id, :salesChannelId, :languageId, :sourceType, :sourceKey, :title, NULL, :contentHash,
                :model, :dims, :status, :error, IF(:indexed = 1, NOW(3), NULL), NOW(3), NOW(3))
        ON DUPLICATE KEY UPDATE title = VALUES(title), content_hash = VALUES(content_hash),
            embedding_model = COALESCE(VALUES(embedding_model), embedding_model),
            embedding_dims = COALESCE(VALUES(embedding_dims), embedding_dims),
            status = VALUES(status), error = VALUES(error),
            indexed_at = COALESCE(VALUES(indexed_at), indexed_at), updated_at = NOW(3)';

    public function __construct(
        private Connection $connection,
        private VectorStoreInterface $vectorStore,
    ) {
    }

    /**
     * True when the stored document is indexed with this hash and model; then only updated_at is touched.
     */
    public function touchIfUpToDate(DocumentScope $scope, string $contentHash, string $model): bool
    {
        $affected = $this->connection->executeStatement(
            'UPDATE ai_chat_document SET updated_at = NOW(3)
             WHERE sales_channel_id = ? AND language_id = ? AND source_type = ? AND source_key = ?
               AND content_hash = ? AND embedding_model = ? AND status = ?',
            [...$this->scopeParams($scope), $contentHash, $model, self::STATUS_INDEXED]
        );

        return $affected > 0;
    }

    /**
     * Upserts the document as indexed and replaces its chunks in one transaction.
     *
     * @param list<list<float>> $vectors same order as $content->chunks
     *
     * @return string id of the document (hex)
     */
    public function saveIndexed(DocumentScope $scope, DocumentContent $content, array $vectors, string $model): string
    {
        return $this->connection->transactional(function () use ($scope, $content, $vectors, $model): string {
            $this->upsert($scope, $content, [
                'model' => $model,
                'dims' => \count($vectors[0] ?? []),
                'status' => self::STATUS_INDEXED,
                'error' => null,
                'indexed' => 1,
            ]);
            $documentId = $this->findId($scope);
            $this->vectorStore->replaceDocument($documentId, $content->chunks, $vectors);

            return $documentId;
        });
    }

    /**
     * Replaces the chunks of an existing document with new vectors and marks it indexed with
     * the given model, in one transaction; title, source and content hash stay unchanged.
     *
     * @param list<Chunk>       $chunks
     * @param list<list<float>> $vectors same order as $chunks
     */
    public function saveVectors(string $documentId, array $chunks, array $vectors, string $model): void
    {
        $this->connection->transactional(function (Connection $connection) use ($documentId, $chunks, $vectors, $model): void {
            $this->vectorStore->replaceDocument($documentId, $chunks, $vectors);
            $connection->executeStatement(
                'UPDATE ai_chat_document SET status = ?, error = NULL, embedding_model = ?, embedding_dims = ?,
                    indexed_at = NOW(3), updated_at = NOW(3)
                 WHERE id = ?',
                [self::STATUS_INDEXED, $model, \count($vectors[0] ?? []), Uuid::fromHexToBytes($documentId)]
            );
        });
    }

    /** Marks the document as failed; existing chunks stay but are not searched (status filter). */
    public function markFailed(DocumentScope $scope, DocumentContent $content, string $error): void
    {
        $this->upsert($scope, $content, [
            'model' => null,
            'dims' => null,
            'status' => self::STATUS_FAILED,
            'error' => $error,
            'indexed' => 0,
        ]);
    }

    /** Removes the document of this scope together with its chunks (orphan or empty page). */
    public function delete(DocumentScope $scope): void
    {
        $this->connection->transactional(function (Connection $connection) use ($scope): void {
            $connection->executeStatement(
                'DELETE c FROM ai_chat_chunk c INNER JOIN ai_chat_document d ON d.id = c.document_id
                 WHERE d.sales_channel_id = ? AND d.language_id = ? AND d.source_type = ? AND d.source_key = ?',
                $this->scopeParams($scope)
            );
            $connection->executeStatement(
                'DELETE FROM ai_chat_document
                 WHERE sales_channel_id = ? AND language_id = ? AND source_type = ? AND source_key = ?',
                $this->scopeParams($scope)
            );
        });
    }

    /** @param array{model: ?string, dims: ?int, status: string, error: ?string, indexed: int} $state */
    private function upsert(DocumentScope $scope, DocumentContent $content, array $state): void
    {
        [$salesChannelId, $languageId, $sourceType, $sourceKey] = $this->scopeParams($scope);
        $this->connection->executeStatement(self::UPSERT, [
            'id' => Uuid::fromHexToBytes(Uuid::randomHex()),
            'salesChannelId' => $salesChannelId,
            'languageId' => $languageId,
            'sourceType' => $sourceType,
            'sourceKey' => $sourceKey,
            'title' => mb_substr($content->title, 0, 255),
            'contentHash' => $content->contentHash,
            ...$state,
        ]);
    }

    private function findId(DocumentScope $scope): string
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM ai_chat_document
             WHERE sales_channel_id = ? AND language_id = ? AND source_type = ? AND source_key = ?',
            $this->scopeParams($scope)
        );
        if (!\is_string($id)) {
            throw new \RuntimeException('Document row vanished after upsert.');
        }

        return bin2hex($id);
    }

    /** @return array{string, string, string, string} */
    private function scopeParams(DocumentScope $scope): array
    {
        return [
            Uuid::fromHexToBytes($scope->salesChannelId),
            Uuid::fromHexToBytes($scope->languageId),
            $scope->sourceType,
            $scope->sourceKey,
        ];
    }
}
