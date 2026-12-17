<?php declare(strict_types=1);

namespace AiChat\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class SmokeTest extends TestCase
{
    public function testPluginClassExists(): void
    {
        self::assertTrue(class_exists(\AiChat\AiChatPlugin::class));
    }
}
