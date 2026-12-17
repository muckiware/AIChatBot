<?php declare(strict_types=1);

namespace AiChat\Service\Index;

/** Title, chunks and content hash of a document about to be stored. */
final readonly class DocumentContent
{
    /**
     * @param list<Chunk> $chunks positions are unique within the document
     */
    public function __construct(
        public string $title,
        public array $chunks,
        public string $contentHash,
    ) {
    }

    /** @return list<string> */
    public function texts(): array
    {
        return array_map(static fn (Chunk $chunk): string => $chunk->content, $this->chunks);
    }
}
