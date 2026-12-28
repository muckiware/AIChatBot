<?php declare(strict_types=1);

namespace AiChat\Service\Embedding;

use AiChat\Service\Logging\EndpointRequestLog;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Calls POST {baseUrl}/embeddings in batches and returns the vectors in input order. Every request gets
 * one log line without content (EndpointRequestLog: host, status, duration, number of inputs).
 */
final readonly class OpenAiCompatibleEmbeddingClient implements EmbeddingClientInterface
{
    public const MAX_ERROR_SNIPPET_CHARS = 200;

    private EndpointRequestLog $requestLog;

    public function __construct(
        private HttpClientInterface $httpClient,
        ?LoggerInterface $logger = null,
    ) {
        $this->requestLog = new EndpointRequestLog($logger ?? new NullLogger());
    }

    public function embed(array $texts, EmbeddingConfig $config): array
    {
        $vectors = [];
        // EmbeddingConfig already rejects values < 1; max() makes that visible to static analysis.
        foreach (array_chunk($texts, max(1, $config->batchSize)) as $batch) {
            array_push($vectors, ...$this->embedBatch($batch, $config));
        }
        $this->assertSameDimension($vectors);

        return $vectors;
    }

    /**
     * @param list<string> $batch
     *
     * @return list<list<float>>
     */
    private function embedBatch(array $batch, EmbeddingConfig $config): array
    {
        $startedAt = hrtime(true);
        $statusCode = 0;
        try {
            $response = $this->httpClient->request('POST', rtrim($config->baseUrl, '/') . '/embeddings', $this->options($batch, $config));
            $statusCode = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw EmbeddingException::connectionFailed($this->redact($e->getMessage(), $config->apiKey));
        } finally {
            $this->requestLog->embedding($config->baseUrl, $statusCode, $startedAt, \count($batch));
        }

        if ($statusCode >= 400) {
            throw EmbeddingException::httpError($statusCode, $this->snippet($body, $config->apiKey));
        }

        return $this->parseVectors($body, \count($batch), $statusCode);
    }

    /**
     * The key goes via "auth_bearer" (not a raw header) so request loggers that dump "headers" never see it.
     *
     * @param list<string> $batch
     *
     * @return array<string, mixed>
     */
    private function options(array $batch, EmbeddingConfig $config): array
    {
        $options = [
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body' => json_encode($this->payload($batch, $config), \JSON_THROW_ON_ERROR),
            'timeout' => $config->timeout,
        ];
        if ($config->apiKey !== '') {
            $options['auth_bearer'] = $config->apiKey;
        }

        return $options;
    }

    /**
     * @param list<string> $batch
     *
     * @return array<string, mixed>
     */
    private function payload(array $batch, EmbeddingConfig $config): array
    {
        $payload = ['model' => $config->model, 'input' => $batch];
        if ($config->dimensions > 0) {
            $payload['dimensions'] = $config->dimensions;
        }

        return $payload;
    }

    /** @return list<list<float>> */
    private function parseVectors(string $body, int $expectedCount, int $statusCode): array
    {
        try {
            $decoded = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw EmbeddingException::invalidResponse('body is not valid JSON', $statusCode);
        }
        $data = \is_array($decoded) ? ($decoded['data'] ?? null) : null;
        if (!\is_array($data) || \count($data) !== $expectedCount) {
            throw EmbeddingException::invalidResponse(\sprintf('expected %d items in "data"', $expectedCount), $statusCode);
        }

        $byIndex = [];
        foreach ($data as $item) {
            [$index, $vector] = $this->parseItem($item, $expectedCount, $statusCode);
            $byIndex[$index] = $vector;
        }
        if (\count($byIndex) !== $expectedCount) {
            throw EmbeddingException::invalidResponse('duplicate "index" values', $statusCode);
        }
        ksort($byIndex);

        return array_values($byIndex);
    }

    /** @return array{int, list<float>} */
    private function parseItem(mixed $item, int $expectedCount, int $statusCode): array
    {
        $index = \is_array($item) ? ($item['index'] ?? null) : null;
        $embedding = \is_array($item) ? ($item['embedding'] ?? null) : null;
        if (!\is_int($index) || $index < 0 || $index >= $expectedCount || !\is_array($embedding) || $embedding === []) {
            throw EmbeddingException::invalidResponse('item without valid "index" and "embedding"', $statusCode);
        }

        $vector = [];
        foreach ($embedding as $value) {
            if (!\is_int($value) && !\is_float($value)) {
                throw EmbeddingException::invalidResponse('embedding contains a non-numeric value', $statusCode);
            }
            $vector[] = (float) $value;
        }

        return [$index, $vector];
    }

    /** @param list<list<float>> $vectors */
    private function assertSameDimension(array $vectors): void
    {
        $lengths = array_unique(array_map(\count(...), $vectors));
        if (\count($lengths) > 1) {
            throw EmbeddingException::invalidResponse(
                'vectors differ in length (' . implode(', ', $lengths) . ')',
                200,
            );
        }
    }

    private function snippet(string $body, string $apiKey): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $this->redact($body, $apiKey)));

        return mb_substr($text, 0, self::MAX_ERROR_SNIPPET_CHARS);
    }

    private function redact(string $text, string $apiKey): string
    {
        return $apiKey === '' ? $text : str_replace($apiKey, '[redacted]', $text);
    }
}
