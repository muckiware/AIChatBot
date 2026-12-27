<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/** One executed tool call for the chat log: name, arguments, hits, duration and status. */
final readonly class ToolCallRecord
{
    public const STATUS_OK = 'ok';

    public const STATUS_EMPTY = 'empty';

    public const STATUS_ERROR = 'error';

    public const STATUS_INVALID = 'invalid';

    public const STATUS_EXCEPTION = 'exception';

    /**
     * @param array<array-key, mixed> $arguments   decoded arguments from the model (may contain customer text)
     * @param int|null                $resultCount hits for ok/empty, null for errors
     * @param string                  $status      one of the STATUS_* constants
     */
    public function __construct(
        public string $tool,
        public array $arguments,
        public ?int $resultCount,
        public int $durationMs,
        public string $status,
    ) {
    }
}
