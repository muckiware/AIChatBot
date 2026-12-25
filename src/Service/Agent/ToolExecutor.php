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
 * class; never arguments, messages or answer texts.
 */
final readonly class ToolExecutor implements ToolExecutorInterface
{
    public const FAILED_MESSAGE = 'Tool execution failed';

    private ToolArgumentValidator $validator;

    public function __construct(
        private SalesChannelContext $context,
        private LoggerInterface $logger,
        private AgentClockInterface $clock = new SystemAgentClock(),
    ) {
        $this->validator = new ToolArgumentValidator();
    }

    public function execute(ToolInterface $tool, array $arguments): ToolResult
    {
        $startedAt = $this->clock->now();

        $error = $this->validator->validate($tool->parameters(), $arguments);
        if ($error !== null) {
            $this->log($tool, $startedAt, ['outcome' => 'invalid_arguments']);

            return ToolResult::fromError($error);
        }

        try {
            $result = $tool->execute($arguments, $this->context);
        } catch (\Throwable $exception) {
            $this->logger->error('AiChat tool failed', $this->context($tool, $startedAt) + ['outcome' => 'exception', 'exception' => $exception::class]);

            return ToolResult::fromError(self::FAILED_MESSAGE);
        }

        $this->log($tool, $startedAt, self::outcome($result));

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
     * @return array{tool: string, durationMs: int}
     */
    private function context(ToolInterface $tool, float $startedAt): array
    {
        return ['tool' => $tool->name(), 'durationMs' => (int) round(($this->clock->now() - $startedAt) * 1000)];
    }

    /**
     * @return array{outcome: string, hits?: int}
     */
    private static function outcome(ToolResult $result): array
    {
        if ($result->error !== null) {
            return ['outcome' => 'error'];
        }

        return ['outcome' => $result->isEmpty ? 'empty' : 'ok', 'hits' => self::hits($result)];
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
