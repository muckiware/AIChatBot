<?php declare(strict_types=1);

namespace AiChat\Service\Index;

/**
 * Splits an extracted section at paragraph boundaries. A chunk never exceeds the
 * character limit; long paragraphs are cut with an overlap. The heading is
 * metadata of every chunk and is never mixed into the chunk text.
 */
final class Chunker
{
    public const MAX_CHARS = 2400;
    public const OVERLAP_CHARS = 200;
    private const CHARS_PER_TOKEN = 4;

    /**
     * @return list<Chunk>
     */
    public function chunk(ExtractedSection $section): array
    {
        $paragraphs = preg_split("/\n{2,}/u", $section->text) ?: [];
        $paragraphs = array_values(array_filter(array_map('trim', $paragraphs), static fn (string $p): bool => $p !== ''));

        $chunks = [];
        $buffer = '';
        $position = 0;
        foreach ($paragraphs as $paragraph) {
            if (\strlen($paragraph) > self::MAX_CHARS) {
                // Cut pieces already overlap by OVERLAP_CHARS; a piece fills the limit on its own.
                foreach ($this->cut($paragraph) as $piece) {
                    if ($buffer !== '') {
                        $chunks[] = self::make($buffer, $section->heading, $position++);
                    }
                    $buffer = $piece;
                }
                continue;
            }

            if ($buffer !== '' && \strlen($buffer) + \strlen($paragraph) + 2 > self::MAX_CHARS) {
                $chunks[] = self::make($buffer, $section->heading, $position++);
                $tail = self::overlapTail($buffer);
                $buffer = ($tail !== '' && \strlen($tail) + \strlen($paragraph) + 2 <= self::MAX_CHARS) ? $tail : '';
            }

            $buffer .= ($buffer === '' ? '' : "\n\n") . $paragraph;
        }

        if (trim($buffer) !== '') {
            $chunks[] = self::make($buffer, $section->heading, $position);
        }

        return $chunks;
    }

    /** @return list<string> */
    private function cut(string $paragraph): array
    {
        $pieces = [];
        $length = \strlen($paragraph);
        for ($offset = 0; $offset < $length; $offset += self::MAX_CHARS - self::OVERLAP_CHARS) {
            $pieces[] = substr($paragraph, $offset, self::MAX_CHARS);
        }

        return $pieces;
    }

    private static function overlapTail(string $buffer): string
    {
        if (\strlen($buffer) <= self::OVERLAP_CHARS) {
            return '';
        }

        return substr($buffer, -self::OVERLAP_CHARS);
    }

    private static function make(string $text, string $heading, int $position): Chunk
    {
        $text = trim($text);

        return new Chunk($text, $heading, $position, (int) ceil(mb_strlen($text) / self::CHARS_PER_TOKEN));
    }
}
