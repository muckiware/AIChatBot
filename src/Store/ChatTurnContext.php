<?php declare(strict_types=1);

namespace AiChat\Store;

use AiChat\Service\Agent\CustomerLanguage;

/** What the route has determined for a turn before the agent runs: customer language and token budget. */
final readonly class ChatTurnContext
{
    /**
     * @param int $tokenBudget tokens the turn may use (rest of the daily budget, or the agent default without daily budget)
     */
    public function __construct(
        public CustomerLanguage $language,
        public int $tokenBudget,
    ) {
    }
}
