<?php declare(strict_types=1);

namespace AiChat\ScheduledTask;

use AiChat\Message\IndexPageMessage;
use AiChat\Service\Index\DocumentIngestor;
use AiChat\Service\Index\DocumentScope;
use AiChat\Service\Settings\EmbeddingConfigProvider;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Daily index refresh: removes documents of deleted sales channels and documents whose CMS
 * page no longer exists, then per active
 * sales channel with a configured endpoint marks documents (CMS pages and uploads) of another
 * embedding model as stale, queues every stale or failed page once and re-embeds stale uploads
 * from their stored chunks. Each run is logged in ai_chat_index_run.
 * A failing document or sales channel is logged and skipped, the run continues.
 */
final class IndexRefreshTaskHandler extends ScheduledTaskHandler
{
    private const SOURCE_TYPE = DocumentScope::SOURCE_CMS_PAGE;

    private const SOURCE_TYPE_UPLOAD = DocumentScope::SOURCE_UPLOAD;

    private const STATUS_STALE = 'stale';

    public function __construct(
        EntityRepository $scheduledTaskRepository,
        private readonly LoggerInterface $logger,
        private readonly EntityRepository $salesChannelRepository,
        private readonly EntityRepository $cmsPageRepository,
        private readonly EmbeddingConfigProvider $configProvider,
        private readonly Connection $connection,
        private readonly MessageBusInterface $messageBus,
        private readonly DocumentIngestor $ingestor,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $startedAt = self::storageTimestamp();
        $this->removeDocumentsOfDeletedSalesChannels();
        $this->removeOrphans();

        $processed = 0;
        $failed = 0;
        foreach ($this->activeSalesChannelIds() as $salesChannelId) {
            $model = $this->configuredModel($salesChannelId);
            if ($model === null) {
                continue;
            }
            try {
                $this->markOtherModelsStale($salesChannelId, $model);
                $processed += $this->queueStaleAndFailed($salesChannelId);
                [$reembedded, $notReembedded] = $this->reembedStaleUploads($salesChannelId);
                $processed += $reembedded;
                $failed += $notReembedded;
            } catch (\Throwable $e) {
                $this->logger->warning('AiChat: index refresh of a sales channel failed', [
                    'salesChannelId' => $salesChannelId,
                    'error' => $e::class,
                ]);
            }
        }

        $this->logRun($startedAt, $processed, $failed);
    }

    /**
     * Uploaded documents have no page to queue: their stored chunks are embedded again right
     * away. A failing document stays stale (retried by the next run) and is counted as failed.
     *
     * @return array{int, int} re-embedded and failed documents
     */
    private function reembedStaleUploads(string $salesChannelId): array
    {
        $documentIds = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM ai_chat_document WHERE sales_channel_id = ? AND source_type = ? AND status = ?',
            [Uuid::fromHexToBytes($salesChannelId), self::SOURCE_TYPE_UPLOAD, self::STATUS_STALE]
        );

        $reembedded = 0;
        $failed = 0;
        foreach ($documentIds as $documentId) {
            try {
                $this->ingestor->reembed((string) $documentId, $salesChannelId);
                ++$reembedded;
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger->warning('AiChat: re-embedding an uploaded document failed', [
                    'documentId' => $documentId,
                    'salesChannelId' => $salesChannelId,
                    'error' => $e::class,
                ]);
            }
        }

        return [$reembedded, $failed];
    }

    /** @return list<string> */
    private function activeSalesChannelIds(): array
    {
        $criteria = (new Criteria())->addFilter(new EqualsFilter('active', true));
        $ids = $this->salesChannelRepository->searchIds($criteria, Context::createDefaultContext())->getIds();

        return array_values(array_filter($ids, '\is_string'));
    }

    /** Null (sales channel is skipped) when no embedding endpoint is configured. */
    private function configuredModel(string $salesChannelId): ?string
    {
        try {
            return $this->configProvider->forSalesChannel($salesChannelId)->model;
        } catch (\DomainException) {
            $this->logger->info('AiChat: index refresh skipped, no embedding endpoint', ['salesChannelId' => $salesChannelId]);

            return null;
        }
    }

    private function markOtherModelsStale(string $salesChannelId, string $model): void
    {
        $this->connection->executeStatement(
            'UPDATE ai_chat_document SET status = :stale, updated_at = NOW(3)
             WHERE sales_channel_id = :salesChannelId AND source_type IN (:sourceTypes)
               AND status IN (:statuses) AND embedding_model <> :model',
            [
                'stale' => self::STATUS_STALE,
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'sourceTypes' => [self::SOURCE_TYPE, self::SOURCE_TYPE_UPLOAD],
                'statuses' => ['indexed', 'failed'],
                'model' => $model,
            ],
            ['sourceTypes' => ArrayParameterType::STRING, 'statuses' => ArrayParameterType::STRING]
        );
    }

    /** @return int number of queued pages (one message per page and sales channel) */
    private function queueStaleAndFailed(string $salesChannelId): int
    {
        $pageIds = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT source_key FROM ai_chat_document
             WHERE sales_channel_id = :salesChannelId AND source_type = :sourceType AND status IN (:statuses)',
            [
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'sourceType' => self::SOURCE_TYPE,
                'statuses' => [self::STATUS_STALE, 'failed'],
            ],
            ['statuses' => ArrayParameterType::STRING]
        );

        $queued = 0;
        foreach ($pageIds as $pageId) {
            try {
                $this->messageBus->dispatch(new IndexPageMessage((string) $pageId, $salesChannelId));
                ++$queued;
            } catch (\Throwable $e) {
                $this->logger->warning('AiChat: queueing a page for re-indexing failed', [
                    'pageId' => $pageId,
                    'salesChannelId' => $salesChannelId,
                    'error' => $e::class,
                ]);
            }
        }

        return $queued;
    }

    /** Deletes all documents (every source_type, with chunks) of sales channels that no longer exist; inactive ones stay. */
    private function removeDocumentsOfDeletedSalesChannels(): void
    {
        $salesChannelIds = array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(sales_channel_id)) FROM ai_chat_document'
        ));
        if ($salesChannelIds === []) {
            return;
        }
        // 6.6 types getIds() as list<string>|list<array<string, string>> (mapping tables); sales_channel ids are strings.
        $existing = array_filter(
            $this->salesChannelRepository->searchIds(new Criteria($salesChannelIds), Context::createDefaultContext())->getIds(),
            \is_string(...),
        );

        foreach (array_diff($salesChannelIds, $existing) as $salesChannelId) {
            try {
                $this->deleteSalesChannelDocuments($salesChannelId);
            } catch (\Throwable $e) {
                $this->logger->warning('AiChat: removing documents of a deleted sales channel failed', [
                    'salesChannelId' => $salesChannelId,
                    'error' => $e::class,
                ]);
            }
        }
    }

    private function deleteSalesChannelDocuments(string $salesChannelId): void
    {
        $salesChannel = Uuid::fromHexToBytes($salesChannelId);
        $this->connection->transactional(function (Connection $connection) use ($salesChannel): void {
            $connection->executeStatement(
                'DELETE c FROM ai_chat_chunk c INNER JOIN ai_chat_document d ON d.id = c.document_id
                 WHERE d.sales_channel_id = ?',
                [$salesChannel]
            );
            $connection->executeStatement('DELETE FROM ai_chat_document WHERE sales_channel_id = ?', [$salesChannel]);
        });
    }

    /** Deletes documents (with chunks) whose source_key is not an existing CMS page, in all sales channels. */
    private function removeOrphans(): void
    {
        $sourceKeys = array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT source_key FROM ai_chat_document WHERE source_type = ?',
            [self::SOURCE_TYPE]
        ));
        if ($sourceKeys === []) {
            return;
        }

        foreach (array_diff($sourceKeys, $this->existingPageIds($sourceKeys)) as $orphanKey) {
            try {
                $this->deleteDocuments($orphanKey);
            } catch (\Throwable $e) {
                $this->logger->warning('AiChat: removing an orphaned document failed', [
                    'pageId' => $orphanKey,
                    'error' => $e::class,
                ]);
            }
        }
    }

    /**
     * @param list<string> $sourceKeys
     *
     * @return list<string> the keys that are ids of existing CMS pages (one DAL query)
     */
    private function existingPageIds(array $sourceKeys): array
    {
        $candidates = array_values(array_filter($sourceKeys, static fn (string $key): bool => Uuid::isValid($key)));
        if ($candidates === []) {
            return [];
        }
        $ids = $this->cmsPageRepository->searchIds(new Criteria($candidates), Context::createDefaultContext())->getIds();

        return array_values(array_filter($ids, '\is_string'));
    }

    private function deleteDocuments(string $sourceKey): void
    {
        $this->connection->transactional(function (Connection $connection) use ($sourceKey): void {
            $connection->executeStatement(
                'DELETE c FROM ai_chat_chunk c INNER JOIN ai_chat_document d ON d.id = c.document_id
                 WHERE d.source_type = ? AND d.source_key = ?',
                [self::SOURCE_TYPE, $sourceKey]
            );
            $connection->executeStatement(
                'DELETE FROM ai_chat_document WHERE source_type = ? AND source_key = ?',
                [self::SOURCE_TYPE, $sourceKey]
            );
        });
    }

    private function logRun(string $startedAt, int $processed, int $failed): void
    {
        $finishedAt = self::storageTimestamp();
        $this->connection->insert('ai_chat_index_run', [
            'id' => Uuid::randomBytes(),
            'trigger_type' => 'scheduled',
            'started_at' => $startedAt,
            'finished_at' => $finishedAt,
            'processed' => $processed,
            'failed' => $failed,
            'created_at' => $finishedAt,
            'updated_at' => $finishedAt,
        ]);
    }

    /** Not now(): ScheduledTaskHandler uses ClockAwareTrait::now() in 6.7. */
    private static function storageTimestamp(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
