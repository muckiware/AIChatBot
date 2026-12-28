<?php declare(strict_types=1);

namespace AiChat\Store;

use AiChat\Service\Agent\AgentEvent;

/**
 * Receives the events of a dialogue turn after SseEventSink: SseWriter streams them to the browser,
 * the evaluation command (ai-chat:eval:run) records them.
 */
interface EventWriter
{
    public function write(AgentEvent $event): void;
}
