<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Criteria for get_categories on category.repository, with the base rules of the storefront (6.6 and 6.7):
 * only categories below the sales channel's navigation, footer or service root (like CategoryListRoute /
 * NavigationRoute::validate) that are active and visible (like TreeBuildingNavigationRoute / NavigationLoader)
 * and of type page or folder. Hidden ancestors are checked afterwards by CategoryNavigationFilter.
 */
final class CategoryCriteriaBuilder
{
    public const LIMIT = 10;

    public static function byTerm(string $term, SalesChannelContext $context): Criteria
    {
        $criteria = self::base($context);
        // "name" is a TranslatedField: the DAL compares COALESCE over the context's language chain.
        $criteria->addFilter(new ContainsFilter('name', $term));
        // Id as tie-breaker keeps batches (offset) stable for equal names.
        $criteria->addSorting(new FieldSorting('name', FieldSorting::ASCENDING), new FieldSorting('id', FieldSorting::ASCENDING));

        return $criteria;
    }

    /**
     * @param list<string> $ids lower-case hex ids
     */
    public static function byIds(array $ids, SalesChannelContext $context): Criteria
    {
        $criteria = self::base($context);
        $criteria->addFilter(new EqualsAnyFilter('id', $ids));

        return $criteria;
    }

    /**
     * Navigation, footer and service root of the sales channel, as far as set.
     *
     * @return list<string>
     */
    public static function rootIds(SalesChannelContext $context): array
    {
        $salesChannel = $context->getSalesChannel();

        return array_values(array_filter([
            $salesChannel->getNavigationCategoryId(),
            $salesChannel->getFooterCategoryId(),
            $salesChannel->getServiceCategoryId(),
        ]));
    }

    private static function base(SalesChannelContext $context): Criteria
    {
        $inSalesChannel = [];
        foreach (self::rootIds($context) as $rootId) {
            $inSalesChannel[] = new EqualsFilter('id', $rootId);
            $inSalesChannel[] = new ContainsFilter('path', '|' . $rootId . '|');
        }

        $criteria = new Criteria();
        $criteria->setLimit(self::LIMIT);
        $criteria->addFilter(
            new EqualsFilter('active', true),
            new EqualsFilter('visible', true),
            new OrFilter($inSalesChannel),
            // Links only redirect; pages and folders can have products assigned.
            new EqualsAnyFilter('type', [CategoryDefinition::TYPE_PAGE, CategoryDefinition::TYPE_FOLDER]),
        );

        return $criteria;
    }
}
