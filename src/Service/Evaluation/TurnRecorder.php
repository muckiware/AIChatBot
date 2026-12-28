<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

use AiChat\Service\Agent\AgentEvent;
use AiChat\Store\EventWriter;

/**
 * Event writer of an evaluation turn: instead of streaming, it keeps the time of the first text
 * fragment, the product numbers of all "products" events, the titles of all "citations" events and the
 * final "done" or "error" event.
 */
final class TurnRecorder implements EventWriter
{
    private ?float $firstTextSeconds = null;

    /** @var array<string, true> */
    private array $productNumbers = [];

    /** @var array<string, true> */
    private array $citationTitles = [];

    private string $status = 'none';

    private string $text = '';

    /** @var list<string> */
    private array $toolCalls = [];

    /** @param int|float $startedAt hrtime(true) at the start of the turn */
    public function __construct(private readonly int|float $startedAt)
    {
    }

    public function write(AgentEvent $event): void
    {
        switch ($event->type) {
            case AgentEvent::TOKEN:
                $this->firstTextSeconds ??= (hrtime(true) - $this->startedAt) / 1e9;
                break;
            case AgentEvent::PRODUCTS:
                $this->collect($event, 'productNumber', $this->productNumbers);
                break;
            case AgentEvent::CITATIONS:
                $this->collect($event, 'title', $this->citationTitles);
                break;
            case AgentEvent::DONE:
                $this->done($event->data);
                break;
            case AgentEvent::ERROR:
                $code = $event->data['code'] ?? null;
                $this->status = TurnObservation::ERROR_PREFIX . (\is_string($code) ? $code : '');
                break;
        }
    }

    public function observation(int $modelCalls, float $totalSeconds): TurnObservation
    {
        return new TurnObservation(
            $this->toolCalls,
            $modelCalls,
            $this->firstTextSeconds,
            $totalSeconds,
            $this->status,
            $this->text,
            array_keys($this->productNumbers),
            array_keys($this->citationTitles),
        );
    }

    /** @param array<string, true> $target */
    private function collect(AgentEvent $event, string $field, array &$target): void
    {
        $items = $event->data['items'] ?? [];
        foreach (\is_array($items) ? $items : [] as $item) {
            $value = \is_array($item) ? ($item[$field] ?? null) : null;
            if (\is_string($value) && $value !== '') {
                $target[$value] = true;
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function done(array $data): void
    {
        $this->status = \is_string($data['status'] ?? null) ? $data['status'] : 'none';
        $this->text = \is_string($data['text'] ?? null) ? $data['text'] : '';
        $tools = \is_array($data['toolCalls'] ?? null) ? $data['toolCalls'] : [];
        $this->toolCalls = array_values(array_filter($tools, 'is_string'));
    }
}
