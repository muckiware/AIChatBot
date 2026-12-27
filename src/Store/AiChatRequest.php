<?php declare(strict_types=1);

namespace AiChat\Store;

use Symfony\Component\HttpFoundation\Request;

/**
 * Checked input of POST /store-api/ai-chat: sessionId (UUID with dashes or 32 hex characters, created
 * by the widget) and message (string, 1 to 2,000 characters after trim). fromRequest() returns null for
 * any missing or invalid field; the values are never logged.
 */
final readonly class AiChatRequest
{
    public const MAX_MESSAGE_LENGTH = 2000;

    private const SESSION_ID_PATTERN = '/^(?:[0-9a-f]{32}|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i';

    private function __construct(
        public string $sessionId,
        public string $message,
    ) {
    }

    public static function fromRequest(Request $request): ?self
    {
        return self::fromArray(self::body($request));
    }

    /** @param array<array-key, mixed> $body */
    public static function fromArray(array $body): ?self
    {
        $sessionId = $body['sessionId'] ?? null;
        $message = $body['message'] ?? null;
        if (!\is_string($sessionId) || preg_match(self::SESSION_ID_PATTERN, $sessionId) !== 1 || !\is_string($message)) {
            return null;
        }

        $message = trim($message);
        $length = mb_strlen($message);
        if ($length < 1 || $length > self::MAX_MESSAGE_LENGTH) {
            return null;
        }

        return new self($sessionId, $message);
    }

    /**
     * JSON body as decoded by Shopware (JsonRequestTransformerListener, Content-Type application/json),
     * otherwise the raw content decoded here (e.g. a request without Content-Type).
     *
     * @return array<array-key, mixed>
     */
    private static function body(Request $request): array
    {
        $body = $request->request->all();
        $content = $request->getContent();
        if ($body !== [] || $content === '') {
            return $body;
        }

        try {
            $decoded = json_decode($content, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($decoded) ? $decoded : [];
    }
}
