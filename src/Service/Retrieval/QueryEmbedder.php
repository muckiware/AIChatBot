<?php declare(strict_types=1);

namespace AiChat\Service\Retrieval;

use AiChat\Service\Embedding\EmbeddingClientInterface;
use AiChat\Service\Embedding\EmbeddingException;
use AiChat\Service\Settings\EmbeddingConfigProvider;

/**
 * Embeds a search question with the endpoint and model of the index (D5): one request, one vector.
 */
final class QueryEmbedder
{
    public function __construct(
        private readonly EmbeddingClientInterface $embeddingClient,
        private readonly EmbeddingConfigProvider $embeddingConfigProvider,
    ) {
    }

    /**
     * @throws \DomainException  when no embedding endpoint is configured
     * @throws EmbeddingException when the request fails or does not return exactly one vector of the
     *                            configured length (any non-empty length if no dimensions are configured)
     *
     * @return list<float>
     */
    public function embed(string $query, string $salesChannelId): array
    {
        $config = $this->embeddingConfigProvider->forSalesChannel($salesChannelId);
        $vectors = $this->embeddingClient->embed([$query], $config);

        $vector = \count($vectors) === 1 ? $vectors[0] : [];
        if ($vector === [] || ($config->dimensions > 0 && \count($vector) !== $config->dimensions)) {
            throw EmbeddingException::invalidResponse('expected one query vector of the configured length', 0);
        }

        return $vector;
    }
}
