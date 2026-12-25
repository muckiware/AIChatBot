<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/** Language of the customer, taken from the sales channel context. */
final readonly class CustomerLanguage
{
    /**
     * @param string $locale locale code, e.g. "de-DE"
     * @param string $name   name of the language in the customer's language, e.g. "Deutsch"
     */
    public function __construct(
        public string $locale,
        public string $name,
    ) {
    }
}
