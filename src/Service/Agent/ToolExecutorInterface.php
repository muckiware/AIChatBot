<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use AiChat\Service\Tools\ToolInterface;
use AiChat\Service\Tools\ToolResult;

/** Runs one tool call of the agent; never throws, failures become error results. */
interface ToolExecutorInterface
{
    /**
     * @param array<array-key, mixed> $arguments decoded arguments from the model
     */
    public function execute(ToolInterface $tool, array $arguments): ToolResult;
}
