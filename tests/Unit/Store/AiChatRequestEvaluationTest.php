<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Store;

use AiChat\Store\AiChatRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AiChatRequest::class)]
final class AiChatRequestEvaluationTest extends TestCase
{
    public function testEvaluationsSitzungBeginntMitEvalUndDieFrageWirdGetrimmt(): void
    {
        $request = AiChatRequest::forEvaluation('eval-0123456789abcdef0123456789abcdef', '  Was kostet der Versand?  ');

        self::assertSame('eval-0123456789abcdef0123456789abcdef', $request->sessionId);
        self::assertSame('Was kostet der Versand?', $request->message);
    }

    public function testOhnePraefixWirdAbgelehnt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AiChatRequest::forEvaluation('0123456789abcdef0123456789abcdef', 'Frage');
    }

    public function testLeereFrageWirdAbgelehnt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AiChatRequest::forEvaluation('eval-1', '   ');
    }

    public function testDieRouteNimmtKeineEvaluationsSitzung(): void
    {
        self::assertNull(AiChatRequest::fromArray(['sessionId' => 'eval-0123456789abcdef0123456789abcdef', 'message' => 'Frage']), 'Die Route bleibt bei UUID oder 32 Hex.');
    }
}
