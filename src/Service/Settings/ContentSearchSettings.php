<?php declare(strict_types=1);

namespace AiChat\Service\Settings;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Settings of the content search (search_content) of one sales channel. Invalid values fall back to the
 * defaults. The fields are edited in config.xml (card "Index"), see docs/settings.md.
 */
final readonly class ContentSearchSettings
{
    public const DEFAULT_TOP_K = 5;

    public const MIN_TOP_K = 1;

    public const MAX_TOP_K = 20;

    public const DEFAULT_MIN_SCORE = 0.5;

    /**
     * @param list<string> $fallbackLanguageIds lower-case hex ids, never empty
     */
    public function __construct(
        public int $topK,
        public float $minScore,
        public array $fallbackLanguageIds,
    ) {
    }

    /**
     * @param mixed $topK                integer 1–20 (also as numeric string)
     * @param mixed $minScore            number 0–1 (also as numeric string)
     * @param mixed $fallbackLanguageIds JSON list of hex language ids, or an already decoded list
     */
    public static function fromConfigValues(mixed $topK, mixed $minScore, mixed $fallbackLanguageIds): self
    {
        return new self(self::topK($topK), self::minScore($minScore), self::fallbackLanguageIds($fallbackLanguageIds));
    }

    private static function topK(mixed $value): int
    {
        $number = self::number($value);
        if ($number === null || floor($number) !== $number || $number < self::MIN_TOP_K || $number > self::MAX_TOP_K) {
            return self::DEFAULT_TOP_K;
        }

        return (int) $number;
    }

    private static function minScore(mixed $value): float
    {
        $number = self::number($value);

        return $number === null || $number < 0.0 || $number > 1.0 ? self::DEFAULT_MIN_SCORE : $number;
    }

    private static function number(mixed $value): ?float
    {
        if (\is_int($value) || \is_float($value) || (\is_string($value) && is_numeric(trim($value)))) {
            return (float) (\is_string($value) ? trim($value) : $value);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function fallbackLanguageIds(mixed $value): array
    {
        if (\is_string($value)) {
            try {
                $value = json_decode($value, true, 4, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $value = null;
            }
        }

        $ids = [];
        if (\is_array($value) && array_is_list($value)) {
            foreach ($value as $id) {
                if (\is_string($id) && Uuid::isValid(strtolower($id))) {
                    $ids[] = strtolower($id);
                }
            }
        }

        return $ids === [] ? [Defaults::LANGUAGE_SYSTEM] : array_values(array_unique($ids));
    }
}
