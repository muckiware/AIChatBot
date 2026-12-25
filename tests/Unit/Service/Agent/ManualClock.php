<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Agent;

use AiChat\Service\Agent\AgentClockInterface;

/** Clock that only moves when the test advances it. */
final class ManualClock implements AgentClockInterface
{
    public function __construct(private float $now = 1000.0)
    {
    }

    public function now(): float
    {
        return $this->now;
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }
}
