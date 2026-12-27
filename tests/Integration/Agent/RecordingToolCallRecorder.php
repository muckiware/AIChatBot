<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Agent;

use AiChat\Service\Agent\ToolCallRecord;
use AiChat\Service\Agent\ToolCallRecorder;

/** Keeps every recorded tool call in order. */
final class RecordingToolCallRecorder implements ToolCallRecorder
{
    /** @var list<ToolCallRecord> */
    public array $records = [];

    public function record(ToolCallRecord $record): void
    {
        $this->records[] = $record;
    }
}
