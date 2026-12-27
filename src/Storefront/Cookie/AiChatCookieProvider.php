<?php declare(strict_types=1);

namespace AiChat\Storefront\Cookie;

use Shopware\Storefront\Framework\Cookie\CookieProviderInterface;

/**
 * Adds the consent entry "aichat" (value 1, no expiration = ends with the browser session) to the
 * cookie group for comfort features ("cookie.groupComfortFeatures"); name and description are
 * storefront snippets of the plugin. Registered as decorator of CookieProviderInterface (services.xml).
 *
 * 6.6: the decorator is the way plugins add cookies. 6.7: CookieProviderInterface is deprecated
 * (removal in 6.9, replacement Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent); the core
 * cookie provider still reads the decorated legacy provider and converts its groups
 * (Shopware\Core\Content\Cookie\Service\CookieProvider::convertLegacyCookies()). Switch to the event
 * before supporting 6.9.
 *
 * Needs shopware/storefront: without it the decoration is dropped (decoration-on-invalid="ignore").
 */
final readonly class AiChatCookieProvider implements CookieProviderInterface
{
    public const COOKIE_NAME = 'aichat';

    public const COMFORT_GROUP = 'cookie.groupComfortFeatures';

    public const SNIPPET_NAME = 'aiChat.cookie.name';

    public const SNIPPET_DESCRIPTION = 'aiChat.cookie.description';

    public function __construct(private CookieProviderInterface $inner)
    {
    }

    /**
     * The array shape is typed differently in 6.6 (array<string|int, mixed>) and 6.7 (list of
     * CookieGroupArray), so the groups are checked at runtime.
     */
    public function getCookieGroups(): array
    {
        $groups = $this->inner->getCookieGroups();
        foreach ($groups as $index => $group) {
            if (!\is_array($group) || ($group['snippet_name'] ?? null) !== self::COMFORT_GROUP) {
                continue;
            }
            $entries = $group['entries'] ?? [];
            $group['entries'] = [...(\is_array($entries) ? array_values($entries) : []), self::entry()];
            $groups[$index] = $group;

            return $groups;
        }

        $groups[] = ['snippet_name' => self::COMFORT_GROUP, 'entries' => [self::entry()]];

        return $groups;
    }

    /** @return array{snippet_name: string, snippet_description: string, cookie: string, value: string} */
    private static function entry(): array
    {
        return [
            'snippet_name' => self::SNIPPET_NAME,
            'snippet_description' => self::SNIPPET_DESCRIPTION,
            'cookie' => self::COOKIE_NAME,
            'value' => '1',
        ];
    }
}
