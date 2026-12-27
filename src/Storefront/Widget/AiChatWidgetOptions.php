<?php declare(strict_types=1);

namespace AiChat\Storefront\Widget;

/**
 * Options of the storefront widget for one sales channel (data-aichat-options without the labels,
 * which the template adds from the snippets). Only data meant for the browser: the URL of the route,
 * the access key of the sales channel and whether consent is required. Never the model's key or URL.
 */
final readonly class AiChatWidgetOptions
{
    public function __construct(
        public string $endpoint,
        public string $accessKey,
        public bool $consentRequired,
    ) {
    }

    /**
     * @return array{endpoint: string, accessKey: string, consentRequired: bool}
     */
    public function toArray(): array
    {
        return [
            'endpoint' => $this->endpoint,
            'accessKey' => $this->accessKey,
            'consentRequired' => $this->consentRequired,
        ];
    }
}
