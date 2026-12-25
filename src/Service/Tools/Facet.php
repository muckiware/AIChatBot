<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

/**
 * A facet of get_facets ("manufacturer" or a property group): options with count >= 1, sorted by
 * count descending, then name; at most MAX_OPTIONS.
 */
final readonly class Facet
{
    public const MAX_OPTIONS = 10;

    /** @var list<FacetOption> */
    public array $options;

    /**
     * @param list<FacetOption> $options
     */
    public function __construct(
        public string $name,
        array $options,
    ) {
        $options = array_values(array_filter($options, static fn (FacetOption $option): bool => $option->count >= 1));
        usort($options, static fn (FacetOption $a, FacetOption $b): int => [$b->count, mb_strtolower($a->name), $a->id]
            <=> [$a->count, mb_strtolower($b->name), $b->id]);

        $this->options = \array_slice($options, 0, self::MAX_OPTIONS);
    }

    public function isEmpty(): bool
    {
        return $this->options === [];
    }

    /**
     * @return array{name: string, options: list<array{id: string, name: string, count: int}>}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'options' => array_map(static fn (FacetOption $option): array => $option->toArray(), $this->options),
        ];
    }
}
