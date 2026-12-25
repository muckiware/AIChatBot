<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Drops categories the customer cannot reach in the shop navigation because an ancestor below the
 * sales channel root is inactive or invisible (the storefront tree hides the whole branch, see
 * NavigationLoader::getTree). The ancestors come from "path" ("|<root>|…|<parent>|", maintained by the
 * TreeUpdater, not inherited) and are loaded in one query.
 */
final class CategoryNavigationFilter
{
    public function __construct(
        private readonly EntityRepository $categoryRepository,
    ) {
    }

    /**
     * @param list<CategoryEntity> $categories
     *
     * @return list<CategoryEntity> the reachable categories, in the given order
     */
    public function reachable(array $categories, SalesChannelContext $context): array
    {
        $rootIds = CategoryCriteriaBuilder::rootIds($context);
        $ancestors = [];
        foreach ($categories as $category) {
            $ancestors[$category->getId()] = self::ancestorsBelowRoot($category, $rootIds);
        }

        $hidden = $this->hiddenIds(array_values(array_unique(array_merge([], ...array_values($ancestors)))), $context);
        if ($hidden === []) {
            return $categories;
        }

        return array_values(array_filter(
            $categories,
            static fn (CategoryEntity $category): bool => array_intersect($ancestors[$category->getId()], $hidden) === []
        ));
    }

    /**
     * Ancestors after the (deepest) sales channel root in the path; the root itself and anything above
     * it are not part of the visible navigation tree.
     *
     * @param list<string> $rootIds
     *
     * @return list<string>
     */
    private static function ancestorsBelowRoot(CategoryEntity $category, array $rootIds): array
    {
        $path = array_values(array_filter(explode('|', (string) $category->getPath())));
        $start = 0;
        foreach ($path as $index => $id) {
            if (\in_array($id, $rootIds, true)) {
                $start = $index + 1;
            }
        }

        return \array_slice($path, $start);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string> ids of the ancestors that are not both active and visible
     */
    private function hiddenIds(array $ids, SalesChannelContext $context): array
    {
        if ($ids === []) {
            return [];
        }

        $hidden = [];
        foreach ($this->categoryRepository->search(new Criteria($ids), $context->getContext())->getEntities() as $ancestor) {
            if ($ancestor instanceof CategoryEntity && !($ancestor->getActive() && $ancestor->getVisible())) {
                $hidden[] = $ancestor->getId();
            }
        }

        return $hidden;
    }
}
