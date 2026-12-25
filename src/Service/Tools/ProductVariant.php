<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

/** One variant of a product as the model sees it; options in the order of their property groups. */
final readonly class ProductVariant
{
    /**
     * @param list<string> $options translated option names
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $options,
        public float $price,
        public bool $available,
    ) {
    }

    /**
     * Order by name, then option names (one by one), then id; byte-wise string comparison (strcmp), so
     * numeric-looking strings such as hex ids are never compared as numbers.
     */
    public static function compare(self $a, self $b): int
    {
        $keysA = [$a->name, ...$a->options];
        $keysB = [$b->name, ...$b->options];
        $count = max(\count($keysA), \count($keysB));
        for ($index = 0; $index < $count; ++$index) {
            $order = strcmp($keysA[$index] ?? '', $keysB[$index] ?? '');
            if ($order !== 0) {
                return $order;
            }
        }

        return strcmp($a->id, $b->id);
    }

    /**
     * @return array{id: string, name: string, options: list<string>, price: float, available: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'options' => $this->options,
            'price' => $this->price,
            'available' => $this->available,
        ];
    }
}
