<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Storefront;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Task 5.3: Jeder Text, den die Widget-Vorlage über |trans holt, steht in beiden Snippet-Dateien
 * (de-DE und en-GB) unter "aichat" und ist nicht leer.
 */
#[CoversNothing]
final class AiChatWidgetSnippetsTest extends TestCase
{
    private const RESOURCES = __DIR__ . '/../../../src/Resources';

    public function testAlleTexteDerVorlageStehenInBeidenSprachen(): void
    {
        $keys = $this->templateKeys();
        self::assertNotEmpty($keys, 'Die Vorlage holt ihre Texte über Snippets.');

        foreach (['de-DE', 'en-GB'] as $iso) {
            $snippets = $this->snippets($iso);
            foreach ($keys as $key) {
                $value = $snippets['aichat'][$key] ?? null;
                self::assertIsString($value, \sprintf('Snippet aichat.%s fehlt in %s.', $key, $iso));
                self::assertNotSame('', trim($value), \sprintf('Snippet aichat.%s ist leer in %s.', $key, $iso));
            }
        }
    }

    public function testDieSchaltflaechenHeissenChatSendenUndCookiesZulassen(): void
    {
        $german = $this->snippets('de-DE')['aichat'];

        self::assertSame('Chat', $german['open']);
        self::assertSame('Senden', $german['send']);
        self::assertSame('Cookies zulassen', $german['consentButton']);
    }

    /** @return list<string> keys after "aichat." used with |trans in the template */
    private function templateKeys(): array
    {
        $template = file_get_contents(self::RESOURCES . '/views/storefront/layout/aichat/aichat.html.twig');
        self::assertIsString($template);
        preg_match_all("/'aichat\\.([A-Za-z]+)'\\|trans/", $template, $matches);

        return array_values(array_unique($matches[1]));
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
