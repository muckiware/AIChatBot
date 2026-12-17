<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Tools;

use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/** Mimics the core handler: placeholder per route, one replace call for the whole content. */
final class FakePlaceholderHandler implements SeoUrlPlaceholderHandlerInterface
{
    /** @var list<array{string, array<string, mixed>}> */
    public array $generated = [];

    /** @var list<string> */
    public array $hosts = [];

    /**
     * @param string $name
     * @param array<string, mixed> $parameters
     */
    public function generate($name, array $parameters = []): string
    {
        $this->generated[] = [$name, $parameters];

        return 'PLACEHOLDER/detail/' . (string) ($parameters['productId'] ?? '') . '#';
    }

    public function replace(string $content, string $host, SalesChannelContext $context): string
    {
        $this->hosts[] = $host;

        return (string) preg_replace('/PLACEHOLDER([^#]*)#/', $host . '$1', $content);
    }
}
