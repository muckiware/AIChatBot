<?php declare(strict_types=1);

namespace AiChat\Service\Llm;

/**
 * Chat model call failed; statusCode is the HTTP status, or 0 for transport errors and timeouts.
 * Messages are already redacted (no API key) by the caller.
 */
final class LlmException extends \RuntimeException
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
        return new self(\sprintf('LLM request failed with HTTP %d: %s', $statusCode, $responseSnippet), $statusCode);
    }

    /** The body is left out on purpose: it is the model's answer and may echo customer text. */
    public static function notStreamed(int $statusCode): self
    {
        return new self(\sprintf('LLM endpoint answered HTTP %d with a JSON response instead of a stream', $statusCode), $statusCode);
    }

    public static function connectionFailed(string $reason): self
    {
        return new self('LLM request failed (connection error): ' . $reason, 0);
    }

    public static function streamFailed(string $reason): self
    {
        return new self('LLM stream aborted: ' . $reason, 0);
    }

    public static function invalidRequest(string $reason): self
    {
        return new self('LLM request could not be built: ' . $reason, 0);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
