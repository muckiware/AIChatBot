<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Loads a product and its variants for get_product through sales_channel.product.repository (6.6 and
 * 6.7), with the visibility of search_products (active, VISIBILITY_SEARCH in the sales channel).
 */
final class ProductDetailLoader
{
    public function __construct(
        private readonly SalesChannelRepository $productRepository,
    ) {
    }

    /**
     * The product with its properties; for a variant id its parent (like the product detail page).
     */
    public function mainProduct(string $id, SalesChannelContext $context): ?SalesChannelProductEntity
    {
        $product = $this->first($this->criteria([$id]), $context);
        $parentId = $product?->getParentId();
        if ($parentId === null) {
            return $product;
        }

        return $this->first($this->criteria([$parentId]), $context);
    }

    /**
     * All visible (and therefore active) variants of a parent with their options and groups.
     *
     * @return list<SalesChannelProductEntity>
     */
    public function variants(string $parentId, SalesChannelContext $context): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(
            new ProductAvailableFilter($context->getSalesChannelId(), ProductVisibilityDefinition::VISIBILITY_SEARCH),
            new EqualsFilter('parentId', $parentId),
        );
        // Options with their groups: ProductVariationBuilder sorts them by group into "variation".
        $criteria->addAssociation('options.group');

        return self::products($this->productRepository->search($criteria, $context)->getEntities()->getElements());
    }

    /**
     * @param list<string> $ids
     */
    private function criteria(array $ids): Criteria
    {
        $criteria = new Criteria($ids);
        $criteria->addAssociation('properties.group');

        return $criteria;
    }

    private function first(Criteria $criteria, SalesChannelContext $context): ?SalesChannelProductEntity
    {
        $criteria->addFilter(new ProductAvailableFilter($context->getSalesChannelId(), ProductVisibilityDefinition::VISIBILITY_SEARCH));

        return self::products($this->productRepository->search($criteria, $context)->getEntities()->getElements())[0] ?? null;
    }

    /**
     * @param array<array-key, mixed> $elements
     *
     * @return list<SalesChannelProductEntity>
     */
    private static function products(array $elements): array
    {
        return array_values(array_filter($elements, static fn (mixed $product): bool => $product instanceof SalesChannelProductEntity));
    }
}
