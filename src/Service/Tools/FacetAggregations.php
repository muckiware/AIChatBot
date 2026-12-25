<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\CountAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Metric\StatsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\CountResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\StatsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;

/**
 * Aggregations of get_facets with the fields of the storefront listing filters
 * (ManufacturerListingFilterHandler, PropertyListingFilterHandler, PriceListingFilterHandler; 6.6 and 6.7).
 * The listing does not count; here every bucket counts distinct displayGroup values, i.e. product families.
 */
final class FacetAggregations
{
    private const MANUFACTURER = 'manufacturer';

    private const PROPERTIES = 'properties';

    private const OPTIONS = 'options';

    private const PRICE = 'price';

    private const FAMILIES = '-families';

    public static function addTo(Criteria $criteria): void
    {
        $criteria->addAggregation(
            self::familyTerms(self::MANUFACTURER, 'product.manufacturerId'),
            self::familyTerms(self::PROPERTIES, 'product.properties.id'),
            self::familyTerms(self::OPTIONS, 'product.options.id'),
            new StatsAggregation(self::PRICE, 'product.cheapestPrice', true, true, false, false),
        );
    }

    /**
     * @return array<string, int> manufacturer id => number of product families
     */
    public static function manufacturerCounts(AggregationResultCollection $results): array
    {
        return self::counts($results, self::MANUFACTURER);
    }

    /**
     * Property and variant option ids, like the listing (union of both aggregations). An id in both
     * keeps the larger count, so a family is never counted twice.
     *
     * @return array<string, int> option id => number of product families
     */
    public static function optionCounts(AggregationResultCollection $results): array
    {
        $counts = self::counts($results, self::PROPERTIES);
        foreach (self::counts($results, self::OPTIONS) as $id => $count) {
            $counts[$id] = max($counts[$id] ?? 0, $count);
        }

        return $counts;
    }

    /**
     * @return array{min: float, max: float}|null rounded to two decimals; null without a price
     */
    public static function priceRange(AggregationResultCollection $results): ?array
    {
        $price = $results->get(self::PRICE);
        if (!$price instanceof StatsResult || !is_numeric($price->getMin()) || !is_numeric($price->getMax())) {
            return null;
        }

        return ['min' => round((float) $price->getMin(), 2), 'max' => round((float) $price->getMax(), 2)];
    }

    private static function familyTerms(string $name, string $field): TermsAggregation
    {
        return new TermsAggregation($name, $field, null, null, new CountAggregation($name . self::FAMILIES, 'product.displayGroup'));
    }

    /**
     * @return array<string, int> bucket key => families, only keys with at least one family
     */
    private static function counts(AggregationResultCollection $results, string $name): array
    {
        $terms = $results->get($name);
        if (!$terms instanceof TermsResult) {
            return [];
        }

        $counts = [];
        foreach ($terms->getBuckets() as $bucket) {
            $families = $bucket->getResult();
            $count = $families instanceof CountResult ? $families->getCount() : 0;
            if ($bucket->getKey() !== null && $bucket->getKey() !== '' && $count >= 1) {
                $counts[$bucket->getKey()] = $count;
            }
        }

        return $counts;
    }
}
