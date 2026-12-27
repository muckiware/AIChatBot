<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\ScheduledTask;

use AiChat\Service\Logging\RetentionCleanerInterface;

/** Stand-in for the retention cleaner: counts the runs and deletes nothing. */
final class RecordingRetentionCleaner implements RetentionCleanerInterface
{
    public int $runs = 0;

    public function run(): int
    {
        ++$this->runs;

        return 0;
    }
}
