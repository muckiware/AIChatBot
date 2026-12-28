<?php declare(strict_types=1);

namespace AiChat\Service\Settings;

use AiChat\Service\Agent\AgentLimits;

/**
 * Checked settings of the chatbot for one sales channel (AiChatPlugin.config.*). Invalid values fall
 * back to the defaults; a base URL that breaks the endpoint rule (EndpointUrl: https://, or http:// only
 * for local hosts) counts as "not configured" (empty).
 *
 * The API key lives only in memory: it is private, has no string form (no __toString), is masked in
 * var_dump/print_r (__debugInfo), not part of json_encode, and marked #[\SensitiveParameter] so it does
 * not appear in stack traces. Callers must not log it or put it into exception messages.
 */
final readonly class AiChatSettings
{
    public const DEFAULT_TEMPERATURE = 0.2;

    public const MAX_TEMPERATURE = 2.0;

    public const DEFAULT_MAX_STEPS = AgentLimits::DEFAULT_MAX_STEPS;

    public const DEFAULT_TIME_BUDGET_SECONDS = AgentLimits::DEFAULT_TIME_BUDGET_SEC;

    public const DEFAULT_DAILY_TOKEN_BUDGET = 200000;

    public const DEFAULT_RATE_LIMIT_PER_MINUTE = 25;

    /**
     * @param string $llmBaseUrl       URL accepted by EndpointUrl, without trailing slash, or '' (not configured)
     * @param int    $maxSteps         1 to 10
     * @param int    $dailyTokenBudget at least 0; 0 means no daily budget (BudgetGuard)
     * @param string $systemPrompt     shop owner's prompt, '' means the built-in prompt
     * @param string $contactUrl       contact page (http/https) or mailto: address the bot may name, '' means none (ContactUrl)
     * @param int    $rateLimitPerMinute requests per minute of the whole sales channel, at least 0; 0 means no limit
     */
    public function __construct(
        public bool $enabled,
        public string $llmBaseUrl,
        #[\SensitiveParameter] private string $llmApiKey,
        public string $llmModel,
        public float $temperature,
        public int $maxSteps,
        public int $timeBudgetSeconds,
        public int $dailyTokenBudget,
        public string $systemPrompt,
        public bool $consentRequired,
        public bool $dropDataOnUninstall,
        public AddressForm $addressForm = AddressForm::Sie,
        public string $contactUrl = '',
        public int $rateLimitPerMinute = self::DEFAULT_RATE_LIMIT_PER_MINUTE,
    ) {
    }

    /** The API key in plain text, only for the Authorization header of the endpoint. */
    public function llmApiKey(): string
    {
        return $this->llmApiKey;
    }

    /** True when an acceptable endpoint is set; the bot cannot answer without one. */
    public function isConfigured(): bool
    {
        return $this->llmBaseUrl !== '';
    }

    /** @return array<string, mixed> all fields, the API key masked */
    public function __debugInfo(): array
    {
        $fields = get_object_vars($this);
        $fields['llmApiKey'] = $this->llmApiKey === '' ? '' : '***';

        return $fields;
    }
}
