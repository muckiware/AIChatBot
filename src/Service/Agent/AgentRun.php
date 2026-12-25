<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use AiChat\Service\Llm\LlmResult;
use AiChat\Service\Llm\LlmToolCall;
use AiChat\Service\Tools\ToolInterface;
use AiChat\Service\Tools\ToolResult;

/**
 * State of one dialogue turn inside AgentLoop: messages for the model, answer text so far, executed
 * tools, token usage and the counters for the limits. Created per turn, never shared.
 */
final class AgentRun
{
    private const JSON_FLAGS = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PRESERVE_ZERO_FRACTION;

    private const UNENCODABLE_RESULT = '{"error":"Tool result could not be encoded."}';

    /** @var list<array<string, mixed>> */
    public array $messages;

    public string $text = '';

    /** @var list<string> names of the executed tools in order of execution */
    public array $toolNames = [];

    public int $modelCalls = 0;

    /** Tool results in a row that were empty or errors. */
    public int $emptyResultsInARow = 0;

    public float $deadline = \INF;

    private int $promptTokens = 0;

    private int $completionTokens = 0;

    /** @var array<string, ToolResult> call key => result of the execution */
    private array $executed = [];

    /** @var array<string, ToolInterface> */
    private array $tools = [];

    public function __construct(
        public readonly AgentRequest $request,
        public readonly Prompt $prompt,
        public readonly ToolExecutorInterface $executor,
        public readonly AgentEventSink $sink,
    ) {
        $this->messages = $prompt->messages;
        foreach ($request->tools as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    public function tool(string $name): ?ToolInterface
    {
        return $this->tools[$name] ?? null;
    }

    public function addUsage(LlmResult $result): void
    {
        $this->promptTokens += $result->promptTokens;
        $this->completionTokens += $result->completionTokens;
    }

    public function usedTokens(): int
    {
        return $this->promptTokens + $this->completionTokens;
    }

    /** @return array{promptTokens: int, completionTokens: int} */
    public function usage(): array
    {
        return ['promptTokens' => $this->promptTokens, 'completionTokens' => $this->completionTokens];
    }

    /** Assistant message with the tool calls of a model call; text before the calls is kept. */
    public function addAssistantMessage(LlmResult $result): void
    {
        $this->messages[] = [
            'role' => 'assistant',
            'content' => $result->content,
            'tool_calls' => array_map(static fn (LlmToolCall $call): array => [
                'id' => $call->id,
                'type' => 'function',
                'function' => ['name' => $call->name, 'arguments' => $call->argumentsJson],
            ], $result->toolCalls),
        ];
    }

    /** Tool message for the model: data as data, errors as {error}; counts empty and failed results in a row. */
    public function addToolMessage(LlmToolCall $call, ToolResult $result, ?string $note = null): void
    {
        $payload = $result->error !== null ? ['error' => $result->error] : $result->data;
        if ($note !== null) {
            $payload['note'] = $note;
        }

        $content = $payload === [] ? '{}' : json_encode($payload, self::JSON_FLAGS);
        $this->messages[] = ['role' => 'tool', 'tool_call_id' => $call->id, 'content' => $content === false ? self::UNENCODABLE_RESULT : $content];

        $this->emptyResultsInARow = $result->error !== null || $result->isEmpty ? $this->emptyResultsInARow + 1 : 0;
    }

    public function executedResult(string $key): ?ToolResult
    {
        return $this->executed[$key] ?? null;
    }

    public function recordExecution(string $key, string $toolName, ToolResult $result): void
    {
        $this->executed[$key] = $result;
        $this->toolNames[] = $toolName;
    }

    public function executionCount(string $toolName): int
    {
        return \count(array_keys($this->toolNames, $toolName, true));
    }
}
