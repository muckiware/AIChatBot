<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

/** Outcome of one evaluation question: passed, otherwise a short English reason. */
final readonly class EvalVerdict
{
    public function __construct(
        public bool $passed,
        public string $reason,
    ) {
    }
}
