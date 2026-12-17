<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

/** Outcome of one tool call: data for the model, or a short error message it can react to. */
final readonly class ToolResult
{
    /**
     * @param array<array-key, mixed> $data
     */
    public function __construct(
        public array $data,
        public ?string $error = null,
        public bool $isEmpty = false,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromData(array $data, bool $isEmpty = false): self
    {
        return new self($data, null, $isEmpty);
    }

    public static function fromError(string $error): self
    {
        return new self([], $error);
    }
}
