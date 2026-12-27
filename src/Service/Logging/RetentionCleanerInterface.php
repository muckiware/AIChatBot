<?php declare(strict_types=1);

namespace AiChat\Service\Logging;

/** Deletes logged dialogues after their retention period (daily task). */
interface RetentionCleanerInterface
{
    /** @return int number of deleted sessions */
    public function run(): int;
}
