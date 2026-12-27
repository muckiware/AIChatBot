<?php declare(strict_types=1);

namespace AiChat\Storefront\Widget;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig function aichat_widget_options(context) for storefront/layout/aichat/aichat.html.twig:
 * the widget options of the current sales channel, or null when the widget must not appear.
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
        ];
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
