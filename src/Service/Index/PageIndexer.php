<?php declare(strict_types=1);

namespace AiChat\Service\Index;

use AiChat\Service\Embedding\EmbeddingClientInterface;
use AiChat\Service\Embedding\EmbeddingConfig;
use AiChat\Service\Settings\EmbeddingConfigProvider;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;

/**
 * Indexes the static text of one CMS page for every language of a sales channel:
 * extract → chunk → embed → store. Unchanged content is skipped; failures are
 * recorded on the document and never rethrown (the daily refresh retries).
 */
final readonly class PageIndexer
{
    public const MAX_ERROR_CHARS = 200;

    public function __construct(
        private EntityRepository $salesChannelRepository,
        private EntityRepository $cmsPageRepository,
        private CmsTextExtractor $extractor,
        private Chunker $chunker,
        private EmbeddingClientInterface $embeddingClient,
        private EmbeddingConfigProvider $configProvider,
        private DocumentWriter $documents,
        private LoggerInterface $logger,
    ) {
    }

    public function index(string $pageId, string $salesChannelId): void
    {
        $languageIds = $this->languageIds($salesChannelId);
        if ($languageIds === null) {
            $this->logger->info('AiChat: sales channel for page indexing not found or inactive', ['salesChannelId' => $salesChannelId]);

            return;
        }

        foreach ($languageIds as $languageId) {
            $this->indexLanguage(new DocumentScope($salesChannelId, $languageId, $pageId));
        }
    }

    private function indexLanguage(DocumentScope $scope): void
    {
        $page = $this->loadPage($scope->sourceKey, $scope->languageId);
        $content = $page === null ? null : $this->content($page);
        if ($content === null) {
            $this->documents->delete($scope);

            return;
        }

        $config = null;
        try {
            $config = $this->configProvider->forSalesChannel($scope->salesChannelId);
            if ($this->documents->touchIfUpToDate($scope, $content->contentHash, $config->model)) {
                return;
            }
            $vectors = $this->embeddingClient->embed($content->texts(), $config);
            $this->documents->saveIndexed($scope, $content, $vectors, $config->model);
        } catch (\Throwable $e) {
            $this->fail($scope, $content, $e, $config);
        }
    }

    /** @return list<string>|null language ids (hex); null when the sales channel does not exist or is inactive */
    private function languageIds(string $salesChannelId): ?array
    {
        $criteria = (new Criteria([$salesChannelId]))
            ->addFilter(new EqualsFilter('active', true))
            ->addAssociation('languages');
        $salesChannel = $this->salesChannelRepository->search($criteria, Context::createDefaultContext())->first();
        if (!$salesChannel instanceof SalesChannelEntity) {
            return null;
        }

        $languageIds = array_values($salesChannel->getLanguages()?->getIds() ?? []);

        return $languageIds === [] ? [Defaults::LANGUAGE_SYSTEM] : $languageIds;
    }

    private function loadPage(string $pageId, string $languageId): ?CmsPageEntity
    {
        $criteria = (new Criteria([$pageId]))->addAssociation('sections.blocks.slots');
        $page = $this->cmsPageRepository->search($criteria, self::languageContext($languageId))->first();

        return $page instanceof CmsPageEntity ? $page : null;
    }

    /**
     * Same constructor in 6.6 and 6.7: the language chain is the requested language
     * with the system language as fallback, like a storefront context.
     */
    private static function languageContext(string $languageId): Context
    {
        $chain = array_values(array_unique([$languageId, Defaults::LANGUAGE_SYSTEM]));

        return new Context(new SystemSource(), [], Defaults::CURRENCY, $chain);
    }

    /** Null when the page has no static text. */
    private function content(CmsPageEntity $page): ?DocumentContent
    {
        $chunks = [];
        foreach ($this->extractor->extract($page) as $section) {
            foreach ($this->chunker->chunk($section) as $chunk) {
                // Positions restart per section in the chunker; the document needs them unique.
                $chunks[] = new Chunk($chunk->content, $chunk->heading, \count($chunks), $chunk->tokenEstimate);
            }
        }
        if ($chunks === []) {
            return null;
        }

        $title = (string) ($page->getTranslation('name') ?? $page->getName() ?? '');

        return new DocumentContent($title, $chunks, self::contentHash($title, $chunks));
    }

    /** @param list<Chunk> $chunks */
    private static function contentHash(string $title, array $chunks): string
    {
        $context = hash_init('sha256');
        hash_update($context, $title);
        foreach ($chunks as $chunk) {
            hash_update($context, "\0" . $chunk->heading . "\0" . $chunk->content);
        }

        return hash_final($context);
    }

    private function fail(DocumentScope $scope, DocumentContent $content, \Throwable $e, ?EmbeddingConfig $config): void
    {
        $error = self::errorText($e, $config?->apiKey ?? '');
        $this->documents->markFailed($scope, $content, $error);
        $this->logger->warning('AiChat: indexing a CMS page failed', [
            'pageId' => $scope->sourceKey,
            'salesChannelId' => $scope->salesChannelId,
            'languageId' => $scope->languageId,
            'error' => $error,
        ]);
    }

    /** Short class name and message, key redacted, at most MAX_ERROR_CHARS characters. */
    private static function errorText(\Throwable $e, string $apiKey): string
    {
        $message = $apiKey === '' ? $e->getMessage() : str_replace($apiKey, '[redacted]', $e->getMessage());
        $class = substr(strrchr('\\' . $e::class, '\\') ?: $e::class, 1);
        $text = trim((string) preg_replace('/\s+/', ' ', $class . ': ' . $message));

        return mb_substr($text, 0, self::MAX_ERROR_CHARS);
    }
}
