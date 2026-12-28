<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

/**
 * Key figures of an evaluation run, in total ("all"), per type ("type:product", …) and per language
 * ("lang:de", …): share of questions answered with evidence or correctly refused (the target value),
 * product hits, content hits, correct refusals, seconds until the first text and in total (mean and
 * maximum) and the mean number of model calls. Rates without matching questions are null.
 */
final class EvalMetrics
{
    public const TARGET_RATE = 0.9;

    /**
     * @param list<EvalResult> $results
     *
     * @return array<string, array<string, int|float|null>>
     */
    public static function compute(array $results): array
    {
        $groups = ['all' => $results];
        foreach (EvalQuestionType::cases() as $type) {
            $groups['type:' . $type->value] = array_values(array_filter($results, static fn (EvalResult $r): bool => $r->question->type === $type));
        }
        foreach (QuestionSet::LANGUAGES as $lang) {
            $groups['lang:' . $lang] = array_values(array_filter($results, static fn (EvalResult $r): bool => $r->question->lang === $lang));
        }

        return array_map(self::group(...), $groups);
    }

    /** @param array<string, int|float|null> $metrics */
    public static function targetReached(array $metrics): bool
    {
        $rate = $metrics['targetRate'] ?? null;

        return ($metrics['questions'] ?? 0) > 0 && $rate !== null && $rate >= self::TARGET_RATE;
    }

    /**
     * @param list<EvalResult> $results
     *
     * @return array<string, int|float|null>
     */
    private static function group(array $results): array
    {
        $passed = \count(array_filter($results, static fn (EvalResult $r): bool => $r->verdict->passed));
        $firstTexts = array_values(array_filter(array_map(static fn (EvalResult $r): ?float => $r->observation->firstTextSeconds, $results), static fn (?float $s): bool => $s !== null));
        $totals = array_map(static fn (EvalResult $r): float => $r->observation->totalSeconds, $results);

        return [
            'questions' => \count($results),
            'passed' => $passed,
            'targetRate' => $results === [] ? null : round($passed / \count($results), 4),
            'productHitRate' => self::rate($results, EvalQuestionType::Product),
            'contentHitRate' => self::rate($results, EvalQuestionType::Content),
            'refusalRate' => self::rate($results, EvalQuestionType::Unanswerable),
            'firstTextMean' => self::mean($firstTexts),
            'firstTextMax' => $firstTexts === [] ? null : round(max($firstTexts), 3),
            'totalMean' => self::mean($totals),
            'totalMax' => $totals === [] ? null : round(max($totals), 3),
            'modelCallsMean' => self::mean(array_map(static fn (EvalResult $r): float => (float) $r->observation->modelCalls, $results)),
        ];
    }

    /** @param list<EvalResult> $results */
    private static function rate(array $results, EvalQuestionType $type): ?float
    {
        $ofType = array_filter($results, static fn (EvalResult $r): bool => $r->question->type === $type);
        if ($ofType === []) {
            return null;
        }

        return round(\count(array_filter($ofType, static fn (EvalResult $r): bool => $r->verdict->passed)) / \count($ofType), 4);
    }

    /** @param list<float> $values */
    private static function mean(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / \count($values), 3);
    }
}
