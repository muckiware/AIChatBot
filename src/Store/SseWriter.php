<?php declare(strict_types=1);

namespace AiChat\Store;

use AiChat\Service\Agent\AgentEvent;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Writes agent events as server-sent events: "event: <type>\n" and "data: <json>\n\n" per event,
 * flushed at once so the browser gets every token without waiting. response() builds the streamed
 * response with the SSE headers; every answer of the route (also errors) has this format.
 */
final class SseWriter implements EventWriter
{
    public const HEADERS = [
        'Content-Type' => 'text/event-stream; charset=utf-8',
        'Cache-Control' => 'no-cache',
        'X-Accel-Buffering' => 'no',
    ];

    private const JSON_FLAGS = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PRESERVE_ZERO_FRACTION;

    /** Practically unreachable (invalid UTF-8 is substituted); keeps the event parseable. */
    private const UNENCODABLE = '{}';

    /**
     * @param callable(self): void $producer writes the events; runs when the response is sent
     */
    public static function response(callable $producer, int $status = 200): StreamedResponse
    {
        return new StreamedResponse(static function () use ($producer): void {
            $producer(new self());
        }, $status, self::HEADERS);
    }

    public function write(AgentEvent $event): void
    {
        $data = json_encode($event->data === [] ? new \stdClass() : $event->data, self::JSON_FLAGS);
        $type = preg_replace('/[^a-z_]/', '', $event->type) ?? '';

        echo 'event: ' . $type . "\n" . 'data: ' . ($data === false ? self::UNENCODABLE : $data) . "\n\n";

        if (ob_get_level() > 0) {
            ob_flush();
        }
        flush();
    }
}
