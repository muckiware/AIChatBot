<?php declare(strict_types=1);

namespace AiChat\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/** Daily removal of logged dialogues older than the retention period of their sales channel. */
final class RetentionTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'aichat.retention';
    }

    public static function getDefaultInterval(): int
    {
        return 86400;
    }
}
