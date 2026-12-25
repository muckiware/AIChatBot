<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use AiChat\Service\Llm\LlmToolCall;
use AiChat\Service\Tools\SearchContentTool;
use AiChat\Service\Tools\ToolResult;

/**
 * Handles one tool call of the model within a dialogue turn and appends the tool message:
 * unknown tool or invalid JSON → error result; the same call (name and decoded arguments) again →
 * the earlier result with a note, not executed; search_content more than twice → error result;
 * otherwise executed, with a products or citations event.
 */
final class ToolCallHandler
{
    public const MAX_SEARCH_CONTENT_CALLS = 2;

    public const DUPLICATE_NOTE = 'already requested in this turn';

    public const INVALID_ARGUMENTS = 'Arguments must be a valid JSON object.';

    public const SEARCH_CONTENT_LIMIT = 'search_content was already called twice in this turn. Do not search again; answer from the sections you already have.';

    public function handle(AgentRun $run, LlmToolCall $call): void
    {
        $tool = $run->tool($call->name);
        $arguments = self::decode($call->argumentsJson);
        if ($tool === null || $arguments === null) {
            $error = $tool === null ? \sprintf('Unknown tool "%s".', $call->name) : self::INVALID_ARGUMENTS;
            $run->addToolMessage($call, ToolResult::fromError($error));

            return;
        }

        $key = $call->name . "\0" . serialize(self::canonical($arguments));
        $earlier = $run->executedResult($key);
        if ($earlier !== null) {
            $run->addToolMessage($call, $earlier, self::DUPLICATE_NOTE);

            return;
        }

        if ($call->name === SearchContentTool::NAME && $run->executionCount(SearchContentTool::NAME) >= self::MAX_SEARCH_CONTENT_CALLS) {
            $run->addToolMessage($call, ToolResult::fromError(self::SEARCH_CONTENT_LIMIT));

            return;
        }

        $result = $run->executor->execute($tool, $arguments);
        $run->recordExecution($key, $call->name, $result);
        $event = ToolResultEvents::fromResult($call->name, $result);
        if ($event !== null) {
            $run->sink->emit($event);
        }
        $run->addToolMessage($call, $result);
    }

    /**
     * Arguments as a JSON object (after trim); null for invalid JSON, scalars and non-empty lists.
     *
     * @return array<array-key, mixed>|null
     */
    private static function decode(string $json): ?array
    {
        try {
            $decoded = json_decode(trim($json), true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!\is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return null;
        }

        return $decoded;
    }

    /**
     * Object keys sorted at every level, so the order of the keys does not matter for duplicates.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function canonical(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, \SORT_STRING);
        }

        return array_map(static fn (mixed $item): mixed => \is_array($item) ? self::canonical($item) : $item, $value);
    }
}
