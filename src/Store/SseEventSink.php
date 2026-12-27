<?php declare(strict_types=1);

namespace AiChat\Store;

use AiChat\Service\Agent\AgentEvent;
use AiChat\Service\Agent\AgentEventSink;

/**
 * Streams the events of one dialogue turn through the SseWriter. The "done" event gets the session id
 * the client sent; its text and usage are kept for the chat log.
 */
final class SseEventSink implements AgentEventSink
{
    /** @var array<string, mixed>|null data of the "done" event */
    private ?array $done = null;

    private bool $finished = false;

    public function __construct(
        private readonly SseWriter $writer,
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
            $this->finished = true;
        }

        $this->writer->write($event);
    }

    /** True once the turn has ended with "done" or "error". */
    public function isFinished(): bool
    {
        return $this->finished;
    }

    /** Answer text of the "done" event, '' without one. */
    public function answerText(): string
    {
        $text = $this->done['text'] ?? '';

        return \is_string($text) ? $text : '';
    }

    /** @return array{promptTokens: int, completionTokens: int} usage of the "done" event, 0 without one */
    public function usage(): array
    {
        $usage = $this->done['usage'] ?? [];
        $usage = \is_array($usage) ? $usage : [];

        return [
            'promptTokens' => \is_int($usage['promptTokens'] ?? null) ? $usage['promptTokens'] : 0,
            'completionTokens' => \is_int($usage['completionTokens'] ?? null) ? $usage['completionTokens'] : 0,
        ];
    }
}
