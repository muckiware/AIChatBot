<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Tools;

use AiChat\Service\Tools\CategoryMapping;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CategoryMapping::class)]
final class CategoryMappingTest extends TestCase
{
    private const GRILLS = '0190a1b2c3d4e5f60718293a4b5c6d7e';

    private const COFFEE_A = '0190a1b2c3d4e5f60718293a4b5c6d70';

    private const COFFEE_B = 'ABCDEF0123456789ABCDEF0123456789';

    public function testSchluesselEnthaeltBegriffUnabhaengigVonGrossKleinschreibung(): void
    {
        $mapping = CategoryMapping::fromConfigValue(self::json(['Grills' => [self::GRILLS]]));

        self::assertSame([self::GRILLS], $mapping->idsFor('grill'), '„grill" steckt in „Grills".');
        self::assertSame([self::GRILLS], $mapping->idsFor('  GRILLS  '), 'Begriff wird getrimmt, Schreibweise egal.');
        self::assertNull($mapping->problem);
    }

    public function testBegriffEnthaeltSchluessel(): void
    {
        $mapping = CategoryMapping::fromConfigValue(self::json(['grill' => [self::GRILLS]]));

        self::assertSame([self::GRILLS], $mapping->idsFor('Holzkohle Grills'), 'Der Schlüssel steckt im Begriff.');
    }

    #[DataProvider('keinTreffer')]
    public function testKeinTreffer(string $term): void
    {
        $mapping = CategoryMapping::fromConfigValue(self::json(['Grills' => [self::GRILLS]]));

        self::assertSame([], $mapping->idsFor($term));
    }

    /** @return iterable<string, array{string}> */
    public static function keinTreffer(): iterable
    {
        yield 'anderes Wort' => ['Toaster'];
        yield 'Wortfragment unter der Mindestlänge' => ['gr'];
        yield 'nicht zusammenhängende Teile' => ['gills'];
        yield 'leerer Begriff' => ['   '];
    }

    public function testMehrereTrefferInReihenfolgeOhneDubletten(): void
    {
        $mapping = CategoryMapping::fromConfigValue(self::json([
            'Kaffee' => [self::COFFEE_A, self::COFFEE_B],
            'Kaffeebohnen' => [self::COFFEE_B],
            'Grills' => [self::GRILLS],
        ]));

        self::assertSame([self::COFFEE_A, self::COFFEE_B], $mapping->idsFor('kaffee'));
    }

    public function testIdsWerdenNichtVeraendert(): void
    {
        $mapping = CategoryMapping::fromConfigValue(self::json(['Kaffee' => [self::COFFEE_B]]));

        self::assertSame([self::COFFEE_B], $mapping->idsFor('Kaffee'), 'Großbuchstaben bleiben erhalten.');
    }

    #[DataProvider('leereWerte')]
    public function testLeererWertErgibtKeineEintraegeOhneProblem(mixed $value): void
    {
        $mapping = CategoryMapping::fromConfigValue($value);

        self::assertTrue($mapping->isEmpty());
        self::assertNull($mapping->problem);
    }

    /** @return iterable<string, array{mixed}> */
    public static function leereWerte(): iterable
    {
        yield 'null' => [null];
        yield 'leerer String' => [''];
        yield 'Leerzeichen' => ['  '];
        yield 'leeres Objekt' => ['{}'];
    }

    #[DataProvider('ungueltigeWerte')]
    public function testUngueltigerWertErgibtKeineEintraegeMitHinweis(mixed $value, string $problem): void
    {
        $mapping = CategoryMapping::fromConfigValue($value);

        self::assertTrue($mapping->isEmpty());
        self::assertSame([], $mapping->idsFor('Grills'));
        self::assertSame($problem, $mapping->problem);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function ungueltigeWerte(): iterable
    {
        yield 'kein JSON' => ['{Grills: [', CategoryMapping::PROBLEM_INVALID_JSON];
        yield 'JSON-Liste' => ['["' . self::GRILLS . '"]', CategoryMapping::PROBLEM_NOT_AN_OBJECT];
        yield 'JSON-Zahl' => ['42', CategoryMapping::PROBLEM_NOT_AN_OBJECT];
        yield 'kein String' => [42, CategoryMapping::PROBLEM_NOT_AN_OBJECT];
    }

    public function testUngueltigeBestandteileWerdenEinzelnUebersprungen(): void
    {
        $mapping = CategoryMapping::fromConfigValue(self::json([
            'Grills' => [self::GRILLS, 5, null, '', ['x']],
            'Kaffee' => 'keine Liste',
            'Tee' => ['a' => self::COFFEE_A],
            '  ' => [self::COFFEE_B],
        ]));

        self::assertSame([self::GRILLS], $mapping->idsFor('Grills'), 'Nur die gültige ID bleibt.');
        self::assertSame([], $mapping->idsFor('Kaffee'), 'Ein Wert, der keine Liste ist, entfällt.');
        self::assertSame([], $mapping->idsFor('Tee'), 'Ein JSON-Objekt statt einer Liste entfällt.');
        self::assertSame(CategoryMapping::PROBLEM_SKIPPED_PARTS, $mapping->problem);
    }

    public function testHinweisEnthaeltKeineWerte(): void
    {
        $mapping = CategoryMapping::fromConfigValue('{"Geheimbegriff": 1}');

        self::assertStringNotContainsString('Geheimbegriff', (string) $mapping->problem);
    }

    /** @param array<string, mixed> $value */
    private static function json(array $value): string
    {
        return json_encode($value, \JSON_THROW_ON_ERROR);
    }
}
