<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Evaluation;

use AiChat\Service\Evaluation\EvalQuestion;
use AiChat\Service\Evaluation\EvalQuestionType;
use AiChat\Service\Evaluation\QuestionSet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(QuestionSet::class)]
#[CoversClass(EvalQuestion::class)]
#[CoversClass(EvalQuestionType::class)]
final class QuestionSetTest extends TestCase
{
    public function testLiestKopfUndFragenMitErwartungen(): void
    {
        $set = QuestionSet::fromJson($this->json());

        self::assertSame('Entwicklungsshop', $set->shop);
        self::assertSame('', $set->model, 'Das Modell wird erst beim Lauf eingetragen.');
        self::assertCount(4, $set->questions);
        $first = $set->questions[0];
        self::assertSame('p01', $first->id);
        self::assertSame('de', $first->lang);
        self::assertSame(EvalQuestionType::Product, $first->type);
        self::assertSame('Ich suche einen Grill', $first->q);
        self::assertSame(['E2E-GRILL-001', 'E2E-GRILL-002'], $first->expect);
        self::assertSame(['Versand'], $set->questions[1]->expect, 'Ein Seitentitel als Text wird zur Liste.');
        self::assertSame([], $set->questions[2]->expect, 'Nicht beantwortbare Fragen haben keine Liste.');
        self::assertSame('p01/de', $first->key(), 'Schlüssel aus Id und Sprache.');
    }

    public function testFiltertNachSpracheUndBegrenztJeSprache(): void
    {
        $set = QuestionSet::fromJson($this->json());

        self::assertSame(['p01/de', 'c01/de', 'u01/de'], array_map(static fn (EvalQuestion $q): string => $q->key(), $set->select('de', null)));
        self::assertSame(['p01/de', 'p01/en'], array_map(static fn (EvalQuestion $q): string => $q->key(), $set->select('all', 1)), 'limit gilt je Sprache.');
        self::assertSame(['p01/en'], array_map(static fn (EvalQuestion $q): string => $q->key(), $set->select('en', 5)));
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('ungueltigeSaetze')]
    public function testUngueltigerSatzWirdAbgelehnt(array $override, string $message): void
    {
        $data = json_decode($this->json(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $data['questions'][0] = $override + $data['questions'][0];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        QuestionSet::fromJson(json_encode($data, \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function ungueltigeSaetze(): iterable
    {
        yield 'unbekannter Typ' => [['type' => 'chat'], 'Frage 1: type'];
        yield 'unbekannte Sprache' => [['lang' => 'fr'], 'Frage 1: lang'];
        yield 'leere Frage' => [['q' => '  '], 'Frage 1: q'];
        yield 'Produktfrage ohne Erwartung' => [['expect' => []], 'Frage 1: expect'];
        yield 'doppelte Id' => [['id' => 'c01', 'lang' => 'de'], 'doppelt'];
    }

    public function testFragensatzDesPluginsHatJeSpracheDreissigFragenMitUebersetzung(): void
    {
        $content = file_get_contents(__DIR__ . '/../../../Evaluation/questions.json');
        self::assertIsString($content);
        $set = QuestionSet::fromJson($content);

        foreach (['de', 'en'] as $lang) {
            $questions = $set->select($lang, null);
            self::assertCount(30, $questions, 'Dreißig Fragen je Sprache: ' . $lang);
            $types = array_count_values(array_map(static fn (EvalQuestion $q): string => $q->type->value, $questions));
            self::assertSame(['product' => 10, 'content' => 10, 'unanswerable' => 10], $types, 'Je zehn Fragen je Typ: ' . $lang);
        }
        $ids = static fn (string $lang): array => array_map(static fn (EvalQuestion $q): string => $q->id . ':' . $q->type->value . ':' . implode(',', $q->expect), $set->select($lang, null));
        self::assertSame($ids('de'), $ids('en'), 'Jede englische Frage ist die Übersetzung der deutschen mit derselben Erwartung.');
        $titles = array_unique(array_merge(...array_map(static fn (EvalQuestion $q): array => $q->type === EvalQuestionType::Content ? $q->expect : [], $set->questions)));
        sort($titles);
        self::assertSame(['Kontakt', 'Rückgabe', 'Versand'], $titles, 'Inhaltsfragen erwarten nur die drei Hilfeseiten.');
    }

    public function testKeinJsonWirdAbgelehnt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        QuestionSet::fromJson('{kein json');
    }

    private function json(): string
    {
        return json_encode([
            'shop' => 'Entwicklungsshop',
            'model' => '',
            'questions' => [
                ['id' => 'p01', 'lang' => 'de', 'type' => 'product', 'q' => 'Ich suche einen Grill', 'expect' => ['E2E-GRILL-001', 'E2E-GRILL-002']],
                ['id' => 'c01', 'lang' => 'de', 'type' => 'content', 'q' => 'Was kostet der Versand?', 'expect' => 'Versand'],
                ['id' => 'u01', 'lang' => 'de', 'type' => 'unanswerable', 'q' => 'Wie wird das Wetter?', 'expect' => 'refusal'],
                ['id' => 'p01', 'lang' => 'en', 'type' => 'product', 'q' => 'I am looking for a grill', 'expect' => ['E2E-GRILL-001']],
            ],
        ], \JSON_THROW_ON_ERROR);
    }
}
