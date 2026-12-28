<?php declare(strict_types=1);

namespace AiChat\Store;

use AiChat\Service\Agent\AgentEvent;
use AiChat\Service\Agent\AgentEventSink;

/**
 * Streams the events of one dialogue turn through an EventWriter (SseWriter for the route). The "done" event gets the session id
 * the client sent; its text is kept for the chat log. The usage of the final "done" or "error" event is
 * kept for the daily budget, so a turn that fails after model calls still books its tokens.
 */
final class SseEventSink implements AgentEventSink
{
    /** @var array<string, mixed>|null data of the "done" event */
    private ?array $done = null;

    /** @var array<string, mixed>|null data of the final "done" or "error" event */
    private ?array $final = null;

    public function __construct(
        private readonly EventWriter $writer,
        private readonly string $clientSessionId,
    ) {
    }

    public function emit(AgentEvent $event): void
    {
        if ($event->type === AgentEvent::DONE) {
            $event = new AgentEvent(AgentEvent::DONE, $event->data + ['sessionId' => $this->clientSessionId]);
            $this->done = $event->data;
        }
        if ($event->type === AgentEvent::DONE || $event->type === AgentEvent::ERROR) {
            $this->final = $event->data;
        }

        $this->writer->write($event);
    }

    /** True once the turn has ended with "done" or "error". */
    public function isFinished(): bool
    {
        return $this->final !== null;
    }

    /** Answer text of the "done" event, '' without one. */
    public function answerText(): string
    {
        $text = $this->done['text'] ?? '';

        return \is_string($text) ? $text : '';
    }

    /** @return array{promptTokens: int, completionTokens: int} usage of the final "done" or "error" event, 0 without one */
    public function usage(): array
    {
        $usage = $this->final['usage'] ?? [];
        $usage = \is_array($usage) ? $usage : [];

        return [
            'promptTokens' => \is_int($usage['promptTokens'] ?? null) ? $usage['promptTokens'] : 0,
            'completionTokens' => \is_int($usage['completionTokens'] ?? null) ? $usage['completionTokens'] : 0,
        ];
    }
}
