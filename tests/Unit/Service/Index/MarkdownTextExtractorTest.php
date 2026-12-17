<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Index;

use AiChat\Service\Index\ExtractedSection;
use AiChat\Service\Index\MarkdownTextExtractor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MarkdownTextExtractor::class)]
final class MarkdownTextExtractorTest extends TestCase
{
    public function testUeberschriftenStartenNeueAbschnitteTextDavorOhneUeberschrift(): void
    {
        $sections = (new MarkdownTextExtractor())->extract("Einleitung.\n\n# Versand\nWir liefern schnell.\n\n## Rückgabe\n30 Tage.\n\n### Kontakt\nPer Mail.");

        self::assertSame(
            [['', 'Einleitung.'], ['Versand', 'Wir liefern schnell.'], ['Rückgabe', '30 Tage.'], ['Kontakt', 'Per Mail.']],
            self::pairs($sections),
            'Jede Zeile mit #-Praefix beginnt einen Abschnitt; Text davor bleibt ohne Überschrift.'
        );
    }

    public function testMarkdownAuszeichnungWirdBereinigt(): void
    {
        $markdown = "# **Fett** Titel\n"
            . "Text mit **fett**, __auch fett__, *kursiv*, `code` und [einem Link](https://example.com).\n\n"
            . "- Punkt eins\n* Punkt zwei\n1. Nummer\n> Zitat <b>mit Tag</b>\n\n---\n![Bild](bild.png) snake_case_name";

        $sections = (new MarkdownTextExtractor())->extract($markdown);

        self::assertCount(1, $sections);
        self::assertSame('Fett Titel', $sections[0]->heading, 'Auszeichnung in der Überschrift wird entfernt.');
        self::assertSame(
            "Text mit fett, auch fett, kursiv, code und einem Link.\n\nPunkt eins\nPunkt zwei\nNummer\nZitat mit Tag\n\nBild snake_case_name",
            $sections[0]->text,
            'Fett, kursiv, Code, Links, Bilder, Listen, Zitate, Trennlinien und HTML werden zu Klartext; Unterstriche in Wörtern bleiben.'
        );
    }

    public function testRautenInCodeBloeckenSindKeineUeberschriften(): void
    {
        $sections = (new MarkdownTextExtractor())->extract("# Setup\n```\n# kein Titel\n```\nFertig.");

        self::assertSame([['Setup', "# kein Titel\nFertig."]], self::pairs($sections));
    }

    public function testUeberschriftOhneTextErgibtKeinenAbschnitt(): void
    {
        $sections = (new MarkdownTextExtractor())->extract("# Leer\n\n# Voll\nInhalt");

        self::assertSame([['Voll', 'Inhalt']], self::pairs($sections));
    }

    public function testKlartextIstEinAbschnittOhneUeberschrift(): void
    {
        $sections = (new MarkdownTextExtractor())->plain("\u{FEFF}# Keine Überschrift\r\n\r\n\r\n\r\nZweiter Absatz  ");

        self::assertSame([['', "# Keine Überschrift\n\nZweiter Absatz"]], self::pairs($sections), 'In .txt-Dateien bleibt # Text, Leerzeilen werden normalisiert.');
        self::assertSame([], (new MarkdownTextExtractor())->plain(" \n "), 'Leerer Text ergibt keinen Abschnitt.');
    }

    /**
     * @param list<ExtractedSection> $sections
     *
     * @return list<array{string, string}>
     */
    private static function pairs(array $sections): array
    {
        return array_map(static fn (ExtractedSection $s): array => [$s->heading, $s->text], $sections);
    }
}
