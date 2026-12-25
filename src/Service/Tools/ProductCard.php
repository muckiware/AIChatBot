<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;

/** One product as the model sees it; price as shown to the customer in the sales channel context. */
final readonly class ProductCard
{
    public function __construct(
        public string $productId,
        public string $name,
        public string $productNumber,
        public string $link,
        public float $price,
        public string $currency,
    ) {
    }

    /** Translated name and unit price in the tax state of the context (the price the customer sees). */
    public static function fromProduct(SalesChannelProductEntity $product, string $link, string $currency): self
    {
        $name = $product->getTranslation('name');

        return new self(
            $product->getId(),
            \is_string($name) ? $name : (string) $product->getName(),
            $product->getProductNumber(),
            $link,
            $product->getCalculatedPrice()->getUnitPrice(),
            $currency,
        );
    }

    /**
     * @return array{productId: string, name: string, productNumber: string, link: string, price: float, currency: string}
     */
    public function toArray(): array
    {
        return [
            'productId' => $this->productId,
            'name' => $this->name,
            'productNumber' => $this->productNumber,
            'link' => $this->link,
            'price' => $this->price,
            'currency' => $this->currency,
        ];
    }
}
