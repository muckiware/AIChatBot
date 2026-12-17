<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Tools;

use AiChat\Service\Tools\ProductCard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProductCard::class)]
final class ProductCardTest extends TestCase
{
    public function testToArrayLiefertAlleFelderInFesterReihenfolge(): void
    {
        $card = new ProductCard('abc', 'Kaffee Crema', 'SW-1', 'https://shop.example/kaffee', 24.99, 'EUR');

        self::assertSame(
            [
                'productId' => 'abc',
                'name' => 'Kaffee Crema',
                'productNumber' => 'SW-1',
                'link' => 'https://shop.example/kaffee',
                'price' => 24.99,
                'currency' => 'EUR',
            ],
            $card->toArray()
        );
    }
}
