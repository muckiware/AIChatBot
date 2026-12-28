<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

use AiChat\Service\Agent\AgentTurnStatus;

/**
 * Scores one evaluation question (acceptance criterion A4).
 * Answered with evidence: product question – at least one expected product number among the product
 * cards; content question – the expected page title among the citations.
 * Correctly refused (unanswerable): no product cards, no citations, answer text not empty, the turn
 * ended without error and not with step_limit or time_limit.
 */
final class EvalScorer
{
    private const FAILED_STATUSES = [AgentTurnStatus::StepLimit->value, AgentTurnStatus::TimeLimit->value, 'none'];

    public static function score(EvalQuestion $question, TurnObservation $observation): EvalVerdict
    {
        if (str_starts_with($observation->status, TurnObservation::ERROR_PREFIX)
            || ($question->type === EvalQuestionType::Unanswerable && \in_array($observation->status, self::FAILED_STATUSES, true))) {
            return self::fail('status ' . $observation->status);
        }

        return match ($question->type) {
            EvalQuestionType::Product => self::expected($question->expect, $observation->productNumbers, 'no product cards', 'expected product not among the cards'),
            EvalQuestionType::Content => self::expected($question->expect, $observation->citationTitles, 'no citations', 'expected page not among the citations'),
            EvalQuestionType::Unanswerable => self::refusal($observation),
        };
    }

    /**
     * @param list<string> $expected
     * @param list<string> $shown
     */
    private static function expected(array $expected, array $shown, string $noneReason, string $otherReason): EvalVerdict
    {
        if ($shown === []) {
            return self::fail($noneReason);
        }

        return array_intersect($expected, $shown) === [] ? self::fail($otherReason) : new EvalVerdict(true, '');
    }

    private static function refusal(TurnObservation $observation): EvalVerdict
    {
        return match (true) {
            $observation->productNumbers !== [] => self::fail('product cards shown'),
            $observation->citationTitles !== [] => self::fail('citations shown'),
            trim($observation->text) === '' => self::fail('empty answer'),
            default => new EvalVerdict(true, ''),
        };
    }

    private static function fail(string $reason): EvalVerdict
    {
        return new EvalVerdict(false, $reason);
    }
}
