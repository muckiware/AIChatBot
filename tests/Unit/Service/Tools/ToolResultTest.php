<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Tools;

use AiChat\Service\Tools\ToolResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ToolResult::class)]
final class ToolResultTest extends TestCase
{
    public function testFromDataUebernimmtDatenOhneFehler(): void
    {
        $result = ToolResult::fromData(['products' => [['name' => 'Rotwein']]]);

        self::assertSame(['products' => [['name' => 'Rotwein']]], $result->data);
        self::assertNull($result->error);
        self::assertFalse($result->isEmpty);
    }

    public function testFromDataKannLeeresErgebnisMarkieren(): void
    {
        $result = ToolResult::fromData(['products' => []], true);

        self::assertSame(['products' => []], $result->data);
        self::assertTrue($result->isEmpty);
        self::assertNull($result->error);
    }

    public function testFromErrorSetztFehlerUndLeereDaten(): void
    {
        $result = ToolResult::fromError('Missing required argument "query".');

        self::assertSame('Missing required argument "query".', $result->error);
        self::assertSame([], $result->data);
        self::assertFalse($result->isEmpty);
    }

    public function testKonstruktorHatStandardwerte(): void
    {
        $result = new ToolResult(['a' => 1]);

        self::assertNull($result->error);
        self::assertFalse($result->isEmpty);
    }
}
