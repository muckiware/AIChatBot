<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Agent;

use AiChat\Service\Llm\LlmToolCall;

/** One scripted model call: text fragments, tool calls, token usage and optional clock hooks. */
final readonly class ScriptedStep
{
    /**
     * @param list<string>                $fragments
     * @param list<LlmToolCall>           $toolCalls
     * @param (\Closure(int): void)|null  $beforeFragment called with the index before a fragment is delivered
     * @param (\Closure(): void)|null     $afterStream    called after all fragments, before the result is returned
     */
    public function __construct(
        public array $fragments,
        public array $toolCalls = [],
        public int $promptTokens = 10,
        public int $completionTokens = 5,
        public ?\Closure $beforeFragment = null,
        public ?\Closure $afterStream = null,
    ) {
    }

    public static function text(string ...$fragments): self
    {
        return new self(array_values($fragments));
    }

    public static function toolCall(string $id, string $name, string $argumentsJson): self
    {
        return new self([], [new LlmToolCall($id, $name, $argumentsJson)]);
    }
}
