<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

use AiChat\Service\Agent\CustomerLanguageResolver;
use AiChat\Service\Settings\AiChatSettingsProvider;
use AiChat\Service\Settings\ContentSearchSettingsProvider;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;

/**
 * Builds the environment of an evaluation run: a guest sales channel context in the default language
 * of the sales channel (like a first visit of the storefront), the customer language and the settings.
 * The switch "enabled" is not required (the shop may keep the bot switched off); an endpoint is.
 */
final readonly class EvalEnvironmentFactory
{
    public function __construct(
        private AbstractSalesChannelContextFactory $contextFactory,
        private CustomerLanguageResolver $languageResolver,
        private AiChatSettingsProvider $settingsProvider,
        private ContentSearchSettingsProvider $contentSearchProvider,
    ) {
    }

    /** @throws \DomainException when no endpoint is configured for the sales channel */
    public function create(string $salesChannelId): EvalEnvironment
    {
        $settings = $this->settingsProvider->forSalesChannel($salesChannelId);
        if (!$settings->isConfigured()) {
            throw new \DomainException('Für den Sales Channel ist kein Modell-Endpunkt eingestellt.');
        }
        $context = $this->contextFactory->create(Uuid::randomHex(), $salesChannelId);

        return new EvalEnvironment(
            $context,
            $this->languageResolver->resolve($context),
            $settings,
            $this->contentSearchProvider->forSalesChannel($salesChannelId),
        );
    }
}
