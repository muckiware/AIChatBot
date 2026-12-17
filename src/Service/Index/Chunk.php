<?php declare(strict_types=1);

namespace AiChat\Service\Index;

/** A retrievable text piece with its vector stored alongside. */
final readonly class Chunk
{
    public function __construct(
        public string $content,
        public string $heading,
        public int $position,
        public int $tokenEstimate,
    ) {
    }
}
