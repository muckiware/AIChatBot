<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

/** One narrowing option of a facet: id for search_products, translated name, number of product families. */
final readonly class FacetOption
{
    public function __construct(
        public string $id,
        public string $name,
        public int $count,
    ) {
    }

    /**
     * @return array{id: string, name: string, count: int}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'count' => $this->count];
    }
}
