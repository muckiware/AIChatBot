<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

/** One property option of a product: translated group name and option name. */
final readonly class ProductProperty
{
    public function __construct(
        public string $name,
        public string $value,
    ) {
    }

    /** Order by group name, then option name (byte-wise, strcmp). */
    public static function compare(self $a, self $b): int
    {
        return strcmp($a->name, $b->name) ?: strcmp($a->value, $b->value);
    }

    /**
     * @return array{name: string, value: string}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'value' => $this->value];
    }
}
