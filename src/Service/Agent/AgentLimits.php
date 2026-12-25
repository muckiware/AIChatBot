<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/** Limits of one dialogue turn. */
final readonly class AgentLimits
{
    public const DEFAULT_MAX_STEPS = 6;

    public const MAX_MAX_STEPS = 10;

    public const DEFAULT_TIME_BUDGET_SEC = 30;

    public const DEFAULT_TOKEN_BUDGET = 200000;

    /**
     * @param int $maxSteps      model calls per turn, 1 to 10
     * @param int $timeBudgetSec seconds per turn, at least 1; checked before every model and tool call and during the stream
     * @param int $tokenBudget   prompt plus completion tokens of all model calls of the turn, at least 1
     */
    public function __construct(
        public int $maxSteps = self::DEFAULT_MAX_STEPS,
        public int $timeBudgetSec = self::DEFAULT_TIME_BUDGET_SEC,
        public int $tokenBudget = self::DEFAULT_TOKEN_BUDGET,
    ) {
        if ($maxSteps < 1 || $maxSteps > self::MAX_MAX_STEPS) {
            throw new \InvalidArgumentException('Agent max steps must be between 1 and 10.');
        }
        if ($timeBudgetSec < 1) {
            throw new \InvalidArgumentException('Agent time budget must be at least 1 second.');
        }
        if ($tokenBudget < 1) {
            throw new \InvalidArgumentException('Agent token budget must be at least 1.');
        }
    }
}
