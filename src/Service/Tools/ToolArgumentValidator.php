<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

/**
 * Checks tool arguments from the model against a small JSON-Schema subset
 * (required, type, items.type, enum, minimum, maximum, minLength). Unknown arguments are ignored.
 * Error messages are short English sentences for the model and never contain the given value.
 */
final class ToolArgumentValidator
{
    /**
     * @param array<string, mixed> $schema
     * @param array<array-key, mixed> $arguments
     */
    public function validate(array $schema, array $arguments): ?string
    {
        foreach (self::requiredFields($schema) as $field) {
            if (!isset($arguments[$field])) {
                return \sprintf('Missing required argument "%s".', $field);
            }
        }

        foreach (self::properties($schema) as $name => $definition) {
            $value = $arguments[$name] ?? null;
            if ($value === null) {
                continue;
            }

            $error = $this->validateValue($name, $definition, $value);
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $definition
     */
    private function validateValue(string $name, array $definition, mixed $value): ?string
    {
        $type = \is_string($definition['type'] ?? null) ? $definition['type'] : null;

        if ($type !== null && !self::matchesType($type, $value)) {
            return \sprintf('Argument "%s" must be of type %s.', $name, $type);
        }

        if ($type === 'array' && \is_array($value)) {
            return self::validateItems($name, $definition, $value);
        }

        if ($type === 'integer' && \is_float($value)) {
            $value = (int) $value;
        }

        return self::validateEnum($name, $definition, $value)
            ?? self::validateRange($name, $definition, $value)
            ?? self::validateMinLength($name, $definition, $value);
    }

    /**
     * Counts characters (mb_strlen) after trim, so a value of only whitespace counts as empty.
     *
     * @param array<array-key, mixed> $definition
     */
    private static function validateMinLength(string $name, array $definition, mixed $value): ?string
    {
        $minLength = $definition['minLength'] ?? null;
        if (!\is_string($value) || !\is_int($minLength) || mb_strlen(trim($value)) >= $minLength) {
            return null;
        }

        return \sprintf('Argument "%s" must be at least %d characters long.', $name, $minLength);
    }

    private static function matchesType(string $type, mixed $value): bool
    {
        return match ($type) {
            'string' => \is_string($value),
            'integer' => \is_int($value) || (\is_float($value) && is_finite($value) && floor($value) === $value),
            'number' => \is_int($value) || \is_float($value),
            'boolean' => \is_bool($value),
            'array' => \is_array($value) && array_is_list($value),
            default => true,
        };
    }

    /**
     * @param array<array-key, mixed> $definition
     * @param array<array-key, mixed> $value
     */
    private static function validateItems(string $name, array $definition, array $value): ?string
    {
        $items = $definition['items'] ?? null;
        $itemType = \is_array($items) && \is_string($items['type'] ?? null) ? $items['type'] : null;
        if ($itemType === null) {
            return null;
        }

        foreach ($value as $item) {
            if (!self::matchesType($itemType, $item)) {
                return \sprintf('Argument "%s" must contain only items of type %s.', $name, $itemType);
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $definition
     */
    private static function validateEnum(string $name, array $definition, mixed $value): ?string
    {
        $enum = $definition['enum'] ?? null;
        if (!\is_array($enum) || \in_array($value, $enum, true)) {
            return null;
        }

        $allowed = implode(', ', array_map(self::format(...), $enum));

        return \sprintf('Argument "%s" must be one of: %s.', $name, $allowed);
    }

    /**
     * @param array<array-key, mixed> $definition
     */
    private static function validateRange(string $name, array $definition, mixed $value): ?string
    {
        if (!\is_int($value) && !\is_float($value)) {
            return null;
        }

        $minimum = $definition['minimum'] ?? null;
        if ((\is_int($minimum) || \is_float($minimum)) && $value < $minimum) {
            return \sprintf('Argument "%s" must be >= %s.', $name, self::format($minimum));
        }

        $maximum = $definition['maximum'] ?? null;
        if ((\is_int($maximum) || \is_float($maximum)) && $value > $maximum) {
            return \sprintf('Argument "%s" must be <= %s.', $name, self::format($maximum));
        }

        return null;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private static function requiredFields(array $schema): array
    {
        $required = $schema['required'] ?? [];

        return \is_array($required) ? array_values(array_filter($required, \is_string(...))) : [];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, array<array-key, mixed>>
     */
    private static function properties(array $schema): array
    {
        $properties = $schema['properties'] ?? [];
        if (!\is_array($properties)) {
            return [];
        }

        $result = [];
        foreach ($properties as $name => $definition) {
            if (\is_array($definition)) {
                $result[(string) $name] = $definition;
            }
        }

        return $result;
    }

    private static function format(mixed $value): string
    {
        return \is_string($value) ? $value : (string) json_encode($value);
    }
}
