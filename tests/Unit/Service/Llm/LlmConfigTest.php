<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Llm;

use AiChat\Service\Llm\LlmConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(LlmConfig::class)]
final class LlmConfigTest extends TestCase
{
    public function testStandardwerte(): void
    {
        $config = new LlmConfig('https://llm.example/v1', '', 'gpt-test');

        self::assertSame(0.2, $config->temperature);
        self::assertSame(0, $config->maxTokens, '0 = max_tokens nicht senden.');
        self::assertSame(LlmConfig::DEFAULT_TIMEOUT, $config->timeout);
        self::assertSame('', $config->apiKey, 'Leerer Schlüssel ist erlaubt.');
    }

    public function testGrenzwerteSindErlaubt(): void
    {
        self::assertSame(0.0, (new LlmConfig('u', 'k', 'm', 0.0))->temperature);
        self::assertSame(2.0, (new LlmConfig('u', 'k', 'm', 2.0, 1, 1))->temperature);
    }

    #[DataProvider('ungueltigeWerte')]
    public function testUngueltigeWerteWerdenAbgewiesen(float $temperature, int $maxTokens, int $timeout, string $meldung): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($meldung);

        new LlmConfig('https://llm.example/v1', 'sk-geheim', 'gpt-test', $temperature, $maxTokens, $timeout);
    }

    /**
     * @return iterable<string, array{float, int, int, string}>
     */
    public static function ungueltigeWerte(): iterable
    {
        yield 'Temperatur negativ' => [-0.1, 0, 60, 'LLM temperature must be between 0 and 2.'];
        yield 'Temperatur über 2' => [2.01, 0, 60, 'LLM temperature must be between 0 and 2.'];
        yield 'Temperatur NaN' => [\NAN, 0, 60, 'LLM temperature must be between 0 and 2.'];
        yield 'maxTokens negativ' => [0.2, -1, 60, 'LLM max tokens must not be negative.'];
        yield 'Zeitlimit 0' => [0.2, 0, 0, 'LLM timeout must be at least 1 second.'];
    }
}
