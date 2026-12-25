<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Tools;

use AiChat\Service\Tools\ProductProperty;
use AiChat\Service\Tools\ProductVariant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProductVariant::class)]
#[CoversClass(ProductProperty::class)]
final class ProductVariantTest extends TestCase
{
    public function testSortierungNachNameDannOptionenDannId(): void
    {
        $variants = [
            new ProductVariant('c', 'Espresso', ['500 g', 'Bohne'], 1.0, true),
            new ProductVariant('b', 'Espresso', ['250 g', 'gemahlen'], 1.0, true),
            new ProductVariant('d', 'Crema', ['1 kg'], 1.0, true),
            new ProductVariant('a', 'Espresso', ['250 g', 'gemahlen'], 1.0, false),
            new ProductVariant('e', 'Espresso', ['250 g', 'Bohne'], 1.0, true),
        ];

        usort($variants, ProductVariant::compare(...));

        self::assertSame(['d', 'e', 'a', 'b', 'c'], array_map(static fn (ProductVariant $v): string => $v->id, $variants));
    }

    public function testIdsWerdenAlsTextVerglichenNichtAlsZahl(): void
    {
        $a = new ProductVariant('1e3', 'X', [], 1.0, true);
        $b = new ProductVariant('999', 'X', [], 1.0, true);

        self::assertLessThan(0, ProductVariant::compare($a, $b), '"1e3" ist als Text kleiner als "999" (als Zahl wäre es 1000).');
    }

    public function testToArrayLiefertAlleFelder(): void
    {
        self::assertSame(
            ['id' => 'a', 'name' => 'Espresso', 'options' => ['1 kg'], 'price' => 34.99, 'available' => false],
            (new ProductVariant('a', 'Espresso', ['1 kg'], 34.99, false))->toArray()
        );
    }

    public function testEigenschaftenNachGruppeDannWert(): void
    {
        $properties = [new ProductProperty('Röstgrad', 'Mittel'), new ProductProperty('Herkunft', 'Kolumbien'), new ProductProperty('Herkunft', 'Brasilien')];

        usort($properties, ProductProperty::compare(...));

        self::assertSame(
            [['name' => 'Herkunft', 'value' => 'Brasilien'], ['name' => 'Herkunft', 'value' => 'Kolumbien'], ['name' => 'Röstgrad', 'value' => 'Mittel']],
            array_map(static fn (ProductProperty $p): array => $p->toArray(), $properties)
        );
    }
}
