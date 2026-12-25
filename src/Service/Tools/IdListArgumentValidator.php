<?php declare(strict_types=1);

namespace AiChat\Service\Tools;

use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Checks id list arguments (e.g. category_ids) for valid 32-char hex ids. The message names the
 * argument only, never the passed value.
 */
final class IdListArgumentValidator
{
    /**
     * @param array<array-key, mixed> $arguments arguments already checked by ToolArgumentValidator
     * @param list<string> $names id list arguments to check
     */
    public static function validate(array $arguments, array $names): ?string
    {
        foreach ($names as $name) {
            foreach ((array) ($arguments[$name] ?? []) as $id) {
                if (!\is_string($id) || !Uuid::isValid(strtolower($id))) {
                    return \sprintf('Argument "%s" must contain only valid ids.', $name);
                }
            }
        }

        return null;
    }
}
