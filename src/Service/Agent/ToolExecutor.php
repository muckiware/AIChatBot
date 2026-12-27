<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use AiChat\Service\Tools\ToolArgumentValidator;
use AiChat\Service\Tools\ToolInterface;
use AiChat\Service\Tools\ToolResult;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Runs tools in the sales channel context of one dialogue turn (created per turn): checks the
 * arguments with ToolArgumentValidator (the tool is not called on an error), then executes the tool.
 * Every exception becomes an error result. The log gets tool name, duration, hits or exception
 * class; never arguments, messages or answer texts. Every call is also handed to the recorder
 * (name, arguments, hits, duration, status), which decides itself what it stores.
 */
final readonly class ToolExecutor implements ToolExecutorInterface
{
    public const FAILED_MESSAGE = 'Tool execution failed';

    private ToolArgumentValidator $validator;

    public function __construct(
        private SalesChannelContext $context,
        private LoggerInterface $logger,
        private AgentClockInterface $clock = new SystemAgentClock(),
        private ToolCallRecorder $recorder = new NullToolCallRecorder(),
    ) {
        $this->validator = new ToolArgumentValidator();
    }

    public function execute(ToolInterface $tool, array $arguments): ToolResult
    {
        $startedAt = $this->clock->now();

        $error = $this->validator->validate($tool->parameters(), $arguments);
        if ($error !== null) {
            $this->log($tool, $startedAt, ['outcome' => 'invalid_arguments']);
            $this->record($tool, $arguments, $startedAt, ToolCallRecord::STATUS_INVALID);

            return ToolResult::fromError($error);
        }

        try {
            $result = $tool->execute($arguments, $this->context);
        } catch (\Throwable $exception) {
            $this->logger->error('AiChat tool failed', $this->context($tool, $startedAt) + ['outcome' => 'exception', 'exception' => $exception::class]);
            $this->record($tool, $arguments, $startedAt, ToolCallRecord::STATUS_EXCEPTION);

            return ToolResult::fromError(self::FAILED_MESSAGE);
        }

        $outcome = self::outcome($result);
        $this->log($tool, $startedAt, $outcome);
        $this->record($tool, $arguments, $startedAt, $outcome['outcome'], $outcome['hits'] ?? null);

        return $result;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function log(ToolInterface $tool, float $startedAt, array $details): void
    {
        $this->logger->info('AiChat tool executed', $this->context($tool, $startedAt) + $details);
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private function record(ToolInterface $tool, array $arguments, float $startedAt, string $status, ?int $hits = null): void
    {
        $this->recorder->record(new ToolCallRecord($tool->name(), $arguments, $hits, $this->durationMs($startedAt), $status));
    }

    /**
     * @return array{tool: string, durationMs: int}
     */
    private function context(ToolInterface $tool, float $startedAt): array
    {
        return ['tool' => $tool->name(), 'durationMs' => $this->durationMs($startedAt)];
    }

    private function durationMs(float $startedAt): int
    {
        return (int) round(($this->clock->now() - $startedAt) * 1000);
    }

    /**
     * @return array{outcome: string, hits?: int}
     */
    private static function outcome(ToolResult $result): array
    {
        if ($result->error !== null) {
            return ['outcome' => ToolCallRecord::STATUS_ERROR];
        }

        return ['outcome' => $result->isEmpty ? ToolCallRecord::STATUS_EMPTY : ToolCallRecord::STATUS_OK, 'hits' => self::hits($result)];
    }

    /** "total" of the result, else the number of "items", else 0 or 1 by isEmpty. */
    private static function hits(ToolResult $result): int
    {
        $total = $result->data['total'] ?? null;
        if (\is_int($total)) {
            return $total;
        }

        $items = $result->data['items'] ?? null;
        if (\is_array($items)) {
            return \count($items);
        }

        return $result->isEmpty ? 0 : 1;
    }
}
