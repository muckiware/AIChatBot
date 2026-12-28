<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Agent tool "get_facets": narrowing options (manufacturer, property groups, price range) of the
 * products matching a term, with the same base rules as search_products. Loads no product entities.
 */
final class GetFacetsTool implements ToolInterface
{
    public const NAME = 'get_facets';

    private const ID_ARGUMENTS = ['category_ids'];

    private const EMPTY_RESULT = ['total' => 0, 'facets' => [], 'price' => null, 'isEmpty' => true];

    private const PARAMETERS = [
        'type' => 'object',
        'properties' => [
            'term' => ['type' => 'string', 'description' => 'Product name or kind of product from the customer question, never a manufacturer, property or category name. An empty string means all products of the shop (e.g. when the customer only names a manufacturer).'],
            'category_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional category ids (32-char hex). Matches products in any of them, including subcategories.'],
            'price_min' => ['type' => 'number', 'minimum' => 0, 'description' => 'Optional minimum price in the shop currency.'],
            'price_max' => ['type' => 'number', 'minimum' => 0, 'description' => 'Optional maximum price in the shop currency.'],
        ],
        'required' => ['term'],
        'additionalProperties' => false,
    ];

    private readonly ToolArgumentValidator $validator;

    public function __construct(
        private readonly SalesChannelRepository $productRepository,
        private readonly ProductSearchCriteriaBuilder $criteriaBuilder,
        private readonly FacetLoader $facetLoader,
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
        return 'Returns the narrowing options (manufacturers, property groups with their options, price range) of the products matching a search term, '
            . 'each option with the number of matching products. Use it before asking the customer a follow-up question. '
            . 'Every option id can be passed back to search_products (properties, manufacturer_ids).';
    }

    public function parameters(): array
    {
        return self::PARAMETERS;
    }

    public function execute(array $arguments, SalesChannelContext $context): ToolResult
    {
        $error = $this->validator->validate($this->parameters(), $arguments)
            ?? IdListArgumentValidator::validate($arguments, self::ID_ARGUMENTS);
        if ($error !== null) {
            return ToolResult::fromError($error);
        }

        try {
            // Only this tool's own arguments reach the criteria (e.g. no unchecked "properties").
            return $this->facets(array_intersect_key($arguments, self::PARAMETERS['properties']), $context);
        } catch (\Throwable $exception) {
            $this->logger->error('AiChat get_facets failed', ['exception' => $exception::class]);

            return ToolResult::fromError('Facet search failed');
        }
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private function facets(array $arguments, SalesChannelContext $context): ToolResult
    {
        $criteria = $this->criteriaBuilder->buildWithoutLimit($arguments, $context);

        $countCriteria = clone $criteria;
        $countCriteria->setLimit(1);
        $countCriteria->setTotalCountMode(Criteria::TOTAL_COUNT_MODE_EXACT);
        $total = $this->productRepository->searchIds($countCriteria, $context)->getTotal();
        if ($total === 0) {
            return ToolResult::fromData(self::EMPTY_RESULT, true);
        }

        FacetAggregations::addTo($criteria);
        $results = $this->productRepository->aggregate($criteria, $context);
        $facets = $this->facetLoader->load(
            FacetAggregations::manufacturerCounts($results),
            FacetAggregations::optionCounts($results),
            $context->getContext()
        );
        $price = FacetAggregations::priceRange($results);

        return ToolResult::fromData([
            'total' => $total,
            'facets' => array_map(static fn (Facet $facet): array => $facet->toArray(), $facets),
            'price' => $price === null ? null : [...$price, 'currency' => $context->getCurrency()->getIsoCode()],
            'isEmpty' => false,
        ]);
    }
}
