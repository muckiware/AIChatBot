<?php declare(strict_types=1);

namespace AiChat\Service\Retrieval;

use Shopware\Core\System\SalesChannel\SalesChannelContext;

/** Finds the indexed content passages that answer a customer question. */
interface ContentRetrieverInterface
{
    /** @return list<ContentHit> best hits, ordered by score descending, at most $topK */
    public function retrieve(string $query, SalesChannelContext $context, int $topK, float $minScore): array;
}
