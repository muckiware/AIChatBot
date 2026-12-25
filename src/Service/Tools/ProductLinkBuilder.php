<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Storefront links for products (route frontend.detail.page) via StorefrontLinkBuilder: SEO URL or
 * <host>/detail/<id>, '' without a matching domain.
 */
final class ProductLinkBuilder
{
    private const ROUTE = 'frontend.detail.page';

    private readonly StorefrontLinkBuilder $links;

    public function __construct(SeoUrlPlaceholderHandlerInterface $placeholderHandler)
    {
        $this->links = new StorefrontLinkBuilder($placeholderHandler);
    }

    /**
     * @param list<string> $productIds
     *
     * @return array<string, string> product id => absolute link or ''
     */
    public function build(array $productIds, SalesChannelContext $context): array
    {
        return $this->links->build(self::ROUTE, 'productId', $productIds, $context);
    }
}
