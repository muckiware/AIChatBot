<?php declare(strict_types=1);

namespace AiChat\Service\Embedding;

/** Embedding request failed; statusCode is the HTTP status or 0 for connection errors. */
final class EmbeddingException extends \RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $statusCode = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    public static function httpError(int $statusCode, string $responseSnippet): self
    {
        return new self(\sprintf('Embedding request failed with HTTP %d: %s', $statusCode, $responseSnippet), $statusCode);
    }

    public static function connectionFailed(string $reason): self
    {
        return new self('Embedding request failed (connection error): ' . $reason, 0);
    }

    public static function invalidResponse(string $reason, int $statusCode): self
    {
        return new self('Embedding response is invalid: ' . $reason, $statusCode);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
