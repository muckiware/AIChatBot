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
 * embed → store. The document is keyed by the sha256 of the file (source_type
 * upload); the file is copied to files/aichat/<sha256>.<ext> below the project
 * root. Rows and file copy are written in one transaction, after the embeddings
 * have been fetched, so a failure leaves neither rows nor a copied file.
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
        $vectors = $this->embed($content, $config);

        $scope = new DocumentScope($salesChannelId, $languageId, $hash, DocumentScope::SOURCE_UPLOAD);
        $storagePath = self::STORAGE_DIR . '/' . $hash . '.' . $extension;
        $documentId = $this->connection->transactional(function () use ($scope, $content, $vectors, $config, $path, $storagePath): string {
            $documentId = $this->documents->saveIndexed($scope, $content, $vectors, $config->model);
            $this->saveFileRow($scope, $documentId, $path, $storagePath);
            // Last step: a failing copy rolls the rows back.
            (new Filesystem())->copy($path, $this->projectDir . '/' . $storagePath, true);

            return $documentId;
        });

        return new IngestedDocument($documentId, $content->title, \count($content->chunks), $storagePath);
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

    /** @return list<list<float>> */
    private function embed(DocumentContent $content, EmbeddingConfig $config): array
    {
        try {
            return $this->embeddingClient->embed($content->texts(), $config);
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
