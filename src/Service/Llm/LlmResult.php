<?php declare(strict_types=1);

namespace AiChat\Service\Llm;

/** Assembled outcome of one streamed chat model call. */
final readonly class LlmResult
{
    /**
     * @param string|null       $content      text answer; null if the stream had no text fragment
     * @param list<LlmToolCall> $toolCalls    ordered by the tool call index of the stream
     * @param string            $finishReason e.g. "stop", "tool_calls", "length"; empty if the endpoint sent none
     */
    public function __construct(
        public ?string $content,
        public array $toolCalls,
        public int $promptTokens,
        public int $completionTokens,
        public string $finishReason,
    ) {
    }
}
