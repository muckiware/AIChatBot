<?php declare(strict_types=1);

namespace AiChat\Storefront\Widget;

use AiChat\Service\Settings\AddressForm;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig functions for storefront/layout/aichat/aichat.html.twig: aichat_widget_options(context) gives
 * the widget options of the current sales channel, or null when the widget must not appear;
 * aichat_address_form(context) gives its form of address ('sie' or 'du') to pick the texts with address.
 * Works in 6.6 and 6.7 (plain Twig extension, the storefront templates get "context" from
 * StorefrontController::renderStorefront()).
 */
final class AiChatTwigExtension extends AbstractExtension
{
    public function __construct(private readonly AiChatWidgetOptionsProvider $optionsProvider)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('aichat_widget_options', $this->widgetOptions(...)),
            new TwigFunction('aichat_address_form', $this->addressForm(...)),
        ];
    }

    /** 'sie' or 'du' for the sales channel of the context ('sie' without context); suffix of the snippet keys with address. */
    public function addressForm(mixed $context): string
    {
        if (!$context instanceof SalesChannelContext) {
            return AddressForm::Sie->value;
        }

        return $this->optionsProvider->addressForm($context->getSalesChannelId())->value;
    }

    /**
     * @return array{endpoint: string, accessKey: string, consentRequired: bool}|null
     */
    public function widgetOptions(mixed $context): ?array
    {
        if (!$context instanceof SalesChannelContext) {
            return null;
        }

        $salesChannel = $context->getSalesChannel();

        return $this->optionsProvider->forSalesChannel($salesChannel->getId(), $salesChannel->getAccessKey())?->toArray();
    }
}
