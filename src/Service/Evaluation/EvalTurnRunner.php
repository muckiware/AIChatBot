<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

use AiChat\Service\Agent\AgentClockInterface;
use AiChat\Service\Agent\AgentLimits;
use AiChat\Service\Agent\AgentLoop;
use AiChat\Service\Agent\PromptBuilder;
use AiChat\Service\Llm\LlmClientInterface;
use AiChat\Service\Logging\ChatLogger;
use AiChat\Store\AgentToolList;
use AiChat\Store\AiChatRequest;
use AiChat\Store\ChatTurnContext;
use AiChat\Store\ChatTurnRunner;
use Psr\Log\LoggerInterface;

/**
 * Runs one evaluation question as its own dialogue turn through the parts of the route: ChatTurnRunner
 * (chat log, tool executor from the sales channel context, agent loop with prompt and tools) with the
 * settings of the sales channel. No HTTP, no rate limit, no daily budget (token budget of one turn).
 * Only the chat model is wrapped to count its calls.
 */
final readonly class EvalTurnRunner
{
    public function __construct(
        private LlmClientInterface $llmClient,
        private PromptBuilder $promptBuilder,
        private ChatLogger $chatLogger,
        private AgentToolList $tools,
        private LoggerInterface $logger,
        private AgentClockInterface $clock,
    ) {
    }

    /** @param string $clientSessionId new id per question, starting with "eval-" */
    public function run(EvalQuestion $question, EvalEnvironment $environment, string $clientSessionId): TurnObservation
    {
        $llm = new CountingLlmClient($this->llmClient);
        $runner = new ChatTurnRunner(new AgentLoop($llm, $this->promptBuilder, $this->logger, $this->clock), $this->chatLogger, $this->tools, $this->logger, $this->clock);
        $turn = new ChatTurnContext($environment->language, AgentLimits::DEFAULT_TOKEN_BUDGET);

        $startedAt = hrtime(true);
        $recorder = new TurnRecorder($startedAt);
        $producer = $runner->start(AiChatRequest::forEvaluation($clientSessionId, $question->q), $environment->settings, $environment->context, $turn);
        $producer($recorder);

        return $recorder->observation($llm->calls(), (hrtime(true) - $startedAt) / 1e9);
    }
}
