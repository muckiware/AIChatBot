<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Tools;

use AiChat\Service\Tools\HtmlToPlainText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HtmlToPlainText::class)]
final class HtmlToPlainTextTest extends TestCase
{
    public function testTagsEntfernenEntitiesAufloesenUndLeerraumZusammenfassen(): void
    {
        $html = "<p>Kräftiger <strong>Espresso</strong> &amp; feine&nbsp;Crema.</p>\n\n<p>Röstung:   &quot;mittel&quot;</p>";

        self::assertSame('Kräftiger Espresso & feine Crema. Röstung: "mittel"', HtmlToPlainText::convert($html, 1000));
    }

    public function testBlockgrenzenTrennenWoerter(): void
    {
        self::assertSame(
            'Eins Zwei Drei Vier',
            HtmlToPlainText::convert('<p>Eins</p><p>Zwei</p>Drei<br>Vier', 1000),
            'Absätze und Zeilenumbrüche kleben Wörter nicht zusammen.'
        );
    }

    public function testListenpunkteUndTabellenzellenTrennenWoerter(): void
    {
        self::assertSame('a b c d', HtmlToPlainText::convert('<ul><li>a</li><li>b</li></ul><table><tr><td>c</td><td>d</td></tr></table>', 1000));
    }

    public function testSkriptUndStilInhalteEntfallen(): void
    {
        self::assertSame(
            'Text danach',
            HtmlToPlainText::convert('<style>p { color: red; }</style><script>alert("x")</script>Text danach', 1000)
        );
    }

    public function testLeereOderNurTagsErgebenLeerenString(): void
    {
        self::assertSame('', HtmlToPlainText::convert('', 1000));
        self::assertSame('', HtmlToPlainText::convert('<p> &nbsp; </p>', 1000));
    }

    public function testKappenAnDerLetztenWortgrenze(): void
    {
        self::assertSame('Eins Zwei', HtmlToPlainText::convert('Eins Zwei Drei', 12), 'Das angeschnittene Wort "Drei" entfällt.');
    }

    public function testWortgrenzeGenauAmEnde(): void
    {
        self::assertSame('Eins Zwei', HtmlToPlainText::convert('Eins Zwei Drei', 9), 'Endet die Grenze vor einem Leerzeichen, bleibt das Wort.');
    }

    public function testKurzerTextBleibtUnveraendert(): void
    {
        self::assertSame('Eins Zwei', HtmlToPlainText::convert('  Eins Zwei  ', 9));
    }

    public function testWortOhneLeerzeichenWirdHartGekappt(): void
    {
        self::assertSame('Donaudamp', HtmlToPlainText::convert('Donaudampfschiff', 9));
    }

    public function testKappenZaehltZeichenNichtBytes(): void
    {
        $text = HtmlToPlainText::convert(str_repeat('Öl ', 400), 1000);

        self::assertLessThanOrEqual(1000, mb_strlen($text));
        self::assertGreaterThan(990, mb_strlen($text), 'Mehrbyte-Zeichen verkürzen den Text nicht unnötig.');
        self::assertStringEndsWith('Öl', $text);
    }

    public function testLangerHtmlTextOhneTagresteNachDemKappen(): void
    {
        $text = HtmlToPlainText::convert('<p>' . str_repeat('Wort <b>fett</b> ', 200) . '</p>', 1000);

        self::assertLessThanOrEqual(1000, mb_strlen($text));
        self::assertStringNotContainsString('<', $text);
        self::assertStringNotContainsString('>', $text);
        self::assertMatchesRegularExpression('/(Wort|fett)$/', $text, 'Der Text endet mit einem ganzen Wort.');
    }
}
