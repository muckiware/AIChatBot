<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Store;

use AiChat\Service\Llm\LlmClientInterface;
use AiChat\Service\Llm\LlmConfig;
use AiChat\Service\Llm\LlmException;
use AiChat\Service\Llm\LlmResult;
use AiChat\Tests\Unit\Service\Agent\ScriptedLlmClient;
use AiChat\Tests\Unit\Service\Agent\ScriptedStep;

/**
 * Fake chat model for the test kernel: replaces LlmClientInterface once per test class and gets a
 * new script per test (the service cannot be replaced again once the route is built).
 */
final class QueueLlmClient implements LlmClientInterface
{
    private ScriptedLlmClient $inner;

    /** @var list<LlmConfig> */
    public array $configs = [];

    public function __construct()
    {
        $this->inner = new ScriptedLlmClient([]);
    }

    /** @param list<ScriptedStep|LlmException> $steps */
    public function script(array $steps): void
    {
        $this->inner = new ScriptedLlmClient($steps);
        $this->configs = [];
    }

    public function callCount(): int
    {
        return \count($this->inner->calls);
    }

    /** @return list<array{messages: list<array<string, mixed>>, tools: list<array<string, mixed>>}> */
    public function calls(): array
    {
        return $this->inner->calls;
    }

    public function stream(LlmConfig $config, array $messages, array $tools, callable $onToken): LlmResult
    {
        $this->configs[] = $config;

        return $this->inner->stream($config, $messages, $tools, $onToken);
    }
}
