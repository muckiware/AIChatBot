<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Retrieval;

use AiChat\Service\Retrieval\Cosine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Cosine::class)]
final class CosineTest extends TestCase
{
    private const DELTA = 0.0001;

    public function testIdentischeVektorenErgebenEins(): void
    {
        self::assertEqualsWithDelta(1.0, Cosine::similarity([0.3, -1.2, 4.0], [0.3, -1.2, 4.0]), self::DELTA);
    }

    public function testOrthogonaleVektorenErgebenNull(): void
    {
        self::assertEqualsWithDelta(0.0, Cosine::similarity([1.0, 0.0], [0.0, 2.0]), self::DELTA);
    }

    public function testEntgegengesetzteVektorenErgebenMinusEins(): void
    {
        self::assertEqualsWithDelta(-1.0, Cosine::similarity([1.0, 2.0, 3.0], [-1.0, -2.0, -3.0]), self::DELTA);
    }

    public function testVerschiedeneLaengenWerfenInvalidArgumentException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Cosine::similarity([1.0, 2.0], [1.0, 2.0, 3.0]);
    }
}
