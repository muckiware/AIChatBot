<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

use AiChat\Service\Llm\LlmClientInterface;
use AiChat\Service\Llm\LlmConfig;
use AiChat\Service\Llm\LlmResult;

/** Passes every call to the real chat model and counts them (model calls of one evaluation turn). */
final class CountingLlmClient implements LlmClientInterface
{
    private int $calls = 0;

    public function __construct(private readonly LlmClientInterface $inner)
    {
    }

    public function stream(LlmConfig $config, array $messages, array $tools, callable $onToken): LlmResult
    {
        ++$this->calls;

        return $this->inner->stream($config, $messages, $tools, $onToken);
    }

    public function calls(): int
    {
        return $this->calls;
    }
}
