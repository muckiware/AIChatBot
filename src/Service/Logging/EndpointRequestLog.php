<?php declare(strict_types=1);

namespace AiChat\Service\Logging;

use AiChat\Service\Llm\LlmResult;
use Psr\Log\LoggerInterface;

/**
 * One info line per request to the chat or embedding endpoint, without content: service, host, HTTP
 * status (0 for transport errors), duration; for chat also the token usage, number of tool calls and
 * finish reason, for embeddings the number of inputs. Never URL path, body, question, answer or key.
 * The values stand in the message as well, because dev.sw.log does not print the context.
 */
final readonly class EndpointRequestLog
{
    public const MESSAGE = 'AiChat endpoint request';

    public function __construct(private LoggerInterface $logger)
    {
    }

    /** @param int $startedAt hrtime(true) before the request */
    public function chat(string $baseUrl, int $status, int $startedAt, ?LlmResult $result): void
    {
        $this->write([
            'service' => 'llm',
            'host' => self::host($baseUrl),
            'status' => $status,
            'durationMs' => self::durationMs($startedAt),
            'promptTokens' => $result?->promptTokens,
            'completionTokens' => $result?->completionTokens,
            'toolCalls' => $result === null ? null : \count($result->toolCalls),
            'finishReason' => $result?->finishReason,
            // A stream that stopped before its end (e.g. time limit of the turn) has no usage yet.
            'aborted' => $result === null && $status > 0 && $status < 400,
        ]);
    }

    /** @param int $startedAt hrtime(true) before the request */
    public function embedding(string $baseUrl, int $status, int $startedAt, int $inputs): void
    {
        $this->write([
            'service' => 'embedding',
            'host' => self::host($baseUrl),
            'status' => $status,
            'durationMs' => self::durationMs($startedAt),
            'inputs' => $inputs,
        ]);
    }

    /** @param array<string, string|int|bool|null> $context */
    private function write(array $context): void
    {
        $pairs = [];
        foreach ($context as $key => $value) {
            $pairs[] = $key . '=' . match (true) {
                $value === null => '-',
                \is_bool($value) => $value ? 'yes' : 'no',
                default => (string) $value,
            };
        }

        $this->logger->info(self::MESSAGE . ' ' . implode(' ', $pairs), $context);
    }

    private static function host(string $baseUrl): string
    {
        $host = parse_url($baseUrl, \PHP_URL_HOST);

        return \is_string($host) ? $host : '';
    }

    private static function durationMs(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
