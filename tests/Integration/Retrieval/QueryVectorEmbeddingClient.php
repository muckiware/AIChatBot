<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Retrieval;

use AiChat\Service\Embedding\EmbeddingClientInterface;
use AiChat\Service\Embedding\EmbeddingConfig;

/** Returns a preset vector for every text (the search question) and counts the requests. */
final class QueryVectorEmbeddingClient implements EmbeddingClientInterface
{
    public int $calls = 0;

    /** @var list<int> number of texts per request */
    public array $textCounts = [];

    /**
     * @param list<float> $vector
     */
    public function __construct(public array $vector)
    {
    }

    public function embed(array $texts, EmbeddingConfig $config): array
    {
        ++$this->calls;
        $this->textCounts[] = \count($texts);

        return array_map(fn (string $text): array => $this->vector, $texts);
    }
}
