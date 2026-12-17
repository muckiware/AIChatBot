<?php declare(strict_types=1);

namespace AiChat\Service\Embedding;

/** Connection and model settings for an OpenAI-compatible embeddings endpoint. */
final readonly class EmbeddingConfig
{
    /**
     * @param string $baseUrl    endpoint base without trailing slash, e.g. https://api.openai.com/v1
     * @param string $apiKey     empty for endpoints without authentication
     * @param int    $dimensions 0 = do not send the "dimensions" parameter
     * @param int    $timeout    request timeout in seconds, sent with every batch request
     */
    public function __construct(
        public string $baseUrl,
        public string $apiKey,
        public string $model,
        public int $dimensions,
        public int $batchSize = 16,
        public int $timeout = 30,
    ) {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Embedding batch size must be at least 1.');
        }
        if ($timeout < 1) {
            throw new \InvalidArgumentException('Embedding timeout must be at least 1 second.');
        }
        if ($dimensions < 0) {
            throw new \InvalidArgumentException('Embedding dimensions must not be negative.');
        }
    }
}
