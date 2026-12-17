<?php declare(strict_types=1);

namespace AiChat\Service\Embedding;

/** Turns texts into embedding vectors via an external embedding service. */
interface EmbeddingClientInterface
{
    /**
     * @param list<string> $texts
     *
     * @throws EmbeddingException
     *
     * @return list<list<float>> vectors in the order of the inputs
     */
    public function embed(array $texts, EmbeddingConfig $config): array;
}
