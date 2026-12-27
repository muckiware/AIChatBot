<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/** Receives every tool call ToolExecutor has handled, e.g. to write it into the chat log. */
interface ToolCallRecorder
{
    public function record(ToolCallRecord $record): void;
}
