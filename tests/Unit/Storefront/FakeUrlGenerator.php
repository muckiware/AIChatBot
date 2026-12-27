<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Storefront;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

/** Router without kernel: every route lives under "/shop", the calls are recorded. */
final class FakeUrlGenerator implements UrlGeneratorInterface
{
    /** @var list<array{string, int}> route name and reference type */
    public array $calls = [];

    private RequestContext $context;

    public function __construct()
    {
        $this->context = new RequestContext('/shop');
    }

    /** @param array<string, mixed> $parameters */
    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        $this->calls[] = [$name, $referenceType];

        return '/shop/store-api/ai-chat';
    }

    public function setContext(RequestContext $context): void
    {
        $this->context = $context;
    }

    public function getContext(): RequestContext
    {
        return $this->context;
    }
}
