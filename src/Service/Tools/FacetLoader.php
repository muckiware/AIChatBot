<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerEntity;
use Shopware\Core\Content\Property\Aggregate\PropertyGroupOption\PropertyGroupOptionEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;

/**
 * Turns the family counts of FacetAggregations into named facets, like the listing evaluates its
 * aggregations: manufacturers by id, property options with their group, only filterable groups
 * (PropertyListingFilterHandler::process in 6.6 and 6.7).
 */
final class FacetLoader
{
    public const MANUFACTURER_FACET = 'manufacturer';

    public function __construct(
        private readonly EntityRepository $manufacturerRepository,
        private readonly EntityRepository $propertyGroupOptionRepository,
    ) {
    }

    /**
     * @param array<string, int> $manufacturerCounts manufacturer id => families
     * @param array<string, int> $optionCounts option id => families
     *
     * @return list<Facet> manufacturer first, then property groups by name; facets without options are left out
     */
    public function load(array $manufacturerCounts, array $optionCounts, Context $context): array
    {
        $facets = [new Facet(self::MANUFACTURER_FACET, $this->manufacturerOptions($manufacturerCounts, $context))];
        $groups = $this->propertyFacets($optionCounts, $context);
        usort($groups, static fn (Facet $a, Facet $b): int => mb_strtolower($a->name) <=> mb_strtolower($b->name));

        return array_values(array_filter([...$facets, ...$groups], static fn (Facet $facet): bool => !$facet->isEmpty()));
    }

    /**
     * @param array<string, int> $counts
     *
     * @return list<FacetOption>
     */
    private function manufacturerOptions(array $counts, Context $context): array
    {
        if ($counts === []) {
            return [];
        }

        $options = [];
        foreach ($this->manufacturerRepository->search(new Criteria(self::ids($counts)), $context)->getEntities() as $manufacturer) {
            if ($manufacturer instanceof ProductManufacturerEntity) {
                $options[] = new FacetOption($manufacturer->getId(), self::translated($manufacturer), $counts[$manufacturer->getId()] ?? 0);
            }
        }

        return $options;
    }

    /**
     * @param array<string, int> $counts
     *
     * @return list<Facet> one facet per filterable property group
     */
    private function propertyFacets(array $counts, Context $context): array
    {
        if ($counts === []) {
            return [];
        }

        $criteria = new Criteria(self::ids($counts));
        $criteria->addAssociation('group');
        $criteria->addFilter(new EqualsFilter('group.filterable', true));

        $names = [];
        $options = [];
        foreach ($this->propertyGroupOptionRepository->search($criteria, $context)->getEntities() as $option) {
            if (!$option instanceof PropertyGroupOptionEntity || $option->getGroup() === null) {
                continue;
            }
            $names[$option->getGroupId()] = self::translated($option->getGroup());
            $options[$option->getGroupId()][] = new FacetOption($option->getId(), self::translated($option), $counts[$option->getId()] ?? 0);
        }

        $facets = [];
        foreach ($options as $groupId => $groupOptions) {
            $facets[] = new Facet($names[$groupId], $groupOptions);
        }

        return $facets;
    }

    /**
     * @param array<array-key, int> $counts
     *
     * @return list<string>
     */
    private static function ids(array $counts): array
    {
        return array_map(static fn (int|string $id): string => (string) $id, array_keys($counts));
    }

    private static function translated(Entity $entity): string
    {
        $name = $entity->getTranslation('name');

        return \is_string($name) ? $name : '';
    }
}
