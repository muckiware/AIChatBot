<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

/**
 * Shop texts (e.g. product descriptions) as plain text for the model: tags removed (block boundaries
 * become spaces, script/style content dropped), HTML entities decoded, whitespace collapsed, trimmed and
 * cut to a maximum number of characters at the last word boundary.
 */
final class HtmlToPlainText
{
    private const BLOCK_TAGS = '/<\s*\/?\s*(?:br|p|div|li|ul|ol|tr|td|th|table|h[1-6]|blockquote|section|article|hr|dd|dt)\b[^>]*>/i';

    private const DROPPED_CONTENT = '/<(script|style)\b[^>]*>.*?<\/\1\s*>/is';

    public static function convert(string $html, int $maxLength): string
    {
        $text = (string) preg_replace(self::DROPPED_CONTENT, ' ', $html);
        $text = (string) preg_replace(self::BLOCK_TAGS, ' ', $text);
        $text = html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        // \s does not cover the no-break space (&nbsp;) without the u modifier.
        $text = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $text));

        return self::cut($text, $maxLength);
    }

    private static function cut(string $text, int $maxLength): string
    {
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        $cut = mb_substr($text, 0, $maxLength);
        if (mb_substr($text, $maxLength, 1) === ' ') {
            return rtrim($cut);
        }

        $lastSpace = mb_strrpos($cut, ' ');

        return $lastSpace === false ? $cut : rtrim(mb_substr($cut, 0, $lastSpace));
    }
}
