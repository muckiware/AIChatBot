<?php declare(strict_types=1);

namespace AiChat\Service\Settings;

use AiChat\Service\Agent\AgentLimits;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Reads and checks the chatbot settings of a sales channel from the system configuration
 * (AiChatPlugin.config.*, see docs/settings.md). Embedding and content search settings are read by
 * EmbeddingConfigProvider and ContentSearchSettingsProvider; logMessages and retentionDays by
 * ChatLogger and RetentionCleaner.
 */
final class AiChatSettingsProvider
{
    public const PREFIX = 'AiChatPlugin.config.';

    public function __construct(private readonly SystemConfigService $systemConfig)
    {
    }

    public function forSalesChannel(string $salesChannelId): AiChatSettings
    {
        $value = fn (string $field): mixed => $this->systemConfig->get(self::PREFIX . $field, $salesChannelId);

        return new AiChatSettings(
            self::flag($value('enabled')),
            self::httpsUrl($value('llmBaseUrl')),
            \is_string($apiKey = $value('llmApiKey')) ? $apiKey : '',
            self::text($value('llmModel')),
            self::inRange($value('temperature'), 0.0, AiChatSettings::MAX_TEMPERATURE, AiChatSettings::DEFAULT_TEMPERATURE),
            self::wholeNumber($value('maxSteps'), 1, AgentLimits::MAX_MAX_STEPS, AiChatSettings::DEFAULT_MAX_STEPS),
            self::wholeNumber($value('timeBudgetSeconds'), 1, \PHP_INT_MAX, AiChatSettings::DEFAULT_TIME_BUDGET_SECONDS),
            self::wholeNumber($value('dailyTokenBudget'), 0, \PHP_INT_MAX, AiChatSettings::DEFAULT_DAILY_TOKEN_BUDGET),
            self::text($value('systemPrompt')),
            self::flag($value('consentRequired')),
            self::flag($value('dropDataOnUninstall')),
        );
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? trim($value) : '';
    }

    /** Only https URLs with a host are accepted; anything else means "not configured". */
    private static function httpsUrl(mixed $value): string
    {
        $url = rtrim(self::text($value), '/');
        $isHttps = str_starts_with(strtolower($url), 'https://')
            && filter_var($url, \FILTER_VALIDATE_URL) !== false
            && \is_string(parse_url($url, \PHP_URL_HOST));

        return $isHttps ? $url : '';
    }

    private static function inRange(mixed $value, float $min, float $max, float $default): float
    {
        $number = self::number($value);

        return $number === null || $number < $min || $number > $max ? $default : $number;
    }

    private static function wholeNumber(mixed $value, int $min, int $max, int $default): int
    {
        $number = self::number($value);
        if ($number === null || floor($number) !== $number || $number < $min || $number > $max) {
            return $default;
        }

        return (int) $number;
    }

    private static function number(mixed $value): ?float
    {
        if (\is_int($value) || \is_float($value) || (\is_string($value) && is_numeric(trim($value)))) {
            return (float) (\is_string($value) ? trim($value) : $value);
        }

        return null;
    }
}
