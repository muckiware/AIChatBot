<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Storefront links for CMS pages via StorefrontLinkBuilder. Route frontend.cms.page.full
 * ("/page/cms/{id}", whole page with header and footer; 6.6 and 6.7). Shopware creates no SEO URLs for
 * this route; a seo_url row with path_info "/page/cms/<id>" is used if present, otherwise the plain path.
 * Without the storefront bundle (route unknown) every link is an empty string.
 */
final class CmsPageLinkBuilder
{
    public const ROUTE = 'frontend.cms.page.full';

    public const PARAMETER = 'id';

    private readonly StorefrontLinkBuilder $links;

    public function __construct(SeoUrlPlaceholderHandlerInterface $placeholderHandler)
    {
        $this->links = new StorefrontLinkBuilder($placeholderHandler);
    }

    /**
     * @param list<string> $pageIds
     *
     * @return array<string, string> page id => absolute link or ''
     */
    public function build(array $pageIds, SalesChannelContext $context): array
    {
        try {
            return $this->links->build(self::ROUTE, self::PARAMETER, $pageIds, $context);
        } catch (RouteNotFoundException) {
            return array_fill_keys($pageIds, '');
        }
    }
}
