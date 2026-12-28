<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\AndFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Criteria for search_products on sales_channel.product.repository (same effect in 6.6 and 6.7):
 * search visibility, one hit per product family (displayGroup), all words of a multi-word term (at most
 * four), and only the filters the model passed. Without a term (missing or empty after trim) the term search
 * is left out and the hits are sorted by name.
 */
final class ProductSearchCriteriaBuilder
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ProductTermWordsFilter $termWordsFilter,
    ) {
    }

    /**
     * @param array<array-key, mixed> $arguments validated search_products arguments with valid hex ids
     */
    public function build(array $arguments, int $limit, SalesChannelContext $context): Criteria
    {
        $criteria = $this->buildWithoutLimit($arguments, $context);
        $criteria->setLimit($limit);
        $criteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);
        if (self::term($arguments) === '') {
            // Without a term there is no score: a stable order by name instead.
            $criteria->addSorting(new FieldSorting('name', FieldSorting::ASCENDING), new FieldSorting('id', FieldSorting::ASCENDING));
        }

        return $criteria;
    }

    /**
     * The same rules and filters as build(), without limit and total count (used by get_facets for
     * aggregations, so its counts match the hits of search_products).
     *
     * @param array<array-key, mixed> $arguments validated arguments with valid hex ids
     */
    public function buildWithoutLimit(array $arguments, SalesChannelContext $context): Criteria
    {
        $criteria = new Criteria();
        $criteria->addFilter(new ProductAvailableFilter($context->getSalesChannelId(), ProductVisibilityDefinition::VISIBILITY_SEARCH));
        // NotEqualsFilter only exists from 6.7 on; this form works in 6.6 and 6.7.
        $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('displayGroup', null)]));
        $criteria->addGroupField(new FieldGrouping('displayGroup'));

        $term = self::term($arguments);
        if ($term !== '') {
            // setTerm() ranks and OR-combines the words; the words filter requires all of them (2-4 words).
            $criteria->setTerm($term);
            $wordsFilter = $this->termWordsFilter->build($term, $context->getContext());
            if ($wordsFilter !== null) {
                $criteria->addFilter($wordsFilter);
            }
        }
        $this->addArgumentFilters($criteria, $arguments);

        return $criteria;
    }

    /**
     * Only the filters the model passed.
     *
     * @param array<array-key, mixed> $arguments
     */
    private function addArgumentFilters(Criteria $criteria, array $arguments): void
    {
        $categoryIds = self::ids($arguments, 'category_ids');
        if ($categoryIds !== []) {
            $criteria->addFilter(new EqualsAnyFilter('categoriesRo.id', $categoryIds));
        }

        $optionIds = self::ids($arguments, 'properties');
        if ($optionIds !== []) {
            $criteria->addFilter($this->propertyFilter($optionIds));
        }

        $manufacturerIds = self::ids($arguments, 'manufacturer_ids');
        if ($manufacturerIds !== []) {
            $criteria->addFilter(new EqualsAnyFilter('manufacturerId', $manufacturerIds));
        }

        $range = self::priceRange($arguments);
        if ($range !== []) {
            $criteria->addFilter(new RangeFilter('cheapestPrice', $range));
        }
    }

    /**
     * Like the storefront listing: options of one property group are OR-combined, groups AND-combined,
     * each matched against variant options and product properties. Unknown ids form their own group,
     * so they narrow the result instead of being dropped.
     *
     * @param list<string> $optionIds
     */
    private function propertyFilter(array $optionIds): AndFilter
    {
        /** @var array<string, string> $groupByOption */
        $groupByOption = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), LOWER(HEX(property_group_id)) FROM property_group_option WHERE id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($optionIds)],
            ['ids' => ArrayParameterType::BINARY]
        );

        $groups = [];
        foreach ($optionIds as $optionId) {
            $groups[$groupByOption[$optionId] ?? 'unknown-' . $optionId][] = $optionId;
        }

        return new AndFilter(array_map(
            static fn (array $ids): OrFilter => new OrFilter([
                new EqualsAnyFilter('optionIds', $ids),
                new EqualsAnyFilter('propertyIds', $ids),
            ]),
            array_values($groups)
        ));
    }

    /**
     * The search term after trim; '' if missing or empty (then no term search).
     *
     * @param array<array-key, mixed> $arguments
     */
    private static function term(array $arguments): string
    {
        return \is_string($arguments['term'] ?? null) ? trim($arguments['term']) : '';
    }

    /**
     * @param array<array-key, mixed> $arguments
     *
     * @return list<string>
     */
    private static function ids(array $arguments, string $name): array
    {
        $values = $arguments[$name] ?? null;
        if (!\is_array($values)) {
            return [];
        }

        $ids = array_map(static fn (mixed $id): string => strtolower((string) $id), array_filter($values, \is_string(...)));

        return array_values(array_unique($ids));
    }

    /**
     * @param array<array-key, mixed> $arguments
     *
     * @return array<'gte'|'lte', float>
     */
    private static function priceRange(array $arguments): array
    {
        $range = [];
        if (\is_int($arguments['price_min'] ?? null) || \is_float($arguments['price_min'] ?? null)) {
            $range[RangeFilter::GTE] = (float) $arguments['price_min'];
        }
        if (\is_int($arguments['price_max'] ?? null) || \is_float($arguments['price_max'] ?? null)) {
            $range[RangeFilter::LTE] = (float) $arguments['price_max'];
        }

        return $range;
    }
}
