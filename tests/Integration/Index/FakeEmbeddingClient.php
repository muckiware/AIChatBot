<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Index;

use AiChat\Service\Embedding\EmbeddingClientInterface;
use AiChat\Service\Embedding\EmbeddingConfig;

/** Deterministic embeddings: vector = the first 1024 byte values of the text (+1, never a zero vector). */
final class FakeEmbeddingClient implements EmbeddingClientInterface
{
    public int $calls = 0;

    public ?\Throwable $failWith = null;

    public function embed(array $texts, EmbeddingConfig $config): array
    {
        ++$this->calls;
        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        return array_map(
            static fn (string $text): array => array_map(
                static fn (string $byte): float => (float) (\ord($byte) + 1),
                str_split(str_pad(substr($text, 0, 1024), 1024, "\0"))
            ),
            $texts
        );
    }
}
