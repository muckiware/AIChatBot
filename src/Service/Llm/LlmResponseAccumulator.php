<?php declare(strict_types=1);

namespace AiChat\Service\Llm;

/**
 * Assembles the decoded chunks of one streamed chat completion (first choice) into an LlmResult:
 * text fragments, tool call fragments by index, finish reason and usage. One instance per stream.
 */
final class LlmResponseAccumulator
{
    private ?string $content = null;

    /** @var array<int, array{id: string, name: string, arguments: string}> */
    private array $toolCalls = [];

    private string $finishReason = '';

    private int $promptTokens = 0;

    private int $completionTokens = 0;

    /**
     * @param array<array-key, mixed> $chunk
     * @param callable(string): void  $onToken
     */
    public function add(array $chunk, callable $onToken): void
    {
        $this->addUsage($chunk['usage'] ?? null);

        $choices = $chunk['choices'] ?? null;
        $choice = \is_array($choices) ? (array_values($choices)[0] ?? null) : null;
        if (!\is_array($choice)) {
            return;
        }

        $finishReason = $choice['finish_reason'] ?? null;
        if (\is_string($finishReason) && $finishReason !== '') {
            $this->finishReason = $finishReason;
        }

        $delta = $choice['delta'] ?? null;
        if (\is_array($delta)) {
            $this->addContent($delta, $onToken);
            $this->addToolCalls($delta['tool_calls'] ?? null);
        }
    }

    public function result(): LlmResult
    {
        ksort($this->toolCalls);
        $toolCalls = [];
        foreach ($this->toolCalls as $index => $call) {
            $id = $call['id'] !== '' ? $call['id'] : 'call_' . $index;
            $toolCalls[] = new LlmToolCall($id, $call['name'], $call['arguments']);
        }

        return new LlmResult($this->content, $toolCalls, $this->promptTokens, $this->completionTokens, $this->finishReason);
    }

    /**
     * Fragments with reasoning text ("reasoning_content", "reasoning") are not part of the answer.
     *
     * @param array<array-key, mixed> $delta
     * @param callable(string): void  $onToken
     */
    private function addContent(array $delta, callable $onToken): void
    {
        $content = $delta['content'] ?? null;
        if (!\is_string($content) || $content === '' || self::hasReasoning($delta)) {
            return;
        }

        $this->content = ($this->content ?? '') . $content;
        $onToken($content);
    }

    /** @param array<array-key, mixed> $delta */
    private static function hasReasoning(array $delta): bool
    {
        foreach (['reasoning_content', 'reasoning'] as $key) {
            if (\is_string($delta[$key] ?? null) && $delta[$key] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * id and name come with the first fragment of a call, arguments in several parts.
     * Without "index" the position inside the fragment list is used.
     */
    private function addToolCalls(mixed $fragments): void
    {
        if (!\is_array($fragments)) {
            return;
        }

        foreach (array_values($fragments) as $position => $fragment) {
            if (!\is_array($fragment)) {
                continue;
            }
            $index = \is_int($fragment['index'] ?? null) ? $fragment['index'] : $position;
            $function = \is_array($fragment['function'] ?? null) ? $fragment['function'] : [];
            $this->addToolCallFragment($index, $fragment['id'] ?? null, $function);
        }
    }

    /** @param array<array-key, mixed> $function */
    private function addToolCallFragment(int $index, mixed $id, array $function): void
    {
        $call = $this->toolCalls[$index] ?? ['id' => '', 'name' => '', 'arguments' => ''];
        if ($call['id'] === '' && \is_string($id)) {
            $call['id'] = $id;
        }
        if ($call['name'] === '' && \is_string($function['name'] ?? null)) {
            $call['name'] = $function['name'];
        }
        if (\is_string($function['arguments'] ?? null)) {
            $call['arguments'] .= $function['arguments'];
        }
        $this->toolCalls[$index] = $call;
    }

    private function addUsage(mixed $usage): void
    {
        if (!\is_array($usage)) {
            return;
        }

        $this->promptTokens = \is_int($usage['prompt_tokens'] ?? null) ? $usage['prompt_tokens'] : $this->promptTokens;
        $this->completionTokens = \is_int($usage['completion_tokens'] ?? null) ? $usage['completion_tokens'] : $this->completionTokens;
    }
}
