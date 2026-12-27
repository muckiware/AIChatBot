<?php declare(strict_types=1);

namespace AiChat\Store;

use AiChat\Service\Tools\GetCategoriesTool;
use AiChat\Service\Tools\GetFacetsTool;
use AiChat\Service\Tools\GetProductTool;
use AiChat\Service\Tools\SearchContentTool;
use AiChat\Service\Tools\SearchProductsTool;
use AiChat\Service\Tools\ToolInterface;

/**
 * The tools of the storefront agent in fixed order (order of the tool schemas for the model):
 * search_products, get_categories, get_facets, get_product, search_content. Autowired with the five
 * tool services (services.xml).
 */
final readonly class AgentToolList
{
    public function __construct(
        private SearchProductsTool $searchProducts,
        private GetCategoriesTool $getCategories,
        private GetFacetsTool $getFacets,
        private GetProductTool $getProduct,
        private SearchContentTool $searchContent,
    ) {
    }

    /** @return list<ToolInterface> */
    public function all(): array
    {
        return [$this->searchProducts, $this->getCategories, $this->getFacets, $this->getProduct, $this->searchContent];
    }
}
