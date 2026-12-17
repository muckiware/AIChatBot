<?php declare(strict_types=1);

namespace AiChat\Service\Index;

use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\CmsPageEntity;

/**
 * Turns the static text slots of a CMS page into plain-text sections. Each heading
 * (h1–h6) starts a new section; mapped fields (e.g. category.description) are not
 * static text and are skipped. Listing, product and navigation slots carry no
 * indexable text and are skipped as well.
 */
final class CmsTextExtractor
{
    /** Slot type => config field names that hold static text. */
    public const TEXT_FIELDS = [
        'text' => ['content'],
        'text-two-column' => ['left', 'right'],
    ];

    /**
     * @return list<ExtractedSection>
     */
    public function extract(CmsPageEntity $page): array
    {
        $sections = [];
        $sectionsCollection = $page->getSections();
        if ($sectionsCollection === null) {
            return $sections;
        }

        $sectionEntities = $sectionsCollection->getElements();
        usort($sectionEntities, static fn (CmsSectionEntity $a, CmsSectionEntity $b): int => $a->getPosition() <=> $b->getPosition());

        foreach ($sectionEntities as $section) {
            $blocks = $section->getBlocks()?->getElements() ?? [];
            usort($blocks, static fn ($a, $b): int => $a->getPosition() <=> $b->getPosition());

            foreach ($blocks as $block) {
                foreach ($block->getSlots()?->getElements() ?? [] as $slot) {
                    $fields = self::TEXT_FIELDS[$slot->getType()] ?? null;
                    $config = $slot->getConfig() ?? [];
                    if ($fields === null || $config === []) {
                        continue;
                    }

                    foreach ($fields as $field) {
                        $value = $config[$field] ?? null;
                        if (!\is_array($value) || ($value['source'] ?? 'static') !== 'static' || !\is_string($value['value'] ?? null)) {
                            continue;
                        }
                        foreach ($this->splitAtHeadings($value['value']) as $part) {
                            $sections[] = new ExtractedSection(
                                $part['heading'],
                                $part['text'],
                                $slot->getType(),
                                $section->getPosition(),
                                $block->getPosition(),
                            );
                        }
                    }
                }
            }
        }

        return $sections;
    }

    /**
     * Converts an HTML fragment to text and splits it at heading boundaries.
     * Text before the first heading becomes a section without heading.
     *
     * @return list<array{heading: string, text: string}>
     */
    private function splitAtHeadings(string $html): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', \LIBXML_HTML_NOIMPLIED | \LIBXML_HTML_NODEFDTD);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $parts = [];
        $current = ['heading' => '', 'text' => ''];
        $body = $document->getElementsByTagName('body')->item(0) ?? $document->documentElement;
        if ($body !== null) {
            $this->walk($body, $parts, $current);
        }
        $parts[] = $current;

        return array_values(array_map(
            static fn (array $part): array => ['heading' => trim($part['heading']), 'text' => self::normalize($part['text'])],
            array_filter($parts, static fn (array $part): bool => trim($part['text']) !== '' || trim($part['heading']) !== ''),
        ));
    }

    /**
     * @param list<array{heading: string, text: string}> $parts
     * @param array{heading: string, text: string}       $current
     */
    private function walk(\DOMNode $node, array &$parts, array &$current): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $current['text'] .= $child->textContent;
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower((string) $child->tagName);
            if (\in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
                $parts[] = $current;
                $current = ['heading' => trim($child->textContent), 'text' => ''];
                continue;
            }

            $this->walk($child, $parts, $current);

            if (\in_array($tag, ['p', 'div', 'li', 'br', 'tr', 'section', 'article', 'header', 'footer'], true)) {
                $current['text'] .= "\n\n";
            } elseif (\in_array($tag, ['td', 'th'], true)) {
                $current['text'] .= ' ';
            }
        }
    }

    private static function normalize(string $text): string
    {
        $text = str_replace("\u{A0}", ' ', $text);
        $text = preg_replace("/[ \t\x{0B}\x{0C}\r]+/u", ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }
}
