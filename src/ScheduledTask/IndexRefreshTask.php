<?php declare(strict_types=1);

namespace AiChat\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/** Daily refresh of the CMS index: re-queues stale/failed documents and removes orphans. */
final class IndexRefreshTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'aichat.index.refresh';
    }

    public static function getDefaultInterval(): int
    {
        return 86400;
    }
}
