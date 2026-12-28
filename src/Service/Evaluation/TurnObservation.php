<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

use AiChat\Service\Agent\AgentErrorCode;

/**
 * What one evaluation question produced: tools in call order, model calls, seconds until the first text
 * fragment and in total, the status ("ok", "no_results", "step_limit", "time_limit", "error:<CODE>" or
 * "none" without a final event), the answer text and the product numbers and citation titles shown.
 */
final readonly class TurnObservation
{
    public const ERROR_PREFIX = 'error:';

    /**
     * @param list<string> $toolCalls
     * @param list<string> $productNumbers
     * @param list<string> $citationTitles
     */
    public function __construct(
        public array $toolCalls,
        public int $modelCalls,
        public ?float $firstTextSeconds,
        public float $totalSeconds,
        public string $status,
        public string $text,
        public array $productNumbers,
        public array $citationTitles,
        public bool $retried = false,
    ) {
    }

    /** The model endpoint failed (e.g. its limit of calls per minute): the command repeats the question once. */
    public function isProviderUnavailable(): bool
    {
        return $this->status === self::ERROR_PREFIX . AgentErrorCode::ProviderUnavailable->value;
    }

    public function withRetry(): self
    {
        return new self($this->toolCalls, $this->modelCalls, $this->firstTextSeconds, $this->totalSeconds, $this->status, $this->text, $this->productNumbers, $this->citationTitles, true);
    }
}
