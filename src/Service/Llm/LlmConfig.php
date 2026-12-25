<?php declare(strict_types=1);

namespace AiChat\Service\Llm;

/** Connection and model settings for an OpenAI-compatible chat completions endpoint. */
final readonly class LlmConfig
{
    public const DEFAULT_TEMPERATURE = 0.2;

    public const DEFAULT_TIMEOUT = 60;

    /**
     * @param string $baseUrl     endpoint base, e.g. https://api.openai.com/v1 (a trailing slash is removed)
     * @param string $apiKey      empty for endpoints without authentication
     * @param float  $temperature 0 to 2
     * @param int    $maxTokens   0 = do not send the "max_tokens" parameter
     * @param int    $timeout     seconds; used as idle timeout and as maximum duration of the whole streamed call
     */
    public function __construct(
        public string $baseUrl,
        public string $apiKey,
        public string $model,
        public float $temperature = self::DEFAULT_TEMPERATURE,
        public int $maxTokens = 0,
        public int $timeout = self::DEFAULT_TIMEOUT,
    ) {
        if (!($temperature >= 0.0 && $temperature <= 2.0)) {
            throw new \InvalidArgumentException('LLM temperature must be between 0 and 2.');
        }
        if ($maxTokens < 0) {
            throw new \InvalidArgumentException('LLM max tokens must not be negative.');
        }
        if ($timeout < 1) {
            throw new \InvalidArgumentException('LLM timeout must be at least 1 second.');
        }
    }
}
