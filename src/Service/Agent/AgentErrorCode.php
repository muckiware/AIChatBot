<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use AiChat\Service\Settings\AddressForm;

/**
 * Code of the "error" event of a dialogue turn with a short message for the customer: German for
 * locales starting with "de" (like the prompt template) in the address form of the sales channel
 * (Sie or Du), English otherwise (the same for both address forms).
 */
enum AgentErrorCode: string
{
    case BudgetExceeded = 'BUDGET_EXCEEDED';
    case ProviderUnavailable = 'PROVIDER_UNAVAILABLE';
    case RateLimit = 'RATE_LIMIT';
    case Disabled = 'DISABLED';
    case InvalidInput = 'INVALID_INPUT';

    public const BUDGET_EXCEEDED_DE_SIE = 'Diese Anfrage ist zu umfangreich geworden. Bitte stellen Sie eine neue, kürzere Frage.';

    public const BUDGET_EXCEEDED_DE_DU = 'Diese Anfrage ist zu umfangreich geworden. Bitte stell eine neue, kürzere Frage.';

    public const BUDGET_EXCEEDED_EN = 'This request has become too large. Please ask a new, shorter question.';

    /** Daily token budget of the sales channel used up (route, before the turn); the code stays BUDGET_EXCEEDED. */
    public const DAILY_BUDGET_EXCEEDED_DE_SIE = 'Das Tageslimit für den Assistenten ist erreicht. Bitte versuchen Sie es morgen wieder.';

    public const DAILY_BUDGET_EXCEEDED_DE_DU = 'Das Tageslimit für den Assistenten ist erreicht. Bitte versuch es morgen wieder.';

    public const DAILY_BUDGET_EXCEEDED_EN = 'The daily limit of the assistant has been reached. Please try again tomorrow.';

    public const PROVIDER_UNAVAILABLE_DE_SIE = 'Der Assistent ist gerade nicht erreichbar. Bitte versuchen Sie es später noch einmal.';

    public const PROVIDER_UNAVAILABLE_DE_DU = 'Der Assistent ist gerade nicht erreichbar. Bitte versuch es später noch einmal.';

    public const PROVIDER_UNAVAILABLE_EN = 'The assistant is currently unavailable. Please try again later.';

    public const RATE_LIMIT_DE_SIE = 'Sie haben in kurzer Zeit sehr viele Fragen gestellt. Bitte warten Sie einen Moment und versuchen Sie es dann noch einmal.';

    public const RATE_LIMIT_DE_DU = 'Du hast in kurzer Zeit sehr viele Fragen gestellt. Bitte warte einen Moment und versuch es dann noch einmal.';

    public const RATE_LIMIT_EN = 'You have asked a lot of questions in a short time. Please wait a moment and try again.';

    /** Without form of address, so the same for Sie and Du. */
    public const DISABLED_DE = 'Der Assistent ist in diesem Shop gerade nicht verfügbar.';

    public const DISABLED_EN = 'The assistant is not available in this shop at the moment.';

    public const INVALID_INPUT_DE_SIE = 'Ihre Nachricht konnte nicht verarbeitet werden. Bitte geben Sie eine Frage mit höchstens 2.000 Zeichen ein.';

    public const INVALID_INPUT_DE_DU = 'Deine Nachricht konnte nicht verarbeitet werden. Bitte gib eine Frage mit höchstens 2.000 Zeichen ein.';

    public const INVALID_INPUT_EN = 'Your message could not be processed. Please enter a question of at most 2,000 characters.';

    public function message(CustomerLanguage $language, AddressForm $addressForm = AddressForm::Sie): string
    {
        if (!str_starts_with(strtolower($language->locale), 'de')) {
            return $this->english();
        }

        return $addressForm === AddressForm::Du ? $this->germanDu() : $this->germanSie();
    }

    /**
     * Message of BUDGET_EXCEEDED when the daily budget is used up (the route rejects before the turn);
     * message() of BudgetExceeded stays the text for a turn that used up its own token budget.
     */
    public static function dailyBudgetMessage(CustomerLanguage $language, AddressForm $addressForm = AddressForm::Sie): string
    {
        if (!str_starts_with(strtolower($language->locale), 'de')) {
            return self::DAILY_BUDGET_EXCEEDED_EN;
        }

        return $addressForm === AddressForm::Du ? self::DAILY_BUDGET_EXCEEDED_DE_DU : self::DAILY_BUDGET_EXCEEDED_DE_SIE;
    }

    private function english(): string
    {
        return match ($this) {
            self::BudgetExceeded => self::BUDGET_EXCEEDED_EN,
            self::ProviderUnavailable => self::PROVIDER_UNAVAILABLE_EN,
            self::RateLimit => self::RATE_LIMIT_EN,
            self::Disabled => self::DISABLED_EN,
            self::InvalidInput => self::INVALID_INPUT_EN,
        };
    }

    private function germanSie(): string
    {
        return match ($this) {
            self::BudgetExceeded => self::BUDGET_EXCEEDED_DE_SIE,
            self::ProviderUnavailable => self::PROVIDER_UNAVAILABLE_DE_SIE,
            self::RateLimit => self::RATE_LIMIT_DE_SIE,
            self::Disabled => self::DISABLED_DE,
            self::InvalidInput => self::INVALID_INPUT_DE_SIE,
        };
    }

    private function germanDu(): string
    {
        return match ($this) {
            self::BudgetExceeded => self::BUDGET_EXCEEDED_DE_DU,
            self::ProviderUnavailable => self::PROVIDER_UNAVAILABLE_DE_DU,
            self::RateLimit => self::RATE_LIMIT_DE_DU,
            self::Disabled => self::DISABLED_DE,
            self::InvalidInput => self::INVALID_INPUT_DE_DU,
        };
    }
}
