<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Agent;

use AiChat\Service\Tools\ToolInterface;
use AiChat\Service\Tools\ToolResult;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/** Tool with fixed name, description and schema; the prompt builder never executes it. */
final readonly class FakeTool implements ToolInterface
{
    /**
     * @param array<string, mixed> $parameters
     */
    public function __construct(
        private string $name,
        private string $description,
        private array $parameters,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return $this->description;
    }

    public function parameters(): array
    {
        return $this->parameters;
    }

    public function execute(array $arguments, SalesChannelContext $context): ToolResult
    {
        throw new \LogicException('FakeTool is not executable.');
    }
}
