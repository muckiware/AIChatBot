<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/** Receives the events of a dialogue turn in order, e.g. to stream them to the storefront. */
interface AgentEventSink
{
    public function emit(AgentEvent $event): void;
}
