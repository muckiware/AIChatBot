<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

/**
 * Shop owner's mapping "generic term => category ids" (system config AiChatPlugin.config.categoryMapping, JSON object).
 * Invalid values yield no entries, invalid parts of single entries are skipped; ids are kept as given.
 * $problem is a short hint for the log (never contains values).
 */
final class CategoryMapping
{
    /**
     * Shorter of key and term must have at least this many characters, so fragments like "gr" do not match.
     */
    public const MIN_MATCH_LENGTH = 3;

    public const PROBLEM_INVALID_JSON = 'value is not valid JSON';

    public const PROBLEM_NOT_AN_OBJECT = 'value is not a JSON object';

    public const PROBLEM_SKIPPED_PARTS = 'invalid entries or ids were skipped';

    /**
     * @param array<string, list<string>> $entries key (trimmed) => category ids
     */
    private function __construct(
        private readonly array $entries,
        public readonly ?string $problem = null,
    ) {
    }

    public static function fromConfigValue(mixed $value): self
    {
        if ($value === null || (\is_string($value) && trim($value) === '')) {
            return new self([]);
        }
        if (\is_string($value)) {
            try {
                $value = json_decode($value, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return new self([], self::PROBLEM_INVALID_JSON);
            }
        }
        if (!\is_array($value) || ($value !== [] && array_is_list($value))) {
            return new self([], self::PROBLEM_NOT_AN_OBJECT);
        }

        return self::fromObject($value);
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /**
     * @return list<string> ids of all entries matching the term, in configuration order, without duplicates
     */
    public function idsFor(string $term): array
    {
        $term = trim($term);
        $ids = [];
        foreach ($this->entries as $key => $entryIds) {
            if (self::matches($key, $term)) {
                $ids = [...$ids, ...$entryIds];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<array-key, mixed> $object
     */
    private static function fromObject(array $object): self
    {
        $entries = [];
        $skipped = false;
        foreach ($object as $key => $ids) {
            $key = trim((string) $key);
            if ($key === '' || !\is_array($ids) || !array_is_list($ids)) {
                $skipped = true;
                continue;
            }
            $valid = array_values(array_filter($ids, static fn (mixed $id): bool => \is_string($id) && $id !== ''));
            $skipped = $skipped || \count($valid) !== \count($ids);
            if ($valid !== []) {
                $entries[$key] = [...($entries[$key] ?? []), ...$valid];
            }
        }

        return new self($entries, $skipped ? self::PROBLEM_SKIPPED_PARTS : null);
    }

    /** Key and term contain each other (case-insensitive), the shorter one with at least MIN_MATCH_LENGTH characters. */
    private static function matches(string $key, string $term): bool
    {
        if (min(mb_strlen($key), mb_strlen($term)) < self::MIN_MATCH_LENGTH) {
            return false;
        }

        return mb_stripos($key, $term) !== false || mb_stripos($term, $key) !== false;
    }
}
