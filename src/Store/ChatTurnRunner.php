<?php declare(strict_types=1);

namespace AiChat\Store;

use AiChat\Service\Agent\AgentClockInterface;
use AiChat\Service\Agent\AgentErrorCode;
use AiChat\Service\Agent\AgentEvent;
use AiChat\Service\Agent\AgentLimits;
use AiChat\Service\Agent\AgentLoop;
use AiChat\Service\Agent\AgentRequest;
use AiChat\Service\Agent\CustomerLanguage;
use AiChat\Service\Agent\PromptBuilder;
use AiChat\Service\Agent\ToolExecutor;
use AiChat\Service\Llm\LlmConfig;
use AiChat\Service\Logging\ChatLogger;
use AiChat\Service\Settings\AiChatSettings;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * One dialogue turn of the storefront chat after all checks: opens the session in the chat log, reads
 * the earlier turns, logs the question, and returns the producer that runs the agent and streams its
 * events. After the turn the answer (if any) is logged and the usage of the final "done" or "error"
 * event is added to the session, so failed turns count against the daily budget as well.
 * Questions, answers and session ids are never written to the PSR log.
 */
final readonly class ChatTurnRunner
{
    /** Seconds the model call may take longer than the time budget of the turn. */
    public const TIMEOUT_MARGIN_SECONDS = 10;

    public function __construct(
        private AgentLoop $agentLoop,
        private ChatLogger $chatLogger,
        private AgentToolList $tools,
        private LoggerInterface $logger,
        private AgentClockInterface $clock,
    ) {
    }

    /**
     * @return \Closure(EventWriter): void producer of the events (SseWriter for the route)
     */
    public function start(AiChatRequest $input, AiChatSettings $settings, SalesChannelContext $context, ChatTurnContext $turn): \Closure
    {
        $sessionId = $this->chatLogger->startSession($context->getSalesChannelId(), $input->sessionId, $turn->language->locale);
        $earlierTurns = $this->chatLogger->recentTurns($sessionId, PromptBuilder::MAX_TURNS);
        $messageId = $this->chatLogger->logMessage($sessionId, 'user', $input->message, null);

        $request = $this->agentRequest($input, $settings, $turn, $earlierTurns);
        $executor = new ToolExecutor($context, $this->logger, $this->clock, new ChatLogToolCallRecorder($this->chatLogger, $sessionId, $messageId));

        return function (EventWriter $writer) use ($request, $executor, $input, $sessionId): void {
            $sink = new SseEventSink($writer, $input->sessionId);
            $this->runAgent($request, $executor, $sink);
            $this->logOutcome($sessionId, $sink);
        };
    }

    /**
     * @param list<array{role: 'user'|'assistant', text: string}> $earlierTurns
     */
    private function agentRequest(AiChatRequest $input, AiChatSettings $settings, ChatTurnContext $turn, array $earlierTurns): AgentRequest
    {
        $llmConfig = new LlmConfig(
            $settings->llmBaseUrl,
            $settings->llmApiKey(),
            $settings->llmModel,
            $settings->temperature,
            0,
            $settings->timeBudgetSeconds + self::TIMEOUT_MARGIN_SECONDS,
        );
        $limits = new AgentLimits($settings->maxSteps, $settings->timeBudgetSeconds, max(1, $turn->tokenBudget));

        return new AgentRequest($turn->language, $earlierTurns, $input->message, $settings->systemPrompt, $llmConfig, $this->tools->all(), $limits, $settings->addressForm, $settings->contactUrl);
    }

    /** Runs the loop; an unexpected failure still ends the stream with an error event. */
    private function runAgent(AgentRequest $request, ToolExecutor $executor, SseEventSink $sink): void
    {
        try {
            $this->agentLoop->run($request, $executor, $sink);
        } catch (\Throwable $exception) {
            $this->logger->error('AiChat dialogue turn failed', ['exception' => $exception::class]);
            if (!$sink->isFinished()) {
                $code = AgentErrorCode::ProviderUnavailable;
                $sink->emit(new AgentEvent(AgentEvent::ERROR, ['code' => $code->value, 'message' => $code->message($request->language, $request->addressForm)]));
            }
        }
    }

    private function logOutcome(string $sessionId, SseEventSink $sink): void
    {
        $answer = $sink->answerText();
        if (trim($answer) !== '') {
            $this->chatLogger->logMessage($sessionId, 'assistant', $answer, null);
        }

        $usage = $sink->usage();
        if ($usage['promptTokens'] > 0 || $usage['completionTokens'] > 0) {
            $this->chatLogger->addUsage($sessionId, $usage['promptTokens'], $usage['completionTokens']);
        }
    }
}
