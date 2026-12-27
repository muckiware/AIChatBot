<?php declare(strict_types=1);

namespace AiChat\Service\Settings;

use AiChat\Service\Embedding\EmbeddingConfig;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/** Reads the embedding settings of a sales channel from the system configuration (AiChatPlugin.config.*). */
final class EmbeddingConfigProvider
{
    private const PREFIX = 'AiChatPlugin.config.';

    public const MISSING_ENDPOINT = 'Kein Embedding-Endpoint konfiguriert';

    public function __construct(private readonly SystemConfigService $systemConfig)
    {
    }

    /**
     * @throws \DomainException when no acceptable endpoint (llmBaseUrl, rule of EndpointUrl) is configured
     */
    public function forSalesChannel(string $salesChannelId): EmbeddingConfig
    {
        $baseUrl = EndpointUrl::normalize($this->systemConfig->get(self::PREFIX . 'llmBaseUrl', $salesChannelId));
        if ($baseUrl === '') {
            throw new \DomainException(self::MISSING_ENDPOINT);
        }

        return new EmbeddingConfig(
            $baseUrl,
            $this->string('llmApiKey', '', $salesChannelId),
            $this->string('embeddingModel', 'bge-m3', $salesChannelId),
            $this->int('embeddingDimensions', 1024, $salesChannelId),
            $this->int('embeddingBatchSize', 16, $salesChannelId),
        );
    }

    private function string(string $field, string $fallback, string $salesChannelId): string
    {
        $value = $this->systemConfig->get(self::PREFIX . $field, $salesChannelId);

        return \is_string($value) && trim($value) !== '' ? trim($value) : $fallback;
    }

    private function int(string $field, int $fallback, string $salesChannelId): int
    {
        $value = $this->systemConfig->get(self::PREFIX . $field, $salesChannelId);

        return \is_int($value) || (\is_string($value) && is_numeric($value)) ? (int) $value : $fallback;
    }
}
