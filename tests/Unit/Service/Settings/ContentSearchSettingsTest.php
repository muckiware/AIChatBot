<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Settings;

use AiChat\Service\Settings\ContentSearchSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;

#[CoversClass(ContentSearchSettings::class)]
final class ContentSearchSettingsTest extends TestCase
{
    private const GERMAN = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';

    private const FRENCH = '0a6e3b1ff1b54e4c9a0d0f7c2c3a1b2d';

    public function testOhneWerteGeltenDieStandards(): void
    {
        $settings = ContentSearchSettings::fromConfigValues(null, null, null);

        self::assertSame(5, $settings->topK);
        self::assertSame(0.5, $settings->minScore);
        self::assertSame([Defaults::LANGUAGE_SYSTEM], $settings->fallbackLanguageIds, 'Ohne Liste ist die System-Standardsprache die Ausweichsprache.');
    }

    public function testZulaessigeWerteWerdenUebernommen(): void
    {
        $settings = ContentSearchSettings::fromConfigValues(3, 0.7, json_encode([self::GERMAN, strtoupper(self::FRENCH)]));

        self::assertSame(3, $settings->topK);
        self::assertSame(0.7, $settings->minScore);
        self::assertSame([self::GERMAN, self::FRENCH], $settings->fallbackLanguageIds, 'IDs werden klein geschrieben übernommen, Reihenfolge bleibt.');
    }

    public function testZahlenAlsTextUndGrenzwerteSindZulaessig(): void
    {
        self::assertSame(20, ContentSearchSettings::fromConfigValues('20', '1', null)->topK);
        self::assertSame(1, ContentSearchSettings::fromConfigValues(1, 0, null)->topK);
        self::assertSame(1.0, ContentSearchSettings::fromConfigValues(null, '1', null)->minScore);
        self::assertSame(0.0, ContentSearchSettings::fromConfigValues(null, 0, null)->minScore);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidTopK(): iterable
    {
        yield 'null' => [0];
        yield 'zu groß' => [21];
        yield 'negativ' => [-1];
        yield 'Bruch' => [2.5];
        yield 'Text' => ['viele'];
        yield 'Bool' => [true];
    }

    #[DataProvider('invalidTopK')]
    public function testUnzulaessigesTopKFaelltAufDenStandard(mixed $value): void
    {
        self::assertSame(ContentSearchSettings::DEFAULT_TOP_K, ContentSearchSettings::fromConfigValues($value, null, null)->topK);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidMinScore(): iterable
    {
        yield 'zu groß' => [3];
        yield 'negativ' => [-0.1];
        yield 'Text' => ['hoch'];
        yield 'Bool' => [false];
    }

    #[DataProvider('invalidMinScore')]
    public function testUnzulaessigesMinScoreFaelltAufDenStandard(mixed $value): void
    {
        self::assertSame(ContentSearchSettings::DEFAULT_MIN_SCORE, ContentSearchSettings::fromConfigValues(null, $value, null)->minScore);
    }

    public function testUngueltigeEintraegeDerAusweichsprachenEntfallen(): void
    {
        $settings = ContentSearchSettings::fromConfigValues(null, null, json_encode(['kein-hex', 5, self::FRENCH, self::FRENCH, null]));

        self::assertSame([self::FRENCH], $settings->fallbackLanguageIds, 'Ungültige Einträge und Dubletten entfallen.');
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadableFallbacks(): iterable
    {
        yield 'leerer Text' => [''];
        yield 'kaputtes JSON' => ['[kein json'];
        yield 'Objekt' => ['{"a": "' . self::FRENCH . '"}'];
        yield 'leere Liste' => ['[]'];
        yield 'nur ungültige' => ['["x"]'];
        yield 'Zahl' => [5];
    }

    #[DataProvider('unreadableFallbacks')]
    public function testLeereOderUnlesbareAusweichsprachenErgebenDieSystemsprache(mixed $value): void
    {
        self::assertSame([Defaults::LANGUAGE_SYSTEM], ContentSearchSettings::fromConfigValues(null, null, $value)->fallbackLanguageIds);
    }

    public function testEineBereitsGeleseneListeWirdAuchAngenommen(): void
    {
        self::assertSame([self::FRENCH], ContentSearchSettings::fromConfigValues(null, null, [self::FRENCH])->fallbackLanguageIds);
    }
}
