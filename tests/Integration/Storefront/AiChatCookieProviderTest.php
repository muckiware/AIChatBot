<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Storefront;

use AiChat\Storefront\Cookie\AiChatCookieProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\System\Snippet\Files\AbstractSnippetFile;
use Shopware\Core\System\Snippet\Files\SnippetFileCollection;
use Shopware\Storefront\Framework\Cookie\CookieProviderInterface;

/**
 * Task 5.2 (Teil A): Der Consent-Eintrag "aichat" hängt in der Gruppe der Komfort-Cookies; Name und
 * Beschreibung kommen aus den Storefront-Snippets des Plugins (de-DE und en-GB).
 */
#[CoversClass(AiChatCookieProvider::class)]
final class AiChatCookieProviderTest extends TestCase
{
    use KernelTestBehaviour;

    private const COMFORT_GROUP = 'cookie.groupComfortFeatures';

    public function testEintragAichatStehtInDerKomfortGruppe(): void
    {
        $provider = self::getContainer()->get(CookieProviderInterface::class);
        self::assertInstanceOf(CookieProviderInterface::class, $provider);

        $groups = Feature::silent('v6.9.0.0', static fn (): array => $provider->getCookieGroups());

        $comfort = array_values(array_filter($groups, static fn (array $group): bool => ($group['snippet_name'] ?? null) === self::COMFORT_GROUP));
        self::assertCount(1, $comfort, 'Es gibt genau eine Gruppe für Komfort-Cookies.');
        $entries = array_values(array_filter(
            $comfort[0]['entries'] ?? [],
            static fn (array $entry): bool => ($entry['cookie'] ?? null) === AiChatCookieProvider::COOKIE_NAME
        ));
        self::assertCount(1, $entries, 'Der Eintrag aichat steht genau einmal in der Komfort-Gruppe.');
        self::assertSame([
            'snippet_name' => AiChatCookieProvider::SNIPPET_NAME,
            'snippet_description' => AiChatCookieProvider::SNIPPET_DESCRIPTION,
            'cookie' => 'aichat',
            'value' => '1',
        ], $entries[0], 'Wert 1, ohne Ablauf (endet mit der Browser-Sitzung), Name und Beschreibung als Snippet.');

        $otherGroups = array_filter($groups, static fn (array $group): bool => ($group['snippet_name'] ?? null) !== self::COMFORT_GROUP);
        self::assertStringNotContainsString('"aichat"', json_encode($otherGroups, \JSON_THROW_ON_ERROR), 'Der Eintrag steht in keiner anderen Gruppe.');
        $youtube = array_filter($comfort[0]['entries'] ?? [], static fn (array $entry): bool => ($entry['cookie'] ?? null) === 'youtube-video');
        self::assertCount(1, $youtube, 'Die Einträge des Cores bleiben erhalten.');
    }

    public function testSnippetsFuerNameUndBeschreibungSindInBeidenSprachenVorhanden(): void
    {
        $collection = self::getContainer()->get(SnippetFileCollection::class);
        self::assertInstanceOf(SnippetFileCollection::class, $collection);

        foreach (['de-DE', 'en-GB'] as $iso) {
            $files = array_values(array_filter(
                $collection->getSnippetFilesByIso($iso),
                static fn (AbstractSnippetFile $file): bool => str_ends_with($file->getPath(), '/snippet/' . $iso . '/storefront.' . $iso . '.json')
                    && str_contains($file->getPath(), 'AiChatPlugin')
            ));
            self::assertCount(1, $files, 'Shopware lädt die Storefront-Snippets des Plugins für ' . $iso . '.');

            $snippets = json_decode((string) file_get_contents($files[0]->getPath()), true, 16, \JSON_THROW_ON_ERROR);
            self::assertIsArray($snippets);
            foreach ([AiChatCookieProvider::SNIPPET_NAME, AiChatCookieProvider::SNIPPET_DESCRIPTION] as $key) {
                $value = $snippets;
                foreach (explode('.', $key) as $part) {
                    $value = \is_array($value) ? ($value[$part] ?? null) : null;
                }
                self::assertIsString($value, 'Snippet ' . $key . ' fehlt für ' . $iso . '.');
                self::assertNotSame('', trim($value), 'Snippet ' . $key . ' ist für ' . $iso . ' nicht leer.');
            }
        }
    }
}
