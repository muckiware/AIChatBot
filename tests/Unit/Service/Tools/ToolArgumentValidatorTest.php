<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Tools;

use AiChat\Service\Tools\ToolArgumentValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ToolArgumentValidator::class)]
final class ToolArgumentValidatorTest extends TestCase
{
    private ToolArgumentValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new ToolArgumentValidator();
    }

    public function testLeeresSchemaUndLeereArgumenteSindGueltig(): void
    {
        self::assertNull($this->validator->validate([], []));
    }

    public function testGueltigeArgumenteErgebenKeinenFehler(): void
    {
        $arguments = ['query' => 'rotwein', 'limit' => 5, 'sort' => 'price-asc', 'inStock' => true, 'maxPrice' => 19.99];

        self::assertNull($this->validator->validate(self::schema(), $arguments));
    }

    public function testFehlendesPflichtfeldErgibtFehlerMitFeldname(): void
    {
        $error = $this->validator->validate(self::schema(), ['limit' => 5]);

        self::assertSame('Missing required argument "query".', $error);
    }

    public function testNullImPflichtfeldGiltAlsFehlend(): void
    {
        $error = $this->validator->validate(self::schema(), ['query' => null]);

        self::assertSame('Missing required argument "query".', $error);
    }

    public function testNullIstFuerOptionaleFelderErlaubt(): void
    {
        $arguments = ['query' => 'wein', 'limit' => null, 'sort' => null, 'inStock' => null, 'tags' => null];

        self::assertNull($this->validator->validate(self::schema(), $arguments));
    }

    public function testUnbekannteFelderWerdenIgnoriert(): void
    {
        self::assertNull($this->validator->validate(self::schema(), ['query' => 'wein', 'foo' => ['bar' => 1]]));
    }

    public function testStringStattIntegerErgibtFehler(): void
    {
        $error = $this->validator->validate(self::schema(), ['query' => 'wein', 'limit' => '5']);

        self::assertSame('Argument "limit" must be of type integer.', $error);
    }

    public function testGanzzahligerFloatGiltAlsInteger(): void
    {
        self::assertNull($this->validator->validate(self::schema(), ['query' => 'wein', 'limit' => 5.0]));
    }

    public function testFloatMitNachkommastellenIstKeinInteger(): void
    {
        $error = $this->validator->validate(self::schema(), ['query' => 'wein', 'limit' => 5.5]);

        self::assertSame('Argument "limit" must be of type integer.', $error);
    }

    public function testNumberAkzeptiertIntegerUndFloat(): void
    {
        self::assertNull($this->validator->validate(self::schema(), ['query' => 'wein', 'maxPrice' => 20]));
        self::assertNull($this->validator->validate(self::schema(), ['query' => 'wein', 'maxPrice' => 20.5]));
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function falscheTypen(): iterable
    {
        yield 'integer statt string' => ['query', 5, 'string'];
        yield 'string statt number' => ['maxPrice', '20', 'number'];
        yield 'bool statt number' => ['maxPrice', true, 'number'];
        yield 'string statt boolean' => ['inStock', 'true', 'boolean'];
        yield 'integer statt boolean' => ['inStock', 1, 'boolean'];
        yield 'string statt array' => ['tags', 'rot', 'array'];
        yield 'objekt statt array' => ['tags', ['a' => 'rot'], 'array'];
        yield 'bool statt integer' => ['limit', true, 'integer'];
    }

    #[DataProvider('falscheTypen')]
    public function testFalscherTypErgibtFehlerMitErwartetemTyp(string $field, mixed $value, string $type): void
    {
        $arguments = ['query' => 'wein', $field => $value];

        $error = $this->validator->validate(self::schema(), $arguments);

        self::assertSame(\sprintf('Argument "%s" must be of type %s.', $field, $type), $error);
    }

    public function testArrayOhneItemsTypPrueftElementeNicht(): void
    {
        self::assertNull($this->validator->validate(self::schema(), ['query' => 'wein', 'any' => [1, 'zwei', true]]));
    }

    public function testArrayMitItemsTypPrueftJedesElement(): void
    {
        self::assertNull($this->validator->validate(self::schema(), ['query' => 'wein', 'tags' => ['rot', 'trocken']]));

        $error = $this->validator->validate(self::schema(), ['query' => 'wein', 'tags' => ['rot', 3]]);

        self::assertSame('Argument "tags" must contain only items of type string.', $error);
    }

    public function testLeeresArrayIstGueltig(): void
    {
        self::assertNull($this->validator->validate(self::schema(), ['query' => 'wein', 'tags' => []]));
    }

    public function testEnumVerletzungNenntErlaubteWerte(): void
    {
        $error = $this->validator->validate(self::schema(), ['query' => 'wein', 'sort' => 'name-desc']);

        self::assertSame('Argument "sort" must be one of: price-asc, price-desc, score.', $error);
    }

    public function testEnumVergleichtTypgenau(): void
    {
        $schema = ['type' => 'object', 'properties' => ['level' => ['type' => 'integer', 'enum' => [1, 2]]]];

        self::assertNull($this->validator->validate($schema, ['level' => 2]));
        self::assertNull($this->validator->validate($schema, ['level' => 2.0]), 'ganzzahliger Float zählt als Integer');
        self::assertSame('Argument "level" must be one of: 1, 2.', $this->validator->validate($schema, ['level' => 3]));
    }

    public function testMinimumUnterschrittenErgibtFehler(): void
    {
        $error = $this->validator->validate(self::schema(), ['query' => 'wein', 'limit' => 0]);

        self::assertSame('Argument "limit" must be >= 1.', $error);
    }

    public function testMaximumUeberschrittenErgibtFehler(): void
    {
        $error = $this->validator->validate(self::schema(), ['query' => 'wein', 'limit' => 11]);

        self::assertSame('Argument "limit" must be <= 10.', $error);
    }

    public function testGrenzwerteSelbstSindErlaubt(): void
    {
        self::assertNull($this->validator->validate(self::schema(), ['query' => 'wein', 'limit' => 1]));
        self::assertNull($this->validator->validate(self::schema(), ['query' => 'wein', 'limit' => 10]));
    }

    public function testMinimumGiltAuchFuerFloatGrenzen(): void
    {
        $error = $this->validator->validate(self::schema(), ['query' => 'wein', 'maxPrice' => -0.01]);

        self::assertSame('Argument "maxPrice" must be >= 0.', $error);
    }

    #[DataProvider('zuKurzeStrings')]
    public function testMinLengthZaehltZeichenNachTrim(string $value): void
    {
        $schema = ['properties' => ['query' => ['type' => 'string', 'minLength' => 2]]];

        $error = $this->validator->validate($schema, ['query' => $value]);

        self::assertSame('Argument "query" must be at least 2 characters long.', $error, 'Leerraum am Rand zählt nicht mit; die Meldung enthält nicht den Wert.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function zuKurzeStrings(): iterable
    {
        yield 'leer' => [''];
        yield 'nur Leerzeichen' => ['   '];
        yield 'Tab und Zeilenumbruch' => ["\t\n"];
        yield 'ein Zeichen mit Leerraum' => ["  x \n"];
    }

    public function testMinLengthZaehltMultibyteZeichenEinzeln(): void
    {
        $schema = ['properties' => ['query' => ['type' => 'string', 'minLength' => 2]]];

        self::assertNull($this->validator->validate($schema, ['query' => ' äö ']), 'Zwei Umlaute sind zwei Zeichen, nicht vier Bytes.');
        self::assertNotNull($this->validator->validate($schema, ['query' => 'ä']));
    }

    public function testMinLengthGiltNurFuerStrings(): void
    {
        $schema = ['properties' => ['tags' => ['type' => 'array', 'minLength' => 1], 'limit' => ['minLength' => 1]]];

        self::assertNull($this->validator->validate($schema, ['tags' => [], 'limit' => 5]));
    }

    public function testFehlermeldungEnthaeltNichtDenUebergebenenWert(): void
    {
        $error = $this->validator->validate(self::schema(), ['query' => 'geheim', 'sort' => 'geheime-frage']);

        self::assertIsString($error);
        self::assertStringNotContainsString('geheim', $error);
    }

    public function testPflichtfeldWirdVorTypGeprueft(): void
    {
        $error = $this->validator->validate(self::schema(), ['limit' => 'x']);

        self::assertSame('Missing required argument "query".', $error);
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
                'maxPrice' => ['type' => 'number', 'minimum' => 0],
                'sort' => ['type' => 'string', 'enum' => ['price-asc', 'price-desc', 'score']],
                'inStock' => ['type' => 'boolean'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'any' => ['type' => 'array'],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ];
    }
}
