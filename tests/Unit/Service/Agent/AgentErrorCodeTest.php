<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Agent;

use AiChat\Service\Agent\AgentErrorCode;
use AiChat\Service\Agent\CustomerLanguage;
use AiChat\Service\Settings\AddressForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Task 5.5: Die deutschen Meldungen der error-Ereignisse gibt es mit Du und mit Sie; die englischen
 * Meldungen sind für beide Anreden gleich.
 */
#[CoversClass(AgentErrorCode::class)]
#[CoversClass(AddressForm::class)]
final class AgentErrorCodeTest extends TestCase
{
    /** Formal address in German (case-sensitive: "Sie" only as capitalised pronoun). */
    public const SIE_PATTERN = '/\b(Sie|Ihnen|Ihr|Ihre|Ihren|Ihrem|Ihrer|Ihres)\b/u';

    /** Informal address in German, in any case. */
    public const DU_PATTERN = '/\b(du|dich|dir|dein|deine|deinen|deinem|deiner|deines)\b/iu';

    /** @return iterable<string, array{AgentErrorCode}> */
    public static function codes(): iterable
    {
        foreach (AgentErrorCode::cases() as $code) {
            yield $code->value => [$code];
        }
    }

    #[DataProvider('codes')]
    public function testDuFassungEnthaeltKeinSie(AgentErrorCode $code): void
    {
        $message = $code->message(self::german(), AddressForm::Du);

        self::assertNotSame('', trim($message));
        self::assertDoesNotMatchRegularExpression(self::SIE_PATTERN, $message, 'Die Du-Fassung siezt nicht: ' . $message);
    }

    #[DataProvider('codes')]
    public function testSieFassungEnthaeltKeinDu(AgentErrorCode $code): void
    {
        $message = $code->message(self::german(), AddressForm::Sie);

        self::assertNotSame('', trim($message));
        self::assertDoesNotMatchRegularExpression(self::DU_PATTERN, $message, 'Die Sie-Fassung duzt nicht: ' . $message);
        self::assertSame($message, $code->message(self::german()), 'Ohne Angabe gilt Sie.');
    }

    #[DataProvider('codes')]
    public function testEnglischeMeldungIstFuerBeideAnredenGleich(AgentErrorCode $code): void
    {
        $english = new CustomerLanguage('en-GB', 'English');

        self::assertSame($code->message($english, AddressForm::Sie), $code->message($english, AddressForm::Du));
        self::assertDoesNotMatchRegularExpression(self::SIE_PATTERN, $code->message($english, AddressForm::Du), 'Englisch bleibt Englisch.');
    }

    /** @return iterable<string, array{AgentErrorCode, string}> */
    public static function duMessages(): iterable
    {
        yield 'Budget' => [AgentErrorCode::BudgetExceeded, AgentErrorCode::BUDGET_EXCEEDED_DE_DU];
        yield 'Modell' => [AgentErrorCode::ProviderUnavailable, AgentErrorCode::PROVIDER_UNAVAILABLE_DE_DU];
        yield 'Rate-Limit' => [AgentErrorCode::RateLimit, AgentErrorCode::RATE_LIMIT_DE_DU];
        yield 'abgeschaltet (ohne Anrede)' => [AgentErrorCode::Disabled, AgentErrorCode::DISABLED_DE];
        yield 'ungültige Eingabe' => [AgentErrorCode::InvalidInput, AgentErrorCode::INVALID_INPUT_DE_DU];
    }

    #[DataProvider('duMessages')]
    public function testDuFassungJeCode(AgentErrorCode $code, string $expected): void
    {
        self::assertSame($expected, $code->message(new CustomerLanguage('de-AT', 'Deutsch'), AddressForm::Du));
    }

    public function testMeldungenMitAnredeUnterscheidenSichJeFassung(): void
    {
        foreach ([AgentErrorCode::BudgetExceeded, AgentErrorCode::ProviderUnavailable, AgentErrorCode::RateLimit, AgentErrorCode::InvalidInput] as $code) {
            self::assertNotSame($code->message(self::german(), AddressForm::Sie), $code->message(self::german(), AddressForm::Du), $code->value . ' hat zwei Fassungen.');
        }
        self::assertSame(AgentErrorCode::Disabled->message(self::german(), AddressForm::Sie), AgentErrorCode::Disabled->message(self::german(), AddressForm::Du), 'DISABLED hat keine Anrede.');
    }

    public function testTagesbudgetHatEigeneMeldungInDuSieUndEnglisch(): void
    {
        self::assertSame(
            'Das Tageslimit für den Assistenten ist erreicht. Bitte versuchen Sie es morgen wieder.',
            AgentErrorCode::dailyBudgetMessage(self::german(), AddressForm::Sie)
        );
        self::assertSame(AgentErrorCode::DAILY_BUDGET_EXCEEDED_DE_SIE, AgentErrorCode::dailyBudgetMessage(self::german()), 'Ohne Angabe gilt Sie.');
        self::assertSame(AgentErrorCode::DAILY_BUDGET_EXCEEDED_DE_DU, AgentErrorCode::dailyBudgetMessage(new CustomerLanguage('de-CH', 'Deutsch'), AddressForm::Du));
        self::assertDoesNotMatchRegularExpression(self::SIE_PATTERN, AgentErrorCode::DAILY_BUDGET_EXCEEDED_DE_DU, 'Die Du-Fassung siezt nicht.');
        self::assertDoesNotMatchRegularExpression(self::DU_PATTERN, AgentErrorCode::DAILY_BUDGET_EXCEEDED_DE_SIE, 'Die Sie-Fassung duzt nicht.');

        $english = new CustomerLanguage('en-GB', 'English');
        self::assertSame(AgentErrorCode::DAILY_BUDGET_EXCEEDED_EN, AgentErrorCode::dailyBudgetMessage($english, AddressForm::Sie));
        self::assertSame(AgentErrorCode::DAILY_BUDGET_EXCEEDED_EN, AgentErrorCode::dailyBudgetMessage($english, AddressForm::Du));
    }

    public function testTagesbudgetUndZugbudgetHabenVerschiedeneTexte(): void
    {
        foreach ([new CustomerLanguage('de-DE', 'Deutsch'), new CustomerLanguage('en-GB', 'English')] as $language) {
            foreach (AddressForm::cases() as $form) {
                self::assertNotSame(
                    AgentErrorCode::BudgetExceeded->message($language, $form),
                    AgentErrorCode::dailyBudgetMessage($language, $form),
                    'Das Tagesbudget hat einen eigenen Text (' . $language->locale . ', ' . $form->value . ').'
                );
            }
        }
        self::assertStringContainsString('morgen', AgentErrorCode::DAILY_BUDGET_EXCEEDED_DE_DU);
        self::assertStringContainsString('tomorrow', AgentErrorCode::DAILY_BUDGET_EXCEEDED_EN);
    }

    private static function german(): CustomerLanguage
    {
        return new CustomerLanguage('de-DE', 'Deutsch');
    }
}
