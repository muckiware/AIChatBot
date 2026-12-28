<?php declare(strict_types=1);

namespace AiChat\Storefront\Widget;

use AiChat\Service\Settings\AddressForm;
use AiChat\Service\Settings\AiChatSettingsProvider;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Decides whether the storefront shows the chat widget and with which options: only when the bot is
 * enabled for the sales channel and has a valid model endpoint (same rule as the route, which would
 * otherwise answer DISABLED). The endpoint is the route "store-api.aichat" as absolute path.
 */
final readonly class AiChatWidgetOptionsProvider
{
    public const ROUTE_NAME = 'store-api.aichat';

    public function __construct(
        private AiChatSettingsProvider $settingsProvider,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function forSalesChannel(string $salesChannelId, string $accessKey): ?AiChatWidgetOptions
    {
        if ($accessKey === '') {
            return null;
        }

        $settings = $this->settingsProvider->forSalesChannel($salesChannelId);
        if (!$settings->enabled || !$settings->isConfigured()) {
            return null;
        }

        return new AiChatWidgetOptions(
            $this->urlGenerator->generate(self::ROUTE_NAME, [], UrlGeneratorInterface::ABSOLUTE_PATH),
            $accessKey,
            $settings->consentRequired,
        );
    }

    /** Form of address of the sales channel; the template picks the widget texts with it. */
    public function addressForm(string $salesChannelId): AddressForm
    {
        return $this->settingsProvider->forSalesChannel($salesChannelId)->addressForm;
    }
}
