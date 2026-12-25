<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Agent;

use AiChat\Service\Llm\LlmClientInterface;
use AiChat\Service\Llm\LlmConfig;
use AiChat\Service\Llm\LlmException;
use AiChat\Service\Llm\LlmResult;

/** Plays scripted model calls in order and records the messages of every call. */
final class ScriptedLlmClient implements LlmClientInterface
{
    /** @var list<array{messages: list<array<string, mixed>>, tools: list<array<string, mixed>>}> */
    public array $calls = [];

    public int $deliveredFragments = 0;

    /**
     * @param list<ScriptedStep|LlmException> $steps
     */
    public function __construct(private array $steps)
    {
    }

    public function stream(LlmConfig $config, array $messages, array $tools, callable $onToken): LlmResult
    {
        $this->calls[] = ['messages' => $messages, 'tools' => $tools];
        $step = array_shift($this->steps) ?? throw new \LogicException('No scripted model call left.');
        if ($step instanceof LlmException) {
            throw $step;
        }

        foreach ($step->fragments as $index => $fragment) {
            if ($step->beforeFragment !== null) {
                ($step->beforeFragment)($index);
            }
            ++$this->deliveredFragments;
            $onToken($fragment);
        }
        if ($step->afterStream !== null) {
            ($step->afterStream)();
        }

        $content = $step->fragments === [] ? null : implode('', $step->fragments);
        $finishReason = $step->toolCalls === [] ? 'stop' : 'tool_calls';

        return new LlmResult($content, $step->toolCalls, $step->promptTokens, $step->completionTokens, $finishReason);
    }
}
