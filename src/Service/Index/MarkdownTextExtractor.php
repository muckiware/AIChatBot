<?php declare(strict_types=1);

namespace AiChat\Service\Index;

/**
 * Turns an uploaded Markdown or text file into plain-text sections, like the CMS
 * extractor: every line with a #-prefix (outside code fences) starts a section,
 * text before the first heading becomes a section without heading. Markdown
 * markup is removed with simple patterns; this is not a full Markdown parser.
 */
final class MarkdownTextExtractor
{
    public const SLOT_MARKDOWN = 'markdown';
    public const SLOT_TEXT = 'text';

    private const HEADING = '/^\s{0,3}#{1,6}\s+(.*?)(?:\s+#+)?\s*$/u';
    private const FENCE = '/^\s{0,3}(```|~~~)/';

    /** @var array<string, string> pattern => replacement, applied in this order */
    private const INLINE = [
        '/!\[([^\]]*)\]\([^)]*\)/u' => '$1',
        '/\[([^\]]+)\]\([^)]*\)/u' => '$1',
        '/\[([^\]]+)\]\[[^\]]*\]/u' => '$1',
        '/`([^`]*)`/u' => '$1',
        '/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/u' => '$2',
        '/~~(?=\S)(.+?)(?<=\S)~~/u' => '$1',
        '/(?<![\w*])\*(?=\S)(.+?)(?<=\S)\*(?![\w*])/u' => '$1',
        '/(?<![\w_])_(?=\S)(.+?)(?<=\S)_(?![\w_])/u' => '$1',
    ];

    /** @var array<string, string> line-level markup: rules, quotes, list markers */
    private const LINE = [
        '/^\s{0,3}([-*_])(\s*\1){2,}\s*$/u' => '',
        '/^\s*>\s?/u' => '',
        '/^\s*(?:[-*+]|\d+[.)])\s+/u' => '',
    ];

    /** @return list<ExtractedSection> */
    public function extract(string $markdown): array
    {
        $parts = [];
        $heading = '';
        $lines = [];
        $inFence = false;
        foreach (self::lines($markdown) as $line) {
            if (preg_match(self::FENCE, $line) === 1) {
                $inFence = !$inFence;
                continue;
            }
            if (!$inFence && preg_match(self::HEADING, $line, $match) === 1) {
                $parts[] = [$heading, $lines];
                $heading = trim(self::inline($match[1]));
                $lines = [];
                continue;
            }
            $lines[] = $inFence ? $line : self::inline((string) preg_replace(array_keys(self::LINE), self::LINE, $line));
        }
        $parts[] = [$heading, $lines];

        return self::sections($parts, self::SLOT_MARKDOWN);
    }

    /** @return list<ExtractedSection> a single section without heading, or none for empty text */
    public function plain(string $text): array
    {
        return self::sections([['', self::lines($text)]], self::SLOT_TEXT);
    }

    /** @return list<string> lines without BOM and line endings */
    private static function lines(string $text): array
    {
        $text = str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text;

        return preg_split('/\R/u', $text) ?: [];
    }

    private static function inline(string $text): string
    {
        return (string) preg_replace(array_keys(self::INLINE), self::INLINE, strip_tags($text));
    }

    /**
     * @param list<array{string, list<string>}> $parts heading and raw lines
     *
     * @return list<ExtractedSection> sections with text only
     */
    private static function sections(array $parts, string $slotType): array
    {
        $sections = [];
        foreach ($parts as [$heading, $lines]) {
            $text = implode("\n", array_map('rtrim', $lines));
            $text = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
            if ($text !== '') {
                $sections[] = new ExtractedSection($heading, $text, $slotType, \count($sections), 0);
            }
        }

        return $sections;
    }
}
