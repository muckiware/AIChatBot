<?php declare(strict_types=1);

namespace AiChat\ScheduledTask;

use AiChat\Service\Logging\RetentionCleanerInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;

/** Runs the retention cleaner once per day; the cleaner logs the number of deleted sessions. */
final class RetentionTaskHandler extends ScheduledTaskHandler
{
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly RetentionCleanerInterface $cleaner,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $this->cleaner->run();
    }
}
