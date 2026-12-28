<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use AiChat\Service\Llm\LlmClientInterface;
use AiChat\Service\Llm\LlmException;
use AiChat\Service\Llm\LlmResult;
use Psr\Log\LoggerInterface;

/**
 * Loop of one dialogue turn: builds the prompt, streams the model (text fragments become "token"
 * events at once), runs the requested tools and hands their results back to the model until it
 * answers without tool calls or a limit applies. Ends with exactly one "done" or "error" event.
 * Pure orchestration; questions, arguments and answers are never logged.
 */
final readonly class AgentLoop
{
    /** Tool results in a row that were empty or errors before the turn ends with "no_results". */
    public const MAX_EMPTY_RESULTS = 4;

    private ToolCallHandler $toolCallHandler;

    public function __construct(
        private LlmClientInterface $llmClient,
        private PromptBuilder $promptBuilder,
        private LoggerInterface $logger,
        private AgentClockInterface $clock,
    ) {
        $this->toolCallHandler = new ToolCallHandler();
    }

    public function run(AgentRequest $request, ToolExecutorInterface $executor, AgentEventSink $sink): void
    {
        $prompt = $this->promptBuilder->build($request->language, $request->turns, $request->message, $request->shopNotes, $request->tools, $request->addressForm, $request->contactUrl);
        $run = new AgentRun($request, $prompt, $executor, $sink);
        $run->deadline = $this->clock->now() + $request->limits->timeBudgetSec;

        try {
            $outcome = $this->steps($run);
        } catch (AgentTimeLimitReached) {
            $outcome = AgentTurnStatus::TimeLimit;
        } catch (LlmException $exception) {
            $this->logger->warning('AiChat model call failed', ['exception' => $exception::class, 'statusCode' => $exception->getStatusCode()]);
            $outcome = AgentErrorCode::ProviderUnavailable;
        }

        if ($outcome instanceof AgentErrorCode) {
            $this->fail($run, $outcome);

            return;
        }
        $this->finish($run, $outcome);
    }

    /**
     * @throws AgentTimeLimitReached
     * @throws LlmException
     */
    private function steps(AgentRun $run): AgentTurnStatus|AgentErrorCode
    {
        $limits = $run->request->limits;
        while ($run->modelCalls < $limits->maxSteps) {
            $this->checkTime($run);
            if ($run->usedTokens() >= $limits->tokenBudget) {
                return AgentErrorCode::BudgetExceeded;
            }

            $result = $this->callModel($run);
            if ($result->toolCalls === []) {
                return AgentTurnStatus::Ok;
            }

            $run->addAssistantMessage($result);
            foreach ($result->toolCalls as $call) {
                $this->checkTime($run);
                $this->toolCallHandler->handle($run, $call);
            }
            if ($run->emptyResultsInARow >= self::MAX_EMPTY_RESULTS) {
                return AgentTurnStatus::NoResults;
            }
        }

        return AgentTurnStatus::StepLimit;
    }

    private function callModel(AgentRun $run): LlmResult
    {
        ++$run->modelCalls;
        $result = $this->llmClient->stream(
            $run->request->llmConfig,
            $run->messages,
            $run->prompt->tools,
            function (string $fragment) use ($run): void {
                $this->checkTime($run);
                $run->text .= $fragment;
                $run->sink->emit(new AgentEvent(AgentEvent::TOKEN, ['t' => $fragment]));
            },
        );
        $run->addUsage($result);

        return $result;
    }

    /** @throws AgentTimeLimitReached */
    private function checkTime(AgentRun $run): void
    {
        if ($this->clock->now() > $run->deadline) {
            throw new AgentTimeLimitReached('Time budget of the turn used up');
        }
    }

    private function finish(AgentRun $run, AgentTurnStatus $status): void
    {
        $this->logger->info('AiChat agent turn finished', ['status' => $status->value] + $this->summary($run));
        $run->sink->emit(new AgentEvent(AgentEvent::DONE, [
            'status' => $status->value,
            'text' => $run->text,
            'toolCalls' => $run->toolNames,
            'usage' => $run->usage(),
        ]));
    }

    private function fail(AgentRun $run, AgentErrorCode $code): void
    {
        $this->logger->warning('AiChat agent turn failed', ['code' => $code->value] + $this->summary($run));
        $run->sink->emit(new AgentEvent(AgentEvent::ERROR, [
            'code' => $code->value,
            'message' => $code->message($run->request->language, $run->request->addressForm),
            // Tokens of the model calls so far: the route books them in the daily budget.
            'usage' => $run->usage(),
        ]));
    }

    /**
     * @return array{modelCalls: int, toolCalls: list<string>, promptTokens: int, completionTokens: int}
     */
    private function summary(AgentRun $run): array
    {
        return ['modelCalls' => $run->modelCalls, 'toolCalls' => $run->toolNames] + $run->usage();
    }
}
