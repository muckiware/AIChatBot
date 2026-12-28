<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Storefront;

use AiChat\Service\Settings\AddressForm;
use AiChat\Service\Settings\AiChatSettingsProvider;
use AiChat\Storefront\Widget\AiChatWidgetOptions;
use AiChat\Storefront\Widget\AiChatWidgetOptionsProvider;
use AiChat\Tests\Unit\Service\Settings\RecordingSystemConfigService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Task 5.3: Optionen des Storefront-Widgets je Sales Channel. Ohne eingeschalteten und konfigurierten
 * Bot gibt es keine Optionen (die Vorlage gibt dann nichts aus).
 */
#[CoversClass(AiChatWidgetOptionsProvider::class)]
#[CoversClass(AiChatWidgetOptions::class)]
final class AiChatWidgetOptionsProviderTest extends TestCase
{
    private const SHOP = '0a6e3b1ff1b54e4c9a0d0f7c2c3a1b2d';

    private const ACCESS_KEY = 'SWSCVJJVDKVJV0LRCMLPV0FYCQ';

    private const API_KEY = 'sk-geheimer-schluessel';

    private RecordingSystemConfigService $config;

    private FakeUrlGenerator $urlGenerator;

    protected function setUp(): void
    {
        $this->config = new RecordingSystemConfigService();
        $this->urlGenerator = new FakeUrlGenerator();
    }

    public function testEingeschalteterUndKonfigurierterBotLiefertEndpunktSchluesselUndConsent(): void
    {
        $this->configure(enabled: true, baseUrl: 'https://llm.example.com/v1');
        $this->set('consentRequired', true);

        $options = $this->provider()->forSalesChannel(self::SHOP, self::ACCESS_KEY);

        self::assertNotNull($options);
        self::assertSame([
            'endpoint' => '/shop/store-api/ai-chat',
            'accessKey' => self::ACCESS_KEY,
            'consentRequired' => true,
        ], $options->toArray(), 'Endpunkt über den Router, Zugangsschlüssel des Sales Channels, Consent aus den Einstellungen.');
        self::assertSame([['store-api.aichat', FakeUrlGenerator::ABSOLUTE_PATH]], $this->urlGenerator->calls, 'Die Route wird über ihren Namen als absoluter Pfad erzeugt.');
    }

    public function testOhneConsentEinstellungIstConsentNichtVerpflichtend(): void
    {
        $this->configure(enabled: true, baseUrl: 'https://llm.example.com/v1');

        self::assertFalse($this->provider()->forSalesChannel(self::SHOP, self::ACCESS_KEY)?->consentRequired);
    }

    public function testAusgeschalteterBotLiefertKeineOptionen(): void
    {
        $this->configure(enabled: false, baseUrl: 'https://llm.example.com/v1');

        self::assertNull($this->provider()->forSalesChannel(self::SHOP, self::ACCESS_KEY));
    }

    public function testBotOhneGueltigenEndpunktLiefertKeineOptionen(): void
    {
        $this->configure(enabled: true, baseUrl: 'http://llm.example.com/v1');

        self::assertNull($this->provider()->forSalesChannel(self::SHOP, self::ACCESS_KEY), 'http nur für lokale Hosts: nicht konfiguriert.');
    }

    public function testOhneZugangsschluesselGibtEsKeineOptionen(): void
    {
        $this->configure(enabled: true, baseUrl: 'https://llm.example.com/v1');

        self::assertNull($this->provider()->forSalesChannel(self::SHOP, ''));
    }

    public function testDieOptionenEnthaltenWederApiSchluesselNochModellEndpunkt(): void
    {
        $this->configure(enabled: true, baseUrl: 'https://llm.example.com/v1');

        $json = json_encode($this->provider()->forSalesChannel(self::SHOP, self::ACCESS_KEY)?->toArray(), \JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString(self::API_KEY, $json, 'Der API-Schlüssel des Modells erreicht den Browser nie.');
        self::assertStringNotContainsString('llm.example.com', $json, 'Der Endpunkt des Modells bleibt auf dem Server.');
    }

    public function testAnredeKommtAusDenEinstellungenDesSalesChannels(): void
    {
        self::assertSame(AddressForm::Sie, $this->provider()->addressForm(self::SHOP), 'Ohne Einstellung Sie.');

        $this->set('addressForm', 'du');

        self::assertSame(AddressForm::Du, $this->provider()->addressForm(self::SHOP));
    }

    public function testDieOptionenEnthaltenDieAnredeNicht(): void
    {
        $this->configure(enabled: true, baseUrl: 'https://llm.example.com/v1');
        $this->set('addressForm', 'du');

        self::assertArrayNotHasKey('addressForm', $this->provider()->forSalesChannel(self::SHOP, self::ACCESS_KEY)?->toArray() ?? [], 'Die Vorlage wählt die Texte; die Optionen bleiben gleich.');
    }

    private function provider(): AiChatWidgetOptionsProvider
    {
        return new AiChatWidgetOptionsProvider(new AiChatSettingsProvider($this->config), $this->urlGenerator);
    }

    private function configure(bool $enabled, string $baseUrl): void
    {
        $this->set('enabled', $enabled);
        $this->set('llmBaseUrl', $baseUrl);
        $this->set('llmApiKey', self::API_KEY);
        $this->set('llmModel', 'test-model');
    }

    private function set(string $field, mixed $value): void
    {
        $this->config->setValue(AiChatSettingsProvider::PREFIX . $field, $value, self::SHOP);
    }
}
