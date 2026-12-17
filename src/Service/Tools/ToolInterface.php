<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\System\SalesChannel\SalesChannelContext;

/** A capability the chat agent can call; name, description and parameters are sent to the model. */
interface ToolInterface
{
    /** Unique function name for the model, e.g. "search_products" (letters, digits, underscore). */
    public function name(): string;

    /** Short, unambiguous English description for the model. */
    public function description(): string;

    /**
     * JSON Schema of the arguments: type "object" with "properties", "required"
     * and optionally "additionalProperties". Supported checks: see ToolArgumentValidator.
     *
     * @return array<string, mixed>
     */
    public function parameters(): array;

    /**
     * @param array<array-key, mixed> $arguments already checked with ToolArgumentValidator
     */
    public function execute(array $arguments, SalesChannelContext $context): ToolResult;
}
