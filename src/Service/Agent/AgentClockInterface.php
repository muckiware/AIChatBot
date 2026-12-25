<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/** Time source of the agent, so the time budget can be tested. */
interface AgentClockInterface
{
    /** Current time in seconds (with fractions). */
    public function now(): float;
}
