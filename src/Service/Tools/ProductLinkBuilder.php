<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Storefront links for products without a request: route placeholders resolved to SEO URLs
 * in one replace call, prefixed with the sales channel domain of the context language.
 * Without a matching domain every link is an empty string.
 */
final class ProductLinkBuilder
{
    private const ROUTE = 'frontend.detail.page';

    public function __construct(
        private readonly SeoUrlPlaceholderHandlerInterface $placeholderHandler,
    ) {
    }

    /**
     * @param list<string> $productIds
     *
     * @return array<string, string> product id => absolute link or ''
     */
    public function build(array $productIds, SalesChannelContext $context): array
    {
        if ($productIds === []) {
            return [];
        }

        $host = $this->host($context);
        if ($host === '') {
            return array_fill_keys($productIds, '');
        }

        $placeholders = array_map(
            fn (string $id): string => $this->placeholderHandler->generate(self::ROUTE, ['productId' => $id]),
            $productIds
        );
        $links = explode("\n", $this->placeholderHandler->replace(implode("\n", $placeholders), $host, $context));

        $count = \count($productIds);

        return array_combine($productIds, \array_slice(array_pad($links, $count, ''), 0, $count));
    }

    private function host(SalesChannelContext $context): string
    {
        $domains = $context->getSalesChannel()->getDomains();
        if ($domains === null) {
            return '';
        }

        $candidates = $domains->filter(
            static fn (SalesChannelDomainEntity $domain): bool => $domain->getLanguageId() === $context->getLanguageId()
        );
        $preferred = $candidates->filter(
            static fn (SalesChannelDomainEntity $domain): bool => $domain->getCurrencyId() === $context->getCurrencyId()
        )->first() ?? $candidates->first();

        return $preferred === null ? '' : rtrim($preferred->getUrl(), '/');
    }
}
