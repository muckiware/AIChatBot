<?php declare(strict_types=1);

namespace AiChat\Service\Retrieval;

/** One retrieved chunk with its source document and similarity score. */
final readonly class VectorHit
{
    public function __construct(
        public string $chunkId,
        public string $documentId,
        public string $title,
        public string $url,
        public string $heading,
        public string $content,
        public float $score,
    ) {
    }
}
