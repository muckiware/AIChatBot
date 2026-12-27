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
    case RateLimit = 'RATE_LIMIT';
    case Disabled = 'DISABLED';
    case InvalidInput = 'INVALID_INPUT';

    public const BUDGET_EXCEEDED_DE = 'Diese Anfrage ist zu umfangreich geworden. Bitte stellen Sie eine neue, kürzere Frage.';

    public const BUDGET_EXCEEDED_EN = 'This request has become too large. Please ask a new, shorter question.';

    public const PROVIDER_UNAVAILABLE_DE = 'Der Assistent ist gerade nicht erreichbar. Bitte versuchen Sie es später noch einmal.';

    public const PROVIDER_UNAVAILABLE_EN = 'The assistant is currently unavailable. Please try again later.';

    public const RATE_LIMIT_DE = 'Sie haben in kurzer Zeit sehr viele Fragen gestellt. Bitte warten Sie einen Moment und versuchen Sie es dann noch einmal.';

    public const RATE_LIMIT_EN = 'You have asked a lot of questions in a short time. Please wait a moment and try again.';

    public const DISABLED_DE = 'Der Assistent ist in diesem Shop gerade nicht verfügbar.';

    public const DISABLED_EN = 'The assistant is not available in this shop at the moment.';

    public const INVALID_INPUT_DE = 'Ihre Nachricht konnte nicht verarbeitet werden. Bitte geben Sie eine Frage mit höchstens 2.000 Zeichen ein.';

    public const INVALID_INPUT_EN = 'Your message could not be processed. Please enter a question of at most 2,000 characters.';

    public function message(CustomerLanguage $language): string
    {
        $german = str_starts_with(strtolower($language->locale), 'de');

        return match ($this) {
            self::BudgetExceeded => $german ? self::BUDGET_EXCEEDED_DE : self::BUDGET_EXCEEDED_EN,
            self::ProviderUnavailable => $german ? self::PROVIDER_UNAVAILABLE_DE : self::PROVIDER_UNAVAILABLE_EN,
            self::RateLimit => $german ? self::RATE_LIMIT_DE : self::RATE_LIMIT_EN,
            self::Disabled => $german ? self::DISABLED_DE : self::DISABLED_EN,
            self::InvalidInput => $german ? self::INVALID_INPUT_DE : self::INVALID_INPUT_EN,
        };
    }
}
