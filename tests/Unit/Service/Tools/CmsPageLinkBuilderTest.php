<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Tools;

use AiChat\Service\Tools\CmsPageLinkBuilder;
use AiChat\Service\Tools\StorefrontLinkBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

#[CoversClass(CmsPageLinkBuilder::class)]
#[CoversClass(StorefrontLinkBuilder::class)]
final class CmsPageLinkBuilderTest extends TestCase
{
    private const GERMAN = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';

    private const EUR = 'b7d2554b0ce847cd82f3ac9bd1c0dfca';

    public function testBautJeSeiteDenPfadDerCmsRouteMitDemHostInEinemErsetzungslauf(): void
    {
        $handler = $this->createMock(SeoUrlPlaceholderHandlerInterface::class);
        $handler->expects(self::exactly(2))->method('generate')
            ->willReturnCallback(static function (string $name, array $parameters): string {
                self::assertSame('frontend.cms.page.full', $name);

                return 'P/page/cms/' . $parameters['id'] . '#';
            });
        $handler->expects(self::once())->method('replace')
            ->willReturnCallback(static fn (string $content, string $host): string => (string) preg_replace('/P([^#]*)#/', $host . '$1', $content));

        $links = (new CmsPageLinkBuilder($handler))->build(['aaa', 'bbb'], $this->context());

        self::assertSame(
            ['aaa' => 'https://shop.example/page/cms/aaa', 'bbb' => 'https://shop.example/page/cms/bbb'],
            $links,
            'Jede Seite bekommt ihren Link, alle Platzhalter in einem Ersetzungslauf.'
        );
    }

    public function testOhneStorefrontRouteSindDieLinksLeer(): void
    {
        $handler = $this->createStub(SeoUrlPlaceholderHandlerInterface::class);
        $handler->method('generate')->willThrowException(new RouteNotFoundException('unknown route'));

        $links = (new CmsPageLinkBuilder($handler))->build(['aaa'], $this->context());

        self::assertSame(['aaa' => ''], $links, 'Ohne Storefront-Bundle bleibt der Link leer, kein Fehler.');
    }

    public function testKeineSeitenErgebenKeineLinks(): void
    {
        $handler = $this->createMock(SeoUrlPlaceholderHandlerInterface::class);
        $handler->expects(self::never())->method('generate');

        self::assertSame([], (new CmsPageLinkBuilder($handler))->build([], $this->context()));
    }

    private function context(): SalesChannelContext
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setUniqueIdentifier(Uuid::randomHex());
        $domain->setUrl('https://shop.example/');
        $domain->setLanguageId(self::GERMAN);
        $domain->setCurrencyId(self::EUR);

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setUniqueIdentifier(Uuid::randomHex());
        $salesChannel->setDomains(new SalesChannelDomainCollection([$domain]));

        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getLanguageId')->willReturn(self::GERMAN);
        $context->method('getCurrencyId')->willReturn(self::EUR);

        return $context;
    }
}
