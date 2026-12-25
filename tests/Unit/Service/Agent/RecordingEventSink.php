<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Agent;

use AiChat\Service\Agent\AgentEvent;
use AiChat\Service\Agent\AgentEventSink;

/** Keeps every emitted event in order. */
final class RecordingEventSink implements AgentEventSink
{
    /** @var list<AgentEvent> */
    public array $events = [];

    public function emit(AgentEvent $event): void
    {
        $this->events[] = $event;
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_map(static fn (AgentEvent $event): string => $event->type, $this->events);
    }

    /** @return list<AgentEvent> */
    public function ofType(string $type): array
    {
        return array_values(array_filter($this->events, static fn (AgentEvent $event): bool => $event->type === $type));
    }
}
