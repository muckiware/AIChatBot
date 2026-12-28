<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Storefront;

use AiChat\Service\Settings\AddressForm;
use AiChat\Tests\Unit\Service\Agent\AgentErrorCodeTest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Task 5.3: Jeder Text, den die Widget-Vorlage über |trans holt, steht in beiden Snippet-Dateien
 * (de-DE und en-GB) unter "aichat" und ist nicht leer.
 * Task 5.5: Texte mit Anrede gibt es je als aichat.<text>.du und aichat.<text>.sie; die Vorlage wählt
 * die Fassung nach der Einstellung (Variable aichatAddressForm). Keine Fassung enthält die andere Anrede,
 * Texte ohne Fassungen enthalten gar keine Anrede.
 */
#[CoversNothing]
final class AiChatWidgetSnippetsTest extends TestCase
{
    private const RESOURCES = __DIR__ . '/../../../src/Resources';

    private const ISOS = ['de-DE', 'en-GB'];

    private const ADDRESSED_KEYS = ['intro', 'consentText', 'inputLabel', 'inputPlaceholder', 'you', 'errorGeneric'];

    public function testAlleTexteDerVorlageStehenInBeidenSprachen(): void
    {
        $keys = $this->templateKeys();
        self::assertNotEmpty($keys, 'Die Vorlage holt ihre Texte über Snippets.');

        foreach (self::ISOS as $iso) {
            $snippets = $this->snippets($iso);
            foreach ($keys as $key) {
                $value = $snippets['aichat'][$key] ?? null;
                self::assertIsString($value, \sprintf('Snippet aichat.%s fehlt in %s.', $key, $iso));
                self::assertNotSame('', trim($value), \sprintf('Snippet aichat.%s ist leer in %s.', $key, $iso));
            }
        }
    }

    public function testTexteMitAnredeHabenBeideFassungenInBeidenSprachen(): void
    {
        self::assertSame(self::ADDRESSED_KEYS, $this->addressedTemplateKeys(), 'Genau diese Texte wählt die Vorlage nach der Anrede.');

        foreach (self::ISOS as $iso) {
            $snippets = $this->snippets($iso);
            foreach (self::ADDRESSED_KEYS as $key) {
                $variants = $snippets['aichat'][$key] ?? null;
                self::assertIsArray($variants, \sprintf('aichat.%s hat Fassungen in %s.', $key, $iso));
                self::assertSame(['du', 'sie'], array_keys($variants), \sprintf('aichat.%s hat genau die Fassungen du und sie in %s.', $key, $iso));
                foreach (AddressForm::cases() as $form) {
                    self::assertIsString($variants[$form->value]);
                    self::assertNotSame('', trim($variants[$form->value]), \sprintf('aichat.%s.%s ist leer in %s.', $key, $form->value, $iso));
                }
            }
        }
    }

    public function testKeineFassungEnthaeltDieAndereAnrede(): void
    {
        foreach (self::ISOS as $iso) {
            $snippets = $this->snippets($iso);
            foreach (self::ADDRESSED_KEYS as $key) {
                $du = $snippets['aichat'][$key]['du'] ?? '';
                $sie = $snippets['aichat'][$key]['sie'] ?? '';
                self::assertIsString($du);
                self::assertIsString($sie);
                self::assertDoesNotMatchRegularExpression(AgentErrorCodeTest::SIE_PATTERN, $du, \sprintf('aichat.%s.du siezt nicht (%s).', $key, $iso));
                self::assertDoesNotMatchRegularExpression(AgentErrorCodeTest::DU_PATTERN, $sie, \sprintf('aichat.%s.sie duzt nicht (%s).', $key, $iso));
            }
        }

        $german = $this->snippets('de-DE')['aichat'];
        self::assertSame('Du', $german['you']['du'] ?? null, 'Die eigenen Nachrichten heißen bei Du „Du“.');
        self::assertSame('Sie', $german['you']['sie'] ?? null, 'Die eigenen Nachrichten heißen bei Sie „Sie“.');
    }

    public function testTexteOhneFassungenEnthaltenKeineAnrede(): void
    {
        foreach ($this->templateKeys() as $key) {
            $text = $this->snippets('de-DE')['aichat'][$key] ?? '';
            self::assertIsString($text);
            self::assertDoesNotMatchRegularExpression(AgentErrorCodeTest::SIE_PATTERN, $text, \sprintf('aichat.%s enthält kein Sie; sonst braucht er zwei Fassungen.', $key));
            self::assertDoesNotMatchRegularExpression(AgentErrorCodeTest::DU_PATTERN, $text, \sprintf('aichat.%s enthält kein Du; sonst braucht er zwei Fassungen.', $key));
        }
    }

    public function testDieVorlageWaehltDieAnredeNachDerEinstellungDesSalesChannels(): void
    {
        $template = $this->template();

        self::assertStringContainsString('{% set aichatAddressForm = aichat_address_form(context ?? null) %}', $template, 'Die Anrede kommt aus den Einstellungen des Sales Channels.');
        self::assertStringNotContainsString('addressForm:', $template, 'Die Optionen des Widgets enthalten addressForm nicht.');
    }

    public function testDieSchaltflaechenHeissenChatSendenUndCookiesZulassen(): void
    {
        $german = $this->snippets('de-DE')['aichat'];

        self::assertSame('Chat', $german['open']);
        self::assertSame('Senden', $german['send']);
        self::assertSame('Cookies zulassen', $german['consentButton']);
    }

    public function testCookieBeschreibungKommtOhneAnredeAus(): void
    {
        // The consent entry has one text for both address forms (Task 5.6a, docs/e2e-checklist.md, check 2).
        foreach (self::ISOS as $iso) {
            $cookie = $this->snippets($iso)['aiChat']['cookie'] ?? null;
            self::assertIsArray($cookie, 'Der Consent-Eintrag steht unter aiChat.cookie (' . $iso . ').');
            $description = $cookie['description'] ?? '';
            self::assertIsString($description);
            self::assertDoesNotMatchRegularExpression(AgentErrorCodeTest::SIE_PATTERN, $description, 'aiChat.cookie.description siezt nicht (' . $iso . ').');
            self::assertDoesNotMatchRegularExpression(AgentErrorCodeTest::DU_PATTERN, $description, 'aiChat.cookie.description duzt nicht (' . $iso . ').');
            self::assertDoesNotMatchRegularExpression('/\b(you|your)\b/i', $description, 'aiChat.cookie.description spricht niemanden an (' . $iso . ').');
            self::assertStringContainsString($iso === 'de-DE' ? 'Schließen des Browsers' : 'browser is closed', $description, 'Der Hinweis zur Dauer bleibt.');
        }
    }

    /** @return list<string> keys after "aichat." used with |trans in the template, without address variants */
    private function templateKeys(): array
    {
        preg_match_all("/'aichat\\.([A-Za-z]+)'\\|trans/", $this->template(), $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return list<string> keys after "aichat." whose variant the template picks by aichatAddressForm */
    private function addressedTemplateKeys(): array
    {
        preg_match_all("/\\('aichat\\.([A-Za-z]+)\\.' ~ aichatAddressForm\\)\\|trans/", $this->template(), $matches);

        return array_values(array_unique($matches[1]));
    }

    private function template(): string
    {
        $template = file_get_contents(self::RESOURCES . '/views/storefront/layout/aichat/aichat.html.twig');
        self::assertIsString($template);

        return $template;
    }

    /** @return array<string, array<string, mixed>> */
    private function snippets(string $iso): array
    {
        $json = file_get_contents(\sprintf('%s/snippet/%s/storefront.%s.json', self::RESOURCES, $iso, $iso));
        self::assertIsString($json);
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['aichat'] ?? null, 'Die Widget-Texte stehen unter "aichat".');

        /** @var array<string, array<string, mixed>> $data */
        return $data;
    }
}
