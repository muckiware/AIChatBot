<?php declare(strict_types=1);

namespace AiChat\Service\Settings;

/**
 * How the bot addresses customers (AiChatPlugin.config.addressForm, per sales channel): formal "Sie" or
 * informal "Du". Affects the prompt rule, the German error messages and the widget texts.
 */
enum AddressForm: string
{
    case Sie = 'sie';
    case Du = 'du';

    /** Stored value of the setting; unknown, empty or non-string values give Sie. */
    public static function fromConfig(mixed $value): self
    {
        if (!\is_string($value)) {
            return self::Sie;
        }

        return self::tryFrom(strtolower(trim($value))) ?? self::Sie;
    }
}
