<?php declare(strict_types=1);

namespace AiChat\Service\Settings;

use Shopware\Core\System\SystemConfig\SystemConfigService;

/** Reads the content search settings of a sales channel from the system configuration (AiChat.config.*). */
final class ContentSearchSettingsProvider
{
    public const TOP_K_KEY = 'AiChat.config.topK';

    public const MIN_SCORE_KEY = 'AiChat.config.minScore';

    public const FALLBACK_LANGUAGE_IDS_KEY = 'AiChat.config.fallbackLanguageIds';

    public function __construct(private readonly SystemConfigService $systemConfig)
    {
    }

    public function forSalesChannel(string $salesChannelId): ContentSearchSettings
    {
        return ContentSearchSettings::fromConfigValues(
            $this->systemConfig->get(self::TOP_K_KEY, $salesChannelId),
            $this->systemConfig->get(self::MIN_SCORE_KEY, $salesChannelId),
            $this->systemConfig->get(self::FALLBACK_LANGUAGE_IDS_KEY, $salesChannelId),
        );
    }
}
