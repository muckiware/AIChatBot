<?php declare(strict_types=1);

namespace AiChat\Service\Settings;

/**
 * Rule for the setting contactUrl: a web address (https:// or http:// with host) or a mailto: address
 * with an @. Anything else counts as not set (''), so the prompt never names an arbitrary value.
 */
final class ContactUrl
{
    public static function normalize(mixed $value): string
    {
        if (!\is_string($value)) {
            return '';
        }

        $url = trim($value);
        if (preg_match('/^mailto:[^@\s]+@[^@\s]+$/i', $url) === 1) {
            return $url;
        }
        if (preg_match('#^https?://#i', $url) !== 1 || filter_var($url, \FILTER_VALIDATE_URL) === false) {
            return '';
        }

        return \is_string(parse_url($url, \PHP_URL_HOST)) ? $url : '';
    }
}
