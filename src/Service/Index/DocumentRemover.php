<?php declare(strict_types=1);

namespace AiChat\Service\Index;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Removes uploaded documents (source_type upload, written by DocumentIngestor) of one sales channel:
 * document rows, chunks and file rows in one transaction, then the file copies below
 * files/aichat that no file row references any more. A 64-character hex value is the file hash
 * (source_key, every language of that file); anything else is the title, which must name one file.
 */
final readonly class DocumentRemover
{
    public function __construct(
        private DocumentWriter $documents,
        private Connection $connection,
        private string $projectDir,
    ) {
    }

    /**
     * @throws \InvalidArgumentException no upload with this hash or title, or a title of several files
     *
     * @return list<array{title: string, sourceKey: string, languageId: string}> removed documents
     */
    public function remove(string $salesChannelId, string $hashOrTitle): array
    {
        $documents = $this->find($salesChannelId, trim($hashOrTitle));
        if ($documents === []) {
            throw new \InvalidArgumentException(\sprintf('Kein hochgeladenes Dokument mit diesem Hash oder Titel im Sales Channel %s.', $salesChannelId));
        }
        $sourceKeys = array_values(array_unique(array_column($documents, 'sourceKey')));
        if (\count($sourceKeys) > 1) {
            throw new \InvalidArgumentException(\sprintf('Der Titel ist mehrdeutig; bitte den Datei-Hash angeben: %s', implode(', ', $sourceKeys)));
        }

        /** @var list<string> $storagePaths */
        $storagePaths = $this->connection->transactional(fn (): array => $this->deleteRows($salesChannelId, $documents));
        // Only after the commit: a rollback must not lose files.
        $this->removeUnreferencedFiles($storagePaths);

        return $documents;
    }

    /** @return list<array{title: string, sourceKey: string, languageId: string}> */
    private function find(string $salesChannelId, string $hashOrTitle): array
    {
        $isHash = preg_match('/^[0-9a-f]{64}$/i', $hashOrTitle) === 1;
        $rows = $this->connection->fetchAllAssociative(
            'SELECT title, source_key, LOWER(HEX(language_id)) AS language_id FROM ai_chat_document
             WHERE sales_channel_id = ? AND source_type = ? AND ' . ($isHash ? 'source_key = ?' : 'title = ?') . '
             ORDER BY source_key, language_id',
            [Uuid::fromHexToBytes($salesChannelId), DocumentScope::SOURCE_UPLOAD, $isHash ? strtolower($hashOrTitle) : $hashOrTitle]
        );

        return array_map(static fn (array $row): array => [
            'title' => (string) $row['title'],
            'sourceKey' => (string) $row['source_key'],
            'languageId' => (string) $row['language_id'],
        ], $rows);
    }

    /**
     * @param list<array{title: string, sourceKey: string, languageId: string}> $documents
     *
     * @return list<string> storage paths of the deleted file rows
     */
    private function deleteRows(string $salesChannelId, array $documents): array
    {
        $paths = [];
        foreach ($documents as $document) {
            $scope = new DocumentScope($salesChannelId, $document['languageId'], $document['sourceKey'], DocumentScope::SOURCE_UPLOAD);
            $where = 'FROM ai_chat_document_file f INNER JOIN ai_chat_document d ON d.id = f.document_id
                WHERE d.sales_channel_id = ? AND d.language_id = ? AND d.source_type = ? AND d.source_key = ?';
            $params = [Uuid::fromHexToBytes($salesChannelId), Uuid::fromHexToBytes($document['languageId']), DocumentScope::SOURCE_UPLOAD, $document['sourceKey']];
            array_push($paths, ...array_map('strval', $this->connection->fetchFirstColumn('SELECT f.storage_path ' . $where, $params)));
            $this->connection->executeStatement('DELETE f ' . $where, $params);
            $this->documents->delete($scope);
        }

        return array_values(array_unique($paths));
    }

    /** @param list<string> $storagePaths deleted only below STORAGE_DIR and when no file row points to them any more */
    private function removeUnreferencedFiles(array $storagePaths): void
    {
        foreach ($storagePaths as $storagePath) {
            if (!str_starts_with($storagePath, DocumentIngestor::STORAGE_DIR . '/') || str_contains($storagePath, '..')) {
                continue;
            }
            $referenced = $this->connection->fetchOne('SELECT 1 FROM ai_chat_document_file WHERE storage_path = ? LIMIT 1', [$storagePath]);
            if ($referenced === false) {
                (new Filesystem())->remove($this->projectDir . '/' . $storagePath);
            }
        }
    }
}
