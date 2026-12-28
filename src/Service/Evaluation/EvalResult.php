<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

/** One evaluated question: the question, what the agent produced and the verdict. */
final readonly class EvalResult
{
    public function __construct(
        public EvalQuestion $question,
        public TurnObservation $observation,
        public EvalVerdict $verdict,
    ) {
    }

    /** @return array<string, mixed> protocol entry of the result file */
    public function toArray(): array
    {
        $observation = $this->observation;

        return [
            'id' => $this->question->id,
            'lang' => $this->question->lang,
            'type' => $this->question->type->value,
            'toolCalls' => $observation->toolCalls,
            'modelCalls' => $observation->modelCalls,
            'firstTextSeconds' => $observation->firstTextSeconds === null ? null : round($observation->firstTextSeconds, 3),
            'totalSeconds' => round($observation->totalSeconds, 3),
            'status' => $observation->status,
            'text' => $observation->text,
            'products' => $observation->productNumbers,
            'citations' => $observation->citationTitles,
            'passed' => $this->verdict->passed,
            'reason' => $this->verdict->reason,
            'retried' => $observation->retried,
        ];
    }
}
