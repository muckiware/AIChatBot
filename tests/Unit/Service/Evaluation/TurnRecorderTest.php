<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Evaluation;

use AiChat\Service\Agent\AgentEvent;
use AiChat\Service\Evaluation\TurnObservation;
use AiChat\Service\Evaluation\TurnRecorder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TurnRecorder::class)]
#[CoversClass(TurnObservation::class)]
final class TurnRecorderTest extends TestCase
{
    public function testSammeltKartenQuellenUndDone(): void
    {
        $recorder = new TurnRecorder(hrtime(true));
        $recorder->write(new AgentEvent(AgentEvent::PRODUCTS, ['items' => [['productNumber' => 'A-1'], ['productNumber' => 'A-2']]]));
        $recorder->write(new AgentEvent(AgentEvent::TOKEN, ['t' => 'Hal']));
        $recorder->write(new AgentEvent(AgentEvent::TOKEN, ['t' => 'lo']));
        $recorder->write(new AgentEvent(AgentEvent::PRODUCTS, ['items' => [['productNumber' => 'A-2'], ['productNumber' => 'A-3'], ['name' => 'ohne Nummer']]]));
        $recorder->write(new AgentEvent(AgentEvent::CITATIONS, ['items' => [['title' => 'Versand', 'url' => 'u1'], ['title' => 'Kontakt', 'url' => 'u2']]]));
        $recorder->write(new AgentEvent(AgentEvent::DONE, ['status' => 'ok', 'text' => 'Hallo', 'toolCalls' => ['get_categories', 'search_products'], 'usage' => []]));

        $observation = $recorder->observation(3, 2.5);

        self::assertSame(['A-1', 'A-2', 'A-3'], $observation->productNumbers, 'Nummern aller Karten, ohne Doppelte, in Reihenfolge.');
        self::assertSame(['Versand', 'Kontakt'], $observation->citationTitles);
        self::assertSame(['get_categories', 'search_products'], $observation->toolCalls);
        self::assertSame('ok', $observation->status);
        self::assertSame('Hallo', $observation->text);
        self::assertSame(3, $observation->modelCalls);
        self::assertSame(2.5, $observation->totalSeconds);
        self::assertNotNull($observation->firstTextSeconds, 'Der erste Text hat einen Zeitpunkt.');
        self::assertGreaterThanOrEqual(0.0, $observation->firstTextSeconds);
        self::assertFalse($observation->isProviderUnavailable());
    }

    public function testFehlerereignisWirdZumStatus(): void
    {
        $recorder = new TurnRecorder(hrtime(true));
        $recorder->write(new AgentEvent(AgentEvent::ERROR, ['code' => 'PROVIDER_UNAVAILABLE', 'message' => 'weg']));

        $observation = $recorder->observation(1, 0.2);

        self::assertSame('error:PROVIDER_UNAVAILABLE', $observation->status);
        self::assertSame('', $observation->text, 'Die Fehlermeldung ist keine Antwort.');
        self::assertNull($observation->firstTextSeconds, 'Ohne Text kein Zeitpunkt.');
        self::assertTrue($observation->isProviderUnavailable(), 'Das löst die Wiederholung aus.');
    }

    public function testOhneEndereignisIstDerStatusUnbekannt(): void
    {
        self::assertSame('none', (new TurnRecorder(hrtime(true)))->observation(0, 0.0)->status);
    }

    public function testWiederholungWirdVermerkt(): void
    {
        $observation = (new TurnRecorder(hrtime(true)))->observation(0, 0.0);

        self::assertFalse($observation->retried);
        self::assertTrue($observation->withRetry()->retried);
    }
}
