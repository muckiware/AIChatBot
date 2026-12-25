<?php declare(strict_types=1);

namespace AiChat\Service\Llm;

/** One tool call requested by the model; argumentsJson is the raw (possibly empty or invalid) JSON string. */
final readonly class LlmToolCall
{
    public function __construct(
        public string $id,
        public string $name,
        public string $argumentsJson,
    ) {
    }
}
