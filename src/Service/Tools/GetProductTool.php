<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Agent tool "get_product": details of one product (description, properties, variants with
 * availability) by product or variant id; a variant id resolves to its parent.
 */
final class GetProductTool implements ToolInterface
{
    public const NAME = 'get_product';

    public const DESCRIPTION_MAX_LENGTH = 1000;

    public const MAX_VARIANTS = 20;

    private const PARAMETERS = [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'description' => 'Product id (32-char hex) from search_products, or a variant id from get_product.'],
        ],
        'required' => ['id'],
        'additionalProperties' => false,
    ];

    private readonly ToolArgumentValidator $validator;

    private readonly ProductDetailLoader $loader;

    public function __construct(
        SalesChannelRepository $productRepository,
        private readonly ProductLinkBuilder $linkBuilder,
        private readonly LoggerInterface $logger,
    ) {
        $this->validator = new ToolArgumentValidator();
        $this->loader = new ProductDetailLoader($productRepository);
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Returns the details of one product by its id, such as description, properties and variants with availability. '
            . 'Call it when the customer asks about a specific product. '
            . 'Ids come from search_products or get_product (variant ids).';
    }

    public function parameters(): array
    {
        return self::PARAMETERS;
    }

    public function execute(array $arguments, SalesChannelContext $context): ToolResult
    {
        $error = $this->validator->validate($this->parameters(), $arguments);
        $id = strtolower((string) ($arguments['id'] ?? ''));
        if ($error === null && !Uuid::isValid($id)) {
            $error = 'Argument "id" must be a valid id.';
        }
        if ($error !== null) {
            return ToolResult::fromError($error);
        }

        try {
            $data = $this->details($id, $context);
        } catch (\Throwable $exception) {
            $this->logger->error('AiChat get_product failed', ['exception' => $exception::class]);

            return ToolResult::fromError('Product detail failed');
        }

        return $data === null ? ToolResult::fromError('Product not found') : ToolResult::fromData($data);
    }

    /**
     * @return array<string, mixed>|null null if no visible product has this id
     */
    private function details(string $id, SalesChannelContext $context): ?array
    {
        $product = $this->loader->mainProduct($id, $context);
        if ($product === null) {
            return null;
        }

        $link = $this->linkBuilder->build([$product->getId()], $context)[$product->getId()] ?? '';
        $variants = array_map(self::variant(...), $this->loader->variants($product->getId(), $context));
        usort($variants, ProductVariant::compare(...));
        $description = $product->getTranslation('description');

        return ProductCard::fromProduct($product, $link, $context->getCurrency()->getIsoCode())->toArray() + [
            'description' => HtmlToPlainText::convert(\is_string($description) ? $description : '', self::DESCRIPTION_MAX_LENGTH),
            'properties' => array_map(static fn (ProductProperty $p): array => $p->toArray(), self::properties($product)),
            'variants' => array_map(static fn (ProductVariant $v): array => $v->toArray(), \array_slice($variants, 0, self::MAX_VARIANTS)),
            'variantCount' => \count($variants),
            'available' => $product->getAvailable(),
            'isEmpty' => false,
        ];
    }

    /**
     * @return list<ProductProperty> sorted by group name, then option name
     */
    private static function properties(SalesChannelProductEntity $product): array
    {
        $properties = [];
        foreach ($product->getProperties() ?? [] as $option) {
            $properties[] = new ProductProperty(self::translated($option->getGroup()?->getTranslation('name')), self::translated($option->getTranslation('name')));
        }
        usort($properties, ProductProperty::compare(...));

        return $properties;
    }

    /** Options in group order as built by Shopware's ProductVariationBuilder ("variation"). */
    private static function variant(SalesChannelProductEntity $variant): ProductVariant
    {
        $options = array_values(array_map(static fn (array $entry): string => self::translated($entry['option'] ?? null), $variant->getVariation()));

        return new ProductVariant(
            $variant->getId(),
            self::translated($variant->getTranslation('name')),
            $options,
            $variant->getCalculatedPrice()->getUnitPrice(),
            $variant->getAvailable(),
        );
    }

    private static function translated(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
