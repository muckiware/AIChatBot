<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Agent;

use AiChat\Service\Agent\AgentLimits;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AgentLimits::class)]
final class AgentLimitsTest extends TestCase
{
    public function testStandardwerte(): void
    {
        $limits = new AgentLimits();

        self::assertSame(6, $limits->maxSteps, 'Standard: sechs Modellaufrufe je Zug.');
        self::assertSame(30, $limits->timeBudgetSec, 'Standard: 30 Sekunden.');
        self::assertSame(200000, $limits->tokenBudget, 'Standard: 200000 Token.');
    }

    public function testGrenzwerteSindZulaessig(): void
    {
        self::assertSame(1, (new AgentLimits(maxSteps: 1))->maxSteps);
        self::assertSame(10, (new AgentLimits(maxSteps: 10))->maxSteps);
        self::assertSame(1, (new AgentLimits(timeBudgetSec: 1))->timeBudgetSec);
        self::assertSame(1, (new AgentLimits(tokenBudget: 1))->tokenBudget);
    }

    #[DataProvider('unzulaessigeWerte')]
    public function testUnzulaessigeWerteWerfenEineException(int $maxSteps, int $timeBudgetSec, int $tokenBudget): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AgentLimits($maxSteps, $timeBudgetSec, $tokenBudget);
    }

    /**
     * @return iterable<string, array{int, int, int}>
     */
    public static function unzulaessigeWerte(): iterable
    {
        yield 'maxSteps 0' => [0, 30, 200000];
        yield 'maxSteps 11' => [11, 30, 200000];
        yield 'maxSteps negativ' => [-1, 30, 200000];
        yield 'timeBudgetSec 0' => [6, 0, 200000];
        yield 'timeBudgetSec negativ' => [6, -5, 200000];
        yield 'tokenBudget 0' => [6, 30, 0];
        yield 'tokenBudget negativ' => [6, 30, -1];
    }
}
