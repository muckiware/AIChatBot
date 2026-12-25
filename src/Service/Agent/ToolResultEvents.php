<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use AiChat\Service\Tools\SearchContentTool;
use AiChat\Service\Tools\SearchProductsTool;
use AiChat\Service\Tools\ToolResult;

/**
 * Storefront event for an executed tool result: "products" from search_products, "citations"
 * ({title, url}, without empty URLs and without duplicate URLs) from search_content; nothing for
 * empty or failed results and for other tools.
 */
final class ToolResultEvents
{
    public static function fromResult(string $toolName, ToolResult $result): ?AgentEvent
    {
        $items = $result->data['items'] ?? null;
        if ($result->error !== null || $result->isEmpty || !\is_array($items) || $items === []) {
            return null;
        }

        return match ($toolName) {
            SearchProductsTool::NAME => new AgentEvent(AgentEvent::PRODUCTS, ['items' => array_values($items)]),
            SearchContentTool::NAME => self::citations($items),
            default => null,
        };
    }

    /**
     * @param array<array-key, mixed> $items
     */
    private static function citations(array $items): ?AgentEvent
    {
        $citations = [];
        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $url = $item['url'] ?? null;
            if (!\is_string($url) || trim($url) === '' || isset($citations[$url])) {
                continue;
            }
            $title = $item['title'] ?? null;
            $citations[$url] = ['title' => \is_string($title) ? $title : '', 'url' => $url];
        }

        return $citations === [] ? null : new AgentEvent(AgentEvent::CITATIONS, ['items' => array_values($citations)]);
    }
}
