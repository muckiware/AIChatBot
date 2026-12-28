<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use AiChat\Service\Retrieval\ContentHit;
use AiChat\Service\Retrieval\ContentRetrieverInterface;
use AiChat\Service\Settings\ContentSearchSettingsProvider;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Agent tool "search_content": best matching passages of the shop's indexed content pages for a customer
 * question, in the customer language or else in the configured fallback languages (topK, minScore and
 * fallbackLanguageIds from AiChatPlugin.config.*).
 */
final class SearchContentTool implements ToolInterface
{
    public const NAME = 'search_content';

    private const PARAMETERS = [
        'type' => 'object',
        'properties' => [
            'query' => ['type' => 'string', 'minLength' => 1, 'description' => 'The complete customer question, word for word as asked (short keywords find fewer passages).'],
        ],
        'required' => ['query'],
        'additionalProperties' => false,
    ];

    private readonly ToolArgumentValidator $validator;

    public function __construct(
        private readonly ContentRetrieverInterface $retriever,
        private readonly ContentSearchSettingsProvider $settingsProvider,
        private readonly LoggerInterface $logger,
    ) {
        $this->validator = new ToolArgumentValidator();
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Searches the shop\'s content pages (shipping, returns, FAQ, terms and similar) for a customer question '
            . 'and returns the best matching passages with title, link and language. '
            . 'Use it for any question that is not about finding a specific product. '
            . 'Answer only from these passages and cite them. '
            . 'A passage with "fallback": true is written in another language than the customer\'s.';
    }

    public function parameters(): array
    {
        return self::PARAMETERS;
    }

    public function execute(array $arguments, SalesChannelContext $context): ToolResult
    {
        $error = $this->validator->validate($this->parameters(), $arguments);
        if ($error !== null) {
            return ToolResult::fromError($error);
        }

        try {
            $settings = $this->settingsProvider->forSalesChannel($context->getSalesChannelId());
            $hits = $this->retriever->retrieve((string) $arguments['query'], $context, $settings->topK, $settings->minScore);
        } catch (\Throwable $exception) {
            $this->logger->error('AiChat search_content failed', ['exception' => $exception::class]);

            return ToolResult::fromError('Content search failed');
        }

        $total = \count($hits);

        return ToolResult::fromData([
            'total' => $total,
            'items' => array_map(static fn (ContentHit $hit): array => $hit->toArray(), $hits),
            'isEmpty' => $total === 0,
        ], $total === 0);
    }
}
