<?php declare(strict_types=1);

namespace AiChat\Service\Index;

use AiChat\Service\Embedding\EmbeddingClientInterface;
use AiChat\Service\Embedding\EmbeddingConfig;
use AiChat\Service\Embedding\EmbeddingException;
use AiChat\Service\Settings\EmbeddingConfigProvider;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Indexes an uploaded Markdown or text file like a CMS page: extract → chunk →
 * embed → store. source_key is the sha256 of the file (source_type upload); an
 * upload is unique per sales channel, language and file name, so adding a file
 * with a known name replaces the previous document. The file is copied to
 * files/aichat/<sha256>.<ext> below the project root. Rows and file copy are
 * written in one transaction, after the embeddings have been fetched, so a
 * failure leaves neither rows nor a copied file.
 */
final readonly class DocumentIngestor
{
    public const STORAGE_DIR = 'files/aichat';

    /** @var array<string, string> allowed extension => mime type */
    public const MIME_TYPES = ['md' => 'text/markdown', 'txt' => 'text/plain'];

    public function __construct(
        private MarkdownTextExtractor $extractor,
        private Chunker $chunker,
        private EmbeddingClientInterface $embeddingClient,
        private EmbeddingConfigProvider $configProvider,
        private DocumentWriter $documents,
        private Connection $connection,
        private string $projectDir,
    ) {
    }

    /**
     * @throws \InvalidArgumentException invalid file (missing, extension, encoding, no text)
     * @throws \DomainException          no embedding endpoint configured for the sales channel
     * @throws \RuntimeException         embedding request or storage failed (message without API key)
     */
    public function ingest(string $path, string $salesChannelId, string $languageId): IngestedDocument
    {
        $extension = self::extension($path);
        $raw = self::read($path);
        $hash = hash('sha256', $raw);
        $content = $this->content(pathinfo($path, \PATHINFO_FILENAME), $raw, $extension, $hash);

        $config = $this->configProvider->forSalesChannel($salesChannelId);
        $vectors = $this->embed($content->texts(), $config);

        $scope = new DocumentScope($salesChannelId, $languageId, $hash, DocumentScope::SOURCE_UPLOAD);
        $storagePath = self::STORAGE_DIR . '/' . $hash . '.' . $extension;
        /** @var array{string, list<string>} $saved */
        $saved = $this->connection->transactional(function () use ($scope, $content, $vectors, $config, $path, $storagePath): array {
            $replacedPaths = $this->removeUploadWithSameFileName($scope, basename($path));
            $documentId = $this->documents->saveIndexed($scope, $content, $vectors, $config->model);
            $this->saveFileRow($scope, $documentId, $path, $storagePath);
            // Last step: a failing copy rolls the rows back.
            (new Filesystem())->copy($path, $this->projectDir . '/' . $storagePath, true);

            return [$documentId, $replacedPaths];
        });
        [$documentId, $replacedPaths] = $saved;
        // Only after the commit: a rollback must not lose the files of the replaced document.
        $this->removeUnreferencedFiles($replacedPaths);

        return new IngestedDocument($documentId, $content->title, \count($content->chunks), $storagePath);
    }

    /**
     * An upload is unique per sales channel, language and file name: a previous upload with the
     * same name but other content (other source_key) is deleted with chunks and file rows.
     *
     * @return list<string> storage paths of the deleted file rows
     */
    private function removeUploadWithSameFileName(DocumentScope $scope, string $fileName): array
    {
        $previous = $this->connection->fetchAllAssociative(
            'SELECT d.id, d.source_key, f.storage_path FROM ai_chat_document d
             INNER JOIN ai_chat_document_file f ON f.document_id = d.id
             WHERE d.sales_channel_id = ? AND d.language_id = ? AND d.source_type = ? AND f.file_name = ? AND d.source_key <> ?',
            [
                Uuid::fromHexToBytes($scope->salesChannelId),
                Uuid::fromHexToBytes($scope->languageId),
                DocumentScope::SOURCE_UPLOAD,
                mb_substr($fileName, 0, 255),
                $scope->sourceKey,
            ]
        );
        foreach ($previous as $row) {
            $this->connection->executeStatement('DELETE FROM ai_chat_document_file WHERE document_id = ?', [$row['id']]);
            $this->documents->delete(new DocumentScope($scope->salesChannelId, $scope->languageId, (string) $row['source_key'], DocumentScope::SOURCE_UPLOAD));
        }

        return array_values(array_unique(array_map(static fn (array $row): string => (string) $row['storage_path'], $previous)));
    }

    /** @param list<string> $storagePaths deleted only below STORAGE_DIR and when no file row points to them any more */
    private function removeUnreferencedFiles(array $storagePaths): void
    {
        foreach ($storagePaths as $storagePath) {
            if (!str_starts_with($storagePath, self::STORAGE_DIR . '/') || str_contains($storagePath, '..')) {
                continue;
            }
            $referenced = $this->connection->fetchOne('SELECT 1 FROM ai_chat_document_file WHERE storage_path = ? LIMIT 1', [$storagePath]);
            if ($referenced === false) {
                (new Filesystem())->remove($this->projectDir . '/' . $storagePath);
            }
        }
    }

    /**
     * Embeds the stored chunks of an uploaded document again with the current configuration of
     * the sales channel (e.g. after a model change); the original file is not needed.
     *
     * @throws \InvalidArgumentException no upload document with chunks for this id and sales channel
     * @throws \DomainException          no embedding endpoint configured for the sales channel
     * @throws \RuntimeException         embedding request failed (message without API key)
     */
    public function reembed(string $documentId, string $salesChannelId): void
    {
        $chunks = $this->storedChunks($documentId, $salesChannelId);
        $config = $this->configProvider->forSalesChannel($salesChannelId);
        $texts = array_map(static fn (Chunk $chunk): string => $chunk->content, $chunks);

        $this->documents->saveVectors($documentId, $chunks, $this->embed($texts, $config), $config->model);
    }

    /** @return list<Chunk> ordered by position, never empty */
    private function storedChunks(string $documentId, string $salesChannelId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.position, c.heading, c.content, c.token_estimate FROM ai_chat_chunk c
             INNER JOIN ai_chat_document d ON d.id = c.document_id
             WHERE d.id = ? AND d.sales_channel_id = ? AND d.source_type = ?
             ORDER BY c.position',
            [Uuid::fromHexToBytes($documentId), Uuid::fromHexToBytes($salesChannelId), DocumentScope::SOURCE_UPLOAD]
        );
        if ($rows === []) {
            throw new \InvalidArgumentException(\sprintf('Kein Upload-Dokument mit Chunks: %s', $documentId));
        }

        return array_map(static fn (array $row): Chunk => new Chunk(
            (string) $row['content'],
            (string) ($row['heading'] ?? ''),
            (int) $row['position'],
            (int) $row['token_estimate'],
        ), $rows);
    }

    private static function extension(string $path): string
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException(\sprintf('Datei nicht gefunden oder nicht lesbar: %s', $path));
        }
        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));
        if (!isset(self::MIME_TYPES[$extension])) {
            throw new \InvalidArgumentException(\sprintf(
                'Nicht unterstützte Dateiendung ".%s"; erlaubt: .%s',
                $extension,
                implode(', .', array_keys(self::MIME_TYPES))
            ));
        }

        return $extension;
    }

    private static function read(string $path): string
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \InvalidArgumentException(\sprintf('Datei konnte nicht gelesen werden: %s', $path));
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            throw new \InvalidArgumentException('Die Datei ist nicht UTF-8-kodiert.');
        }

        return $raw;
    }

    private function content(string $title, string $raw, string $extension, string $hash): DocumentContent
    {
        $sections = $extension === 'md' ? $this->extractor->extract($raw) : $this->extractor->plain($raw);
        $chunks = [];
        foreach ($sections as $section) {
            foreach ($this->chunker->chunk($section) as $chunk) {
                // Positions restart per section in the chunker; the document needs them unique.
                $chunks[] = new Chunk($chunk->content, $chunk->heading, \count($chunks), $chunk->tokenEstimate);
            }
        }
        if ($chunks === []) {
            throw new \InvalidArgumentException('Die Datei enthält keinen Text.');
        }

        return new DocumentContent($title, $chunks, $hash);
    }

    /**
     * @param list<string> $texts
     *
     * @return list<list<float>>
     */
    private function embed(array $texts, EmbeddingConfig $config): array
    {
        try {
            return $this->embeddingClient->embed($texts, $config);
        } catch (EmbeddingException $e) {
            $message = $config->apiKey === '' ? $e->getMessage() : str_replace($config->apiKey, '[redacted]', $e->getMessage());

            throw new \RuntimeException($message, 0, $e);
        }
    }

    private function saveFileRow(DocumentScope $scope, string $documentId, string $path, string $storagePath): void
    {
        $documentBytes = Uuid::fromHexToBytes($documentId);
        $this->connection->executeStatement('DELETE FROM ai_chat_document_file WHERE document_id = ?', [$documentBytes]);
        $this->connection->executeStatement(
            'INSERT INTO ai_chat_document_file
                (id, sales_channel_id, language_id, document_id, file_name, storage_path, mime, size, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))',
            [
                Uuid::randomBytes(),
                Uuid::fromHexToBytes($scope->salesChannelId),
                Uuid::fromHexToBytes($scope->languageId),
                $documentBytes,
                mb_substr(basename($path), 0, 255),
                $storagePath,
                self::MIME_TYPES[strtolower(pathinfo($path, \PATHINFO_EXTENSION))],
                (int) filesize($path),
            ]
        );
    }
}
