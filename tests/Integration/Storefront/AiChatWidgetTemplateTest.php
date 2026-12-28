<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Storefront;

use AiChat\Service\Settings\AiChatSettingsProvider;
use AiChat\Storefront\Widget\AiChatTwigExtension;
use AiChat\Storefront\Widget\AiChatWidgetOptionsProvider;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Translation\Translator;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Twig\Environment;

/**
 * Task 5.3: Die Widget-Vorlage gibt den Container mit data-aichat und data-aichat-options (Endpunkt über
 * den Router, Zugangsschlüssel, Consent, Texte) nur aus, wenn der Bot für den Sales Channel eingeschaltet
 * und konfiguriert ist. Der Footer des Plugins erweitert den Footer des Storefronts.
 */
#[CoversClass(AiChatTwigExtension::class)]
#[CoversClass(AiChatWidgetOptionsProvider::class)]
final class AiChatWidgetTemplateTest extends TestCase
{
    use KernelTestBehaviour;

    private const TEMPLATE = '@Storefront/storefront/layout/aichat/aichat.html.twig';

    private const API_KEY = 'sk-test-geheim-5-3';

    private Connection $connection;

    private SystemConfigService $systemConfig;

    private string $accessKey;

    private string $salesChannelId;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $systemConfig = self::getContainer()->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $systemConfig);
        $this->systemConfig = $systemConfig;
        $this->accessKey = AccessKeyHelper::generateAccessKey('sales-channel');
        $this->salesChannelId = $this->createSalesChannel();
    }

    protected function tearDown(): void
    {
        foreach (['enabled', 'llmBaseUrl', 'llmApiKey', 'consentRequired', 'addressForm'] as $field) {
            $this->systemConfig->set(AiChatSettingsProvider::PREFIX . $field, null, $this->salesChannelId);
        }
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], Context::createDefaultContext());
    }

    public function testEingeschalteterBotGibtDenContainerMitOptionenAus(): void
    {
        $this->configure(enabled: true, consentRequired: true);

        $html = $this->render();

        self::assertStringContainsString('data-aichat="true"', $html);
        self::assertSame(1, preg_match('/data-aichat-options="([^"]*)"/', $html, $match), 'Die Optionen stehen als Attribut am Container.');
        $options = json_decode(html_entity_decode($match[1], \ENT_QUOTES | \ENT_HTML5), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($options);
        self::assertStringEndsWith('/store-api/ai-chat', (string) $options['endpoint'], 'Endpunkt ist die Route des Plugins.');
        self::assertSame($this->accessKey, $options['accessKey'], 'Zugangsschlüssel des Sales Channels für sw-access-key.');
        self::assertTrue($options['consentRequired']);
        self::assertIsArray($options['labels']);
        foreach (['open', 'send', 'consentButton', 'errorGeneric', 'statusTimeLimit', 'statusStepLimit', 'statusNoResults'] as $label) {
            self::assertIsString($options['labels'][$label] ?? null, \sprintf('Text %s steht in den Optionen.', $label));
            self::assertNotSame('', $options['labels'][$label]);
        }
        self::assertStringNotContainsString(self::API_KEY, $html, 'Der API-Schlüssel des Modells steht nie im Seitenquelltext.');
        self::assertStringNotContainsString('llm.example.com', $html, 'Der Endpunkt des Modells auch nicht.');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function addressForms(): iterable
    {
        yield 'du' => ['du', 'Du', 'Deine Frage'];
        yield 'sie' => ['sie', 'Sie', 'Ihre Frage'];
        yield 'ohne Einstellung' => ['', 'Sie', 'Ihre Frage'];
    }

    #[DataProvider('addressForms')]
    public function testDieTexteFolgenDerAnredeDesSalesChannels(string $addressForm, string $you, string $inputLabel): void
    {
        $this->configure(enabled: true, consentRequired: false);
        if ($addressForm !== '') {
            $this->systemConfig->set(AiChatSettingsProvider::PREFIX . 'addressForm', $addressForm, $this->salesChannelId);
        }
        $this->translator()->injectSettings($this->salesChannelId, $this->germanLanguageId(), 'de-DE', Context::createDefaultContext());

        try {
            $labels = $this->options($this->render())['labels'];
        } finally {
            $this->translator()->resetInjection();
        }

        self::assertIsArray($labels);
        self::assertSame($you, $labels['you'] ?? null, 'Bezeichnung der eigenen Nachrichten.');
        self::assertSame($inputLabel, $labels['inputLabel'] ?? null);
        foreach (['intro', 'consentText', 'inputPlaceholder', 'errorGeneric'] as $label) {
            self::assertIsString($labels[$label] ?? null);
            self::assertStringNotContainsString('aichat.', $labels[$label], 'Der Text ' . $label . ' ist übersetzt, nicht der Schlüssel.');
        }
        self::assertArrayNotHasKey('addressForm', $this->options($this->render()), 'Die Optionen enthalten die Anrede nicht.');
    }

    public function testAusgeschalteterBotGibtNichtsAus(): void
    {
        $this->configure(enabled: false, consentRequired: false);

        self::assertSame('', trim($this->render()));
    }

    public function testNichtKonfigurierterBotGibtNichtsAus(): void
    {
        $this->systemConfig->set(AiChatSettingsProvider::PREFIX . 'enabled', true, $this->salesChannelId);

        self::assertSame('', trim($this->render()), 'Ohne gültigen Endpunkt kein Widget.');
    }

    public function testOhneKontextGibtNichtsAus(): void
    {
        self::assertSame('', trim($this->twig()->render($this->template(), [])));
    }

    public function testDerStorefrontPfadDerVorlageFuehrtZumPlugin(): void
    {
        self::assertSame('@AiChatPlugin/storefront/layout/aichat/aichat.html.twig', $this->template(), 'sw_include im Footer findet die Vorlage des Plugins.');
    }

    public function testDerFooterDesPluginsLaesstSichKompilieren(): void
    {
        $template = $this->twig()->load('@AiChatPlugin/storefront/layout/footer/footer.html.twig');

        self::assertSame('@AiChatPlugin/storefront/layout/footer/footer.html.twig', $template->getTemplateName());
    }

    /** @return array<string, mixed> data-aichat-options of the rendered container */
    private function options(string $html): array
    {
        self::assertSame(1, preg_match('/data-aichat-options="([^"]*)"/', $html, $match), 'Die Optionen stehen als Attribut am Container.');
        $options = json_decode(html_entity_decode($match[1], \ENT_QUOTES | \ENT_HTML5), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($options);

        /** @var array<string, mixed> $options */
        return $options;
    }

    private function translator(): Translator
    {
        $translator = self::getContainer()->get(Translator::class);
        self::assertInstanceOf(Translator::class, $translator);

        return $translator;
    }

    private function germanLanguageId(): string
    {
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(language.id)) FROM language INNER JOIN locale ON locale.id = language.locale_id WHERE locale.code = ?',
            ['de-DE']
        );
        self::assertIsString($id, 'Die Testinstallation braucht die Sprache de-DE.');

        return $id;
    }

    private function render(): string
    {
        return $this->twig()->render($this->template(), ['context' => $this->salesChannelContext()]);
    }

    /** Resolves the storefront path like sw_include does (inheritance chain storefront → plugins). */
    private function template(): string
    {
        $finder = self::getContainer()->get(TemplateFinder::class);
        self::assertInstanceOf(TemplateFinder::class, $finder);

        return $finder->find(self::TEMPLATE);
    }

    private function configure(bool $enabled, bool $consentRequired): void
    {
        $this->systemConfig->set(AiChatSettingsProvider::PREFIX . 'enabled', $enabled, $this->salesChannelId);
        $this->systemConfig->set(AiChatSettingsProvider::PREFIX . 'llmBaseUrl', 'https://llm.example.com/v1', $this->salesChannelId);
        $this->systemConfig->set(AiChatSettingsProvider::PREFIX . 'llmApiKey', self::API_KEY, $this->salesChannelId);
        $this->systemConfig->set(AiChatSettingsProvider::PREFIX . 'consentRequired', $consentRequired, $this->salesChannelId);
    }

    private function twig(): Environment
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return $twig;
    }

    private function salesChannelContext(): SalesChannelContext
    {
        $factory = self::getContainer()->get(SalesChannelContextFactory::class);
        self::assertInstanceOf(AbstractSalesChannelContextFactory::class, $factory);

        return $factory->create(Uuid::randomHex(), $this->salesChannelId);
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat widget test',
            'active' => true,
            'accessKey' => $this->accessKey,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'currencyId' => Defaults::CURRENCY,
            'paymentMethodId' => $this->firstId('payment_method'),
            'shippingMethodId' => $this->firstId('shipping_method'),
            'countryId' => $this->firstId('country'),
            'customerGroupId' => $this->firstId('customer_group'),
            'navigationCategoryId' => (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM category WHERE parent_id IS NULL LIMIT 1'),
            'languages' => [['id' => Defaults::LANGUAGE_SYSTEM]],
            'currencies' => [['id' => Defaults::CURRENCY]],
            'countries' => [['id' => $this->firstId('country')]],
            'paymentMethods' => [['id' => $this->firstId('payment_method')]],
            'shippingMethods' => [['id' => $this->firstId('shipping_method')]],
        ]], Context::createDefaultContext());

        return $id;
    }

    private function firstId(string $table): string
    {
        return (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM `' . $table . '` LIMIT 1');
    }

    private function repository(string $id): EntityRepository
    {
        $repository = self::getContainer()->get($id);
        self::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
