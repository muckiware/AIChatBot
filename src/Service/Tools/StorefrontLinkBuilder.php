<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Storefront links without a request: one route placeholder per id, resolved to SEO URLs in one replace
 * call and prefixed with the sales channel domain of the context language (preferring the context
 * currency). Without a matching domain every link is an empty string.
 */
final class StorefrontLinkBuilder
{
    public function __construct(
        private readonly SeoUrlPlaceholderHandlerInterface $placeholderHandler,
    ) {
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, string> id => absolute link or ''
     */
    public function build(string $route, string $parameter, array $ids, SalesChannelContext $context): array
    {
        if ($ids === []) {
            return [];
        }

        $host = $this->host($context);
        if ($host === '') {
            return array_fill_keys($ids, '');
        }

        $placeholders = array_map(
            fn (string $id): string => $this->placeholderHandler->generate($route, [$parameter => $id]),
            $ids
        );
        $links = explode("\n", $this->placeholderHandler->replace(implode("\n", $placeholders), $host, $context));

        $count = \count($ids);

        return array_combine($ids, \array_slice(array_pad($links, $count, ''), 0, $count));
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
