<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\EntityScoreQueryBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchPattern;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchTerm;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Term\SearchTermInterpreter;

/**
 * Requires every word of a multi-word term (at most the first four) on top of Criteria::setTerm(),
 * which OR-combines the words. A word matches like the DAL term search with that word alone: a
 * ContainsFilter on each search-ranked product field the core score query builder uses. Words are
 * the tokens of the core term interpreter. Leaves the shop's search configuration untouched.
 */
final class ProductTermWordsFilter
{
    public const MAX_WORDS = 4;

    public function __construct(
        private readonly SearchTermInterpreter $interpreter,
        private readonly EntityScoreQueryBuilder $scoreQueryBuilder,
        private readonly ProductDefinition $productDefinition,
    ) {
    }

    /**
     * Null for a term with fewer than two words (the plain term search applies unchanged).
     */
    public function build(string $term, Context $context): ?AndFilter
    {
        $words = $this->words($term);
        if (\count($words) < 2) {
            return null;
        }

        return new AndFilter(array_map(fn (string $word): OrFilter => $this->wordFilter($word, $context), $words));
    }

    /**
     * @return list<string>
     */
    public function words(string $term): array
    {
        $words = array_map(
            static fn (SearchTerm $part): string => $part->getTerm(),
            $this->interpreter->interpret($term)->getTerms()
        );

        return \array_slice(array_values(array_unique($words)), 0, self::MAX_WORDS);
    }

    private function wordFilter(string $word, Context $context): OrFilter
    {
        $queries = $this->scoreQueryBuilder->buildScoreQueries(
            new SearchPattern(new SearchTerm($word)),
            $this->productDefinition,
            $this->productDefinition->getEntityName(),
            $context
        );

        $filters = [];
        foreach ($queries as $query) {
            $filter = $query->getQuery();
            if ($filter instanceof ContainsFilter) {
                $filters[$filter->getField()] = $filter;
            }
        }
        if ($filters === []) {
            $filters[] = new ContainsFilter($this->productDefinition->getEntityName() . '.name', $word);
        }

        return new OrFilter(array_values($filters));
    }
}
