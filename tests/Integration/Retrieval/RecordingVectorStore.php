<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Retrieval;

use AiChat\Service\Retrieval\VectorStoreInterface;

/** Delegates to the real store and records the language of every search. */
final class RecordingVectorStore implements VectorStoreInterface
{
    /** @var list<string> */
    public array $searchedLanguageIds = [];

    public function __construct(private readonly VectorStoreInterface $inner)
    {
    }

    public function replaceDocument(string $documentId, array $chunks, array $vectors): void
    {
        $this->inner->replaceDocument($documentId, $chunks, $vectors);
    }

    public function search(string $salesChannelId, string $languageId, array $queryVector, int $limit, float $minScore): array
    {
        $this->searchedLanguageIds[] = $languageId;

        return $this->inner->search($salesChannelId, $languageId, $queryVector, $limit, $minScore);
    }
}
