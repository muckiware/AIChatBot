<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Agent;

use AiChat\Service\Agent\ToolExecutorInterface;
use AiChat\Service\Tools\ToolInterface;
use AiChat\Service\Tools\ToolResult;

/** Returns a fixed result per tool name and records every execution (name and arguments). */
final class FakeToolExecutor implements ToolExecutorInterface
{
    /** @var list<array{name: string, arguments: array<array-key, mixed>}> */
    public array $executed = [];

    /**
     * @param array<string, ToolResult> $results tool name => result
     */
    public function __construct(private readonly array $results)
    {
    }

    public function execute(ToolInterface $tool, array $arguments): ToolResult
    {
        $this->executed[] = ['name' => $tool->name(), 'arguments' => $arguments];

        return $this->results[$tool->name()] ?? throw new \LogicException('No result for tool ' . $tool->name());
    }
}
