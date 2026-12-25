<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Llm;

use AiChat\Service\Llm\SseParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SseParser::class)]
final class SseParserTest extends TestCase
{
    public function testMehrereDataZeilenEinesBlocksErgebenEinEreignis(): void
    {
        $parser = new SseParser();

        self::assertSame(["erste\nzweite"], $parser->feed("data: erste\ndata: zweite\n\n"), 'Data-Zeilen eines Blocks werden mit Zeilenumbruch verbunden.');
    }

    public function testNurEinLeerzeichenNachDemDoppelpunktWirdEntfernt(): void
    {
        $parser = new SseParser();

        self::assertSame(['ohne', '  zwei'], $parser->feed("data:ohne\n\ndata:   zwei\n\n"));
    }

    public function testKommentareLeereZeilenUndEventZeilenWerdenIgnoriert(): void
    {
        $parser = new SseParser();

        $events = $parser->feed(": keep-alive\n\n\n\nevent: message\nid: 7\nretry: 100\ndata: {\"a\":1}\n\n: noch ein Kommentar\n\n");

        self::assertSame(['{"a":1}'], $events, 'Nur der Inhalt der data-Zeile wird ein Ereignis; leere Blöcke ergeben keins.');
    }

    public function testCrlfZeilenendenWerdenVerarbeitet(): void
    {
        $parser = new SseParser();

        self::assertSame(['eins', 'zwei'], $parser->feed("data: eins\r\n\r\ndata: zwei\r\n\r\n"));
    }

    public function testCrLfGetrenntUeberZweiChunksErgibtKeinZusaetzlichesBlockende(): void
    {
        $parser = new SseParser();

        self::assertSame([], $parser->feed("data: a\r"));
        self::assertSame([], $parser->feed("\ndata: b\r"));
        self::assertSame(["a\nb"], $parser->feed("\n\r\n"), 'Ein auf zwei Chunks verteiltes CRLF ist ein Zeilenende, kein leerer Block.');
    }

    public function testBlockAmStromendeOhneLeerzeileWirdBeimAbschlussGeliefert(): void
    {
        $parser = new SseParser();

        self::assertSame(['eins'], $parser->feed("data: eins\n\ndata: letzter"));
        self::assertSame(['letzter'], $parser->finish(), 'Auch ohne abschließende Leerzeile und ohne Zeilenende.');
        self::assertSame([], $parser->finish(), 'Ein zweiter Abschluss liefert nichts mehr.');
    }

    public function testBlockMitZeilenendeAberOhneLeerzeileWirdBeimAbschlussGeliefert(): void
    {
        $parser = new SseParser();

        self::assertSame([], $parser->feed("data: letzter\r\n"));
        self::assertSame(['letzter'], $parser->finish());
    }

    public function testEinChunkMitMehrerenBloecken(): void
    {
        $parser = new SseParser();

        self::assertSame(['1', '2', '3'], $parser->feed("data: 1\n\ndata: 2\n\ndata: 3\n\n"));
    }

    /**
     * @param list<string> $chunks
     */
    #[DataProvider('zerlegteStroeme')]
    public function testBlockUeberMehrereChunksHinweg(array $chunks): void
    {
        $parser = new SseParser();

        $events = [];
        foreach ($chunks as $chunk) {
            array_push($events, ...$parser->feed($chunk));
        }
        array_push($events, ...$parser->finish());

        self::assertSame(['{"text":"Hallo Welt"}', 'zwei'], $events, 'Die Zerlegung in Chunks ändert die Ereignisse nicht.');
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function zerlegteStroeme(): iterable
    {
        $stream = "data: {\"text\":\"Hallo Welt\"}\n\ndata: zwei\n\n";

        yield 'mitten in der Zeile' => [["data: {\"text\":\"Hal", "lo Welt\"}\n\ndata: z", "wei\n\n"]];
        yield 'zwischen den Zeilenenden' => [["data: {\"text\":\"Hallo Welt\"}\n", "\ndata: zwei\n", "\n"]];
        yield 'im Feldnamen' => [['da', "ta: {\"text\":\"Hallo Welt\"}\n\nd", "ata: zwei\n\n"]];
        yield 'byteweise' => [str_split($stream)];
    }

    public function testDoneWirdAlsEndeErkannt(): void
    {
        $parser = new SseParser();

        self::assertFalse($parser->isDone());
        self::assertSame(['{"a":1}'], $parser->feed("data: {\"a\":1}\n\ndata: [DONE]\n\ndata: {\"b\":2}\n\n"), '[DONE] ist kein Ereignis; danach kommt nichts mehr.');
        self::assertTrue($parser->isDone());
        self::assertSame([], $parser->feed("data: {\"c\":3}\n\n"));
        self::assertSame([], $parser->finish());
    }

    public function testDoneAmStromendeOhneLeerzeile(): void
    {
        $parser = new SseParser();

        self::assertSame([], $parser->feed('data: [DONE]'));
        self::assertSame([], $parser->finish());
        self::assertTrue($parser->isDone());
    }
}
