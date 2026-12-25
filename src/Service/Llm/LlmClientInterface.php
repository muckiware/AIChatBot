<?php declare(strict_types=1);

namespace AiChat\Service\Llm;

/** Streams one chat model call and returns the assembled answer, tool calls and token usage. */
interface LlmClientInterface
{
    /**
     * @param list<array<string, mixed>> $messages chat messages in the OpenAI format (role, content, tool_calls, tool_call_id)
     * @param list<array<string, mixed>> $tools    tool definitions in the OpenAI format ({type: function, function: {name, description, parameters}}); empty = no tools
     * @param callable(string): void     $onToken  called with every non-empty text fragment, in stream order
     *
     * @throws LlmException on HTTP status >= 400, transport errors and timeouts (also in the middle of the stream)
     */
    public function stream(LlmConfig $config, array $messages, array $tools, callable $onToken): LlmResult;
}
