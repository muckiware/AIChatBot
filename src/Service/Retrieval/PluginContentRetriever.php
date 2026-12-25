<?php declare(strict_types=1);

namespace AiChat\Service\Retrieval;

use AiChat\Service\Settings\ContentSearchSettingsProvider;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Content search over the plugin's own index with language fallback (D7): first the customer language
 * (context language); without a hit (score >= minScore) all configured fallback languages except the
 * customer language, merged by score and marked as fallback. Fallback scores are not lowered.
 */
final class PluginContentRetriever implements ContentRetrieverInterface
{
    public function __construct(
        private readonly QueryEmbedder $queryEmbedder,
        private readonly VectorStoreInterface $vectorStore,
        private readonly ContentSearchSettingsProvider $settingsProvider,
        private readonly ContentHitFactory $hitFactory,
    ) {
    }

    public function retrieve(string $query, SalesChannelContext $context, int $topK, float $minScore): array
    {
        $vector = $this->queryEmbedder->embed($query, $context->getSalesChannelId());

        $hits = $this->vectorStore->search($context->getSalesChannelId(), $context->getLanguageId(), $vector, $topK, $minScore);
        if ($hits !== []) {
            return $this->hitFactory->create($hits, false, $context);
        }

        return $this->hitFactory->create($this->fallbackHits($vector, $context, $topK, $minScore), true, $context);
    }

    /**
     * @param list<float> $vector
     *
     * @return list<VectorHit> hits of all fallback languages, ordered by score descending, at most $topK
     */
    private function fallbackHits(array $vector, SalesChannelContext $context, int $topK, float $minScore): array
    {
        $salesChannelId = $context->getSalesChannelId();
        $hits = [];
        foreach ($this->settingsProvider->forSalesChannel($salesChannelId)->fallbackLanguageIds as $languageId) {
            if ($languageId === $context->getLanguageId()) {
                continue;
            }
            array_push($hits, ...$this->vectorStore->search($salesChannelId, $languageId, $vector, $topK, $minScore));
        }

        usort($hits, static fn (VectorHit $a, VectorHit $b): int => $b->score <=> $a->score);

        return \array_slice($hits, 0, max(0, $topK));
    }
}
