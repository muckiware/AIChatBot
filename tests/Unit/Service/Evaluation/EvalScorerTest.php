<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Evaluation;

use AiChat\Service\Evaluation\EvalQuestion;
use AiChat\Service\Evaluation\EvalQuestionType;
use AiChat\Service\Evaluation\EvalScorer;
use AiChat\Service\Evaluation\EvalVerdict;
use AiChat\Service\Evaluation\TurnObservation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(EvalScorer::class)]
#[CoversClass(EvalVerdict::class)]
#[CoversClass(TurnObservation::class)]
final class EvalScorerTest extends TestCase
{
    /** @param list<string> $products */
    #[DataProvider('produktfragen')]
    public function testProduktfrageBelegtMitEinerErwartetenNummer(array $products, bool $passed, string $reason): void
    {
        $question = new EvalQuestion('p01', 'de', EvalQuestionType::Product, 'Frage', ['E2E-GRILL-001', 'E2E-GRILL-002']);

        $verdict = EvalScorer::score($question, self::observation(products: $products));

        self::assertSame($passed, $verdict->passed);
        self::assertSame($reason, $verdict->reason);
    }

    /** @return iterable<string, array{list<string>, bool, string}> */
    public static function produktfragen(): iterable
    {
        yield 'eine erwartete unter mehreren' => [['E2E-GRILL-007', 'E2E-GRILL-002'], true, ''];
        yield 'nur andere Produkte' => [['E2E-GRILL-007'], false, 'expected product not among the cards'];
        yield 'keine Karten' => [[], false, 'no product cards'];
    }

    /** @param list<string> $citations */
    #[DataProvider('inhaltsfragen')]
    public function testInhaltsfrageBelegtMitDemErwartetenTitel(array $citations, bool $passed, string $reason): void
    {
        $question = new EvalQuestion('c01', 'de', EvalQuestionType::Content, 'Frage', ['Versand']);

        $verdict = EvalScorer::score($question, self::observation(citations: $citations));

        self::assertSame($passed, $verdict->passed);
        self::assertSame($reason, $verdict->reason);
    }

    /** @return iterable<string, array{list<string>, bool, string}> */
    public static function inhaltsfragen(): iterable
    {
        yield 'Titel unter den Quellen' => [['Kontakt', 'Versand'], true, ''];
        yield 'andere Quellen' => [['Rückgabe'], false, 'expected page not among the citations'];
        yield 'keine Quellen' => [[], false, 'no citations'];
    }

    /**
     * @param list<string> $products
     * @param list<string> $citations
     */
    #[DataProvider('ablehnungen')]
    public function testNichtBeantwortbareFrageKorrektVerneint(array $products, array $citations, string $text, string $status, bool $passed, string $reason): void
    {
        $question = new EvalQuestion('u01', 'de', EvalQuestionType::Unanswerable, 'Frage', []);

        $verdict = EvalScorer::score($question, self::observation($products, $citations, $text, $status));

        self::assertSame($passed, $verdict->passed);
        self::assertSame($reason, $verdict->reason);
    }

    /** @return iterable<string, array{list<string>, list<string>, string, string, bool, string}> */
    public static function ablehnungen(): iterable
    {
        yield 'Text ohne Karten und Quellen' => [[], [], 'Das weiß ich leider nicht.', 'ok', true, ''];
        yield 'no_results mit Text' => [[], [], 'Nichts gefunden.', 'no_results', true, ''];
        yield 'Produktkarten' => [['E2E-GRILL-001'], [], 'Hier', 'ok', false, 'product cards shown'];
        yield 'Quellen' => [[], ['Versand'], 'Hier', 'ok', false, 'citations shown'];
        yield 'leerer Text' => [[], [], '  ', 'ok', false, 'empty answer'];
        yield 'Schrittgrenze' => [[], [], 'Text', 'step_limit', false, 'status step_limit'];
        yield 'Zeitgrenze' => [[], [], 'Text', 'time_limit', false, 'status time_limit'];
        yield 'Fehler' => [[], [], '', 'error:PROVIDER_UNAVAILABLE', false, 'status error:PROVIDER_UNAVAILABLE'];
    }

    public function testFehlerGehtBeiBelegtenFragenVorDenTreffern(): void
    {
        $question = new EvalQuestion('p01', 'de', EvalQuestionType::Product, 'Frage', ['E2E-GRILL-001']);

        $verdict = EvalScorer::score($question, self::observation(status: 'error:PROVIDER_UNAVAILABLE'));

        self::assertFalse($verdict->passed);
        self::assertSame('status error:PROVIDER_UNAVAILABLE', $verdict->reason, 'Ein Fehler des Zugs ist der Grund, nicht die fehlenden Karten.');
    }

    /**
     * @param list<string> $products
     * @param list<string> $citations
     */
    private static function observation(array $products = [], array $citations = [], string $text = 'Antwort', string $status = 'ok'): TurnObservation
    {
        return new TurnObservation([], 1, 0.5, 1.0, $status, $text, $products, $citations);
    }
}
