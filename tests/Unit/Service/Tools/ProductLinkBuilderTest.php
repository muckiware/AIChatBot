<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Tools;

use AiChat\Service\Tools\ProductLinkBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;

#[CoversClass(ProductLinkBuilder::class)]
final class ProductLinkBuilderTest extends TestCase
{
    private const GERMAN = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';

    private const ENGLISH = '0a6e3b1ff1b54e4c9a0d0f7c2c3a1b2d';

    private const EUR = 'b7d2554b0ce847cd82f3ac9bd1c0dfca';

    private const USD = '3f1c0b6c5a8e4d1f9b2a7c6d5e4f3a2b';

    private FakePlaceholderHandler $handler;

    protected function setUp(): void
    {
        $this->handler = new FakePlaceholderHandler();
    }

    public function testBautJeProduktEinenLinkMitDemHostDerDomainInEinemErsetzungslauf(): void
    {
        $context = $this->context([$this->domain('https://shop.example/de/', self::GERMAN, self::EUR)]);

        $links = (new ProductLinkBuilder($this->handler))->build(['aaa', 'bbb'], $context);

        self::assertSame(
            ['aaa' => 'https://shop.example/de/detail/aaa', 'bbb' => 'https://shop.example/de/detail/bbb'],
            $links,
            'Jedes Produkt bekommt seinen Link; der Schrägstrich am Host-Ende wird entfernt.'
        );
        self::assertSame([['frontend.detail.page', ['productId' => 'aaa']], ['frontend.detail.page', ['productId' => 'bbb']]], $this->handler->generated);
        self::assertSame(['https://shop.example/de'], $this->handler->hosts, 'Alle Platzhalter werden in einem Aufruf ersetzt.');
    }

    public function testWaehltDieDomainDerKontextspracheUndBevorzugtDieKontextwaehrung(): void
    {
        $context = $this->context([
            $this->domain('https://shop.example/en', self::ENGLISH, self::EUR),
            $this->domain('https://shop.example/de-usd', self::GERMAN, self::USD),
            $this->domain('https://shop.example/de', self::GERMAN, self::EUR),
        ]);

        (new ProductLinkBuilder($this->handler))->build(['aaa'], $context);

        self::assertSame(['https://shop.example/de'], $this->handler->hosts);
    }

    public function testNimmtDieErsteDomainDerSpracheWennKeineZurWaehrungPasst(): void
    {
        $context = $this->context([$this->domain('https://shop.example/de-usd', self::GERMAN, self::USD)]);

        (new ProductLinkBuilder($this->handler))->build(['aaa'], $context);

        self::assertSame(['https://shop.example/de-usd'], $this->handler->hosts);
    }

    public function testOhnePassendeDomainIstDerLinkLeer(): void
    {
        $context = $this->context([$this->domain('https://shop.example/en', self::ENGLISH, self::EUR)]);

        $links = (new ProductLinkBuilder($this->handler))->build(['aaa'], $context);

        self::assertSame(['aaa' => ''], $links, 'Ohne Domain der Kontextsprache ist der Link leer, kein Fehler.');
        self::assertSame([], $this->handler->hosts, 'Ohne Host wird nichts ersetzt.');
    }

    public function testOhneGeladeneDomainsIstDerLinkLeer(): void
    {
        $links = (new ProductLinkBuilder($this->handler))->build(['aaa'], $this->context(null));

        self::assertSame(['aaa' => ''], $links);
    }

    public function testKeineProdukteErgebenKeineLinks(): void
    {
        $context = $this->context([$this->domain('https://shop.example', self::GERMAN, self::EUR)]);

        self::assertSame([], (new ProductLinkBuilder($this->handler))->build([], $context));
        self::assertSame([], $this->handler->generated);
    }

    /**
     * @param list<SalesChannelDomainEntity>|null $domains
     */
    private function context(?array $domains): SalesChannelContext
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setUniqueIdentifier(Uuid::randomHex());
        if ($domains !== null) {
            $salesChannel->setDomains(new SalesChannelDomainCollection($domains));
        }

        $context = $this->createStub(SalesChannelContext::class);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getLanguageId')->willReturn(self::GERMAN);
        $context->method('getCurrencyId')->willReturn(self::EUR);

        return $context;
    }

    private function domain(string $url, string $languageId, string $currencyId): SalesChannelDomainEntity
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setUniqueIdentifier(Uuid::randomHex());
        $domain->setUrl($url);
        $domain->setLanguageId($languageId);
        $domain->setCurrencyId($currencyId);

        return $domain;
    }
}
