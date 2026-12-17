<?php declare(strict_types=1);

namespace AiChat\Service\Index;

/** One text run of a CMS page, split at heading boundaries. */
final readonly class ExtractedSection
{
    public function __construct(
        public string $heading,
        public string $text,
        public string $slotType,
        public int $sectionPosition,
        public int $blockPosition,
    ) {
    }
}
