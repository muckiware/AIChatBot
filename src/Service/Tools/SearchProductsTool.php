<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/** Agent tool "search_products": product search in the current sales channel. */
final class SearchProductsTool implements ToolInterface
{
    public const NAME = 'search_products';

    public const DEFAULT_LIMIT = 8;

    private const ID_ARGUMENTS = ['category_ids', 'properties', 'manufacturer_ids'];

    private const PARAMETERS = [
        'type' => 'object',
        'properties' => [
            'term' => ['type' => 'string', 'description' => 'Search term from the customer question, e.g. a product name or kind of product.'],
            'category_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional category ids (32-char hex). Matches products in any of them, including subcategories.'],
            'properties' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional property option ids (32-char hex). Options of one property group are OR-combined, different groups AND-combined.'],
            'manufacturer_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional manufacturer ids (32-char hex). Matches products of any of them.'],
            'price_min' => ['type' => 'number', 'minimum' => 0, 'description' => 'Optional minimum price in the shop currency.'],
            'price_max' => ['type' => 'number', 'minimum' => 0, 'description' => 'Optional maximum price in the shop currency.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'Maximum number of products to return, default 8.'],
        ],
        'required' => ['term'],
        'additionalProperties' => false,
    ];

    private readonly ToolArgumentValidator $validator;

    public function __construct(
        private readonly SalesChannelRepository $productRepository,
        private readonly ProductSearchCriteriaBuilder $criteriaBuilder,
        private readonly ProductLinkBuilder $linkBuilder,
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
        return 'Search the shop\'s products by term, optionally filtered by categories, property options and price range. '
            . 'Returns the number of matching products and for each: name, product number, price, currency and link. '
            . 'Use it for every question about products or prices; never invent products.';
    }

    public function parameters(): array
    {
        return self::PARAMETERS;
    }

    public function execute(array $arguments, SalesChannelContext $context): ToolResult
    {
        $error = $this->validator->validate($this->parameters(), $arguments) ?? self::validateIds($arguments);
        if ($error !== null) {
            return ToolResult::fromError($error);
        }

        $limit = \is_int($arguments['limit'] ?? null) || \is_float($arguments['limit'] ?? null)
            ? (int) $arguments['limit']
            : self::DEFAULT_LIMIT;

        try {
            $result = $this->productRepository->search($this->criteriaBuilder->build($arguments, $limit, $context), $context);
        } catch (\Throwable $exception) {
            $this->logger->error('AiChat search_products failed', ['exception' => $exception::class]);

            return ToolResult::fromError('Product search failed');
        }

        $total = $result->getTotal();
        $items = array_map(static fn (ProductCard $card): array => $card->toArray(), $this->cards($result->getEntities(), $context));

        return ToolResult::fromData(['total' => $total, 'items' => $items, 'limit' => $limit, 'isEmpty' => $total === 0], $total === 0);
    }

    /**
     * @return list<ProductCard>
     */
    private function cards(EntityCollection $products, SalesChannelContext $context): array
    {
        $products = array_values(array_filter(
            $products->getElements(),
            static fn (mixed $product): bool => $product instanceof SalesChannelProductEntity
        ));
        /** @var list<SalesChannelProductEntity> $products */
        $links = $this->linkBuilder->build(array_map(static fn (SalesChannelProductEntity $p): string => $p->getId(), $products), $context);
        $currency = $context->getCurrency()->getIsoCode();

        return array_map(static function (SalesChannelProductEntity $product) use ($links, $currency): ProductCard {
            $name = $product->getTranslation('name');

            return new ProductCard(
                $product->getId(),
                \is_string($name) ? $name : (string) $product->getName(),
                $product->getProductNumber(),
                $links[$product->getId()] ?? '',
                $product->getCalculatedPrice()->getUnitPrice(),
                $currency,
            );
        }, $products);
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private static function validateIds(array $arguments): ?string
    {
        foreach (self::ID_ARGUMENTS as $name) {
            foreach ((array) ($arguments[$name] ?? []) as $id) {
                if (!\is_string($id) || !Uuid::isValid(strtolower($id))) {
                    return \sprintf('Argument "%s" must contain only valid ids.', $name);
                }
            }
        }

        return null;
    }
}
