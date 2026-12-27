<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/** Records nothing; default of ToolExecutor. */
final readonly class NullToolCallRecorder implements ToolCallRecorder
{
    public function record(ToolCallRecord $record): void
    {
    }
}
