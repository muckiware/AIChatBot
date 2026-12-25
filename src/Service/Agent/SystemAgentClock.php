<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/** Wall clock based on microtime(). */
final readonly class SystemAgentClock implements AgentClockInterface
{
    public function now(): float
    {
        return microtime(true);
    }
}
