<?php declare(strict_types=1);

namespace AiChat\Service\Index;

/** Result of an uploaded document ingestion (ids hex, storage path relative to the project root). */
final readonly class IngestedDocument
{
    public function __construct(
        public string $documentId,
        public string $title,
        public int $chunkCount,
        public string $storagePath,
    ) {
    }
}
