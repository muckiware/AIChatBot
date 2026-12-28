<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Evaluation;

use AiChat\Service\Evaluation\EvalMetrics;
use AiChat\Service\Evaluation\EvalQuestion;
use AiChat\Service\Evaluation\EvalQuestionType;
use AiChat\Service\Evaluation\EvalResult;
use AiChat\Service\Evaluation\EvalVerdict;
use AiChat\Service\Evaluation\TurnObservation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EvalMetrics::class)]
#[CoversClass(EvalResult::class)]
final class EvalMetricsTest extends TestCase
{
    public function testKennzahlenGesamtJeTypUndSprache(): void
    {
        $results = [
            self::evalResult('p01', 'de', EvalQuestionType::Product, true, 1.0, 2.0, 3),
            self::evalResult('p01', 'en', EvalQuestionType::Product, false, null, 4.0, 1),
            self::evalResult('c01', 'de', EvalQuestionType::Content, true, 0.5, 1.0, 2),
            self::evalResult('u01', 'de', EvalQuestionType::Unanswerable, true, 0.3, 1.0, 2),
        ];

        $metrics = EvalMetrics::compute($results);

        $all = $metrics['all'];
        self::assertSame(4, $all['questions']);
        self::assertSame(3, $all['passed']);
        self::assertSame(0.75, $all['targetRate'], 'Belegt oder korrekt verneint: 3 von 4.');
        self::assertSame(0.5, $all['productHitRate'], 'Eine von zwei Produktfragen.');
        self::assertSame(1.0, $all['contentHitRate']);
        self::assertSame(1.0, $all['refusalRate']);
        self::assertSame(0.6, $all['firstTextMean'], 'Mittel nur über Fragen mit Text: (1,0 + 0,5 + 0,3) / 3.');
        self::assertSame(1.0, $all['firstTextMax']);
        self::assertSame(2.0, $all['totalMean']);
        self::assertSame(4.0, $all['totalMax']);
        self::assertSame(2.0, $all['modelCallsMean']);

        self::assertSame(0.5, $metrics['type:product']['targetRate']);
        self::assertNull($metrics['type:product']['contentHitRate'], 'Ohne Inhaltsfragen keine Inhalts-Treffer.');
        self::assertSame(1.0, $metrics['lang:de']['targetRate']);
        self::assertSame(0.0, $metrics['lang:en']['targetRate']);
        self::assertNull($metrics['lang:en']['firstTextMean'], 'Ohne Text kein Mittelwert.');
        self::assertSame(['all', 'type:product', 'type:content', 'type:unanswerable', 'lang:de', 'lang:en'], array_keys($metrics));
    }

    public function testZielwertErreichtAbNeunzigProzent(): void
    {
        self::assertTrue(EvalMetrics::targetReached(['questions' => 10, 'targetRate' => 0.9]));
        self::assertFalse(EvalMetrics::targetReached(['questions' => 10, 'targetRate' => 0.8999]));
        self::assertFalse(EvalMetrics::targetReached(['questions' => 0, 'targetRate' => null]), 'Ohne Fragen kein Zielwert.');
    }

    public function testErgebnisAlsArrayMitAllenFeldern(): void
    {
        $data = self::evalResult('p01', 'de', EvalQuestionType::Product, false, null, 4.0, 1)->toArray();

        self::assertSame(['id', 'lang', 'type', 'toolCalls', 'modelCalls', 'firstTextSeconds', 'totalSeconds', 'status', 'text', 'products', 'citations', 'passed', 'reason', 'retried'], array_keys($data));
        self::assertSame('p01', $data['id']);
        self::assertSame('product', $data['type']);
        self::assertFalse($data['passed']);
    }

    private static function evalResult(string $id, string $lang, EvalQuestionType $type, bool $passed, ?float $firstText, float $total, int $calls): EvalResult
    {
        return new EvalResult(
            new EvalQuestion($id, $lang, $type, 'Frage', $type === EvalQuestionType::Unanswerable ? [] : ['X']),
            new TurnObservation([], $calls, $firstText, $total, 'ok', 'Text', [], []),
            new EvalVerdict($passed, $passed ? '' : 'reason'),
        );
    }
}
