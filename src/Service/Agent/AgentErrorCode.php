<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

/**
 * Code of the "error" event of a dialogue turn with a short message for the customer: German for
 * locales starting with "de" (like the prompt template), English otherwise.
 */
enum AgentErrorCode: string
{
    case BudgetExceeded = 'BUDGET_EXCEEDED';
    case ProviderUnavailable = 'PROVIDER_UNAVAILABLE';

    public const BUDGET_EXCEEDED_DE = 'Diese Anfrage ist zu umfangreich geworden. Bitte stellen Sie eine neue, kürzere Frage.';

    public const BUDGET_EXCEEDED_EN = 'This request has become too large. Please ask a new, shorter question.';

    public const PROVIDER_UNAVAILABLE_DE = 'Der Assistent ist gerade nicht erreichbar. Bitte versuchen Sie es später noch einmal.';

    public const PROVIDER_UNAVAILABLE_EN = 'The assistant is currently unavailable. Please try again later.';

    public function message(CustomerLanguage $language): string
    {
        $german = str_starts_with(strtolower($language->locale), 'de');

        return match ($this) {
            self::BudgetExceeded => $german ? self::BUDGET_EXCEEDED_DE : self::BUDGET_EXCEEDED_EN,
            self::ProviderUnavailable => $german ? self::PROVIDER_UNAVAILABLE_DE : self::PROVIDER_UNAVAILABLE_EN,
        };
    }
}
