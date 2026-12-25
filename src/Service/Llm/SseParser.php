<?php declare(strict_types=1);

namespace AiChat\Service\Llm;

/**
 * Splits a server-sent events stream into the data of its events (one parser per stream).
 * Chunks may end anywhere, even inside a line or between CR and LF. Only "data" fields count;
 * comments, "event", "id" and "retry" are ignored. "data: [DONE]" ends the stream.
 */
final class SseParser
{
    public const DONE = '[DONE]';

    private string $buffer = '';

    /** @var list<string> */
    private array $dataLines = [];

    private bool $done = false;

    /** @return list<string> data of every event completed by this chunk */
    public function feed(string $chunk): array
    {
        if ($this->done) {
            return [];
        }

        $text = $this->buffer . $chunk;
        // A trailing CR may be the first half of CRLF: keep it until the next chunk shows.
        $heldCr = str_ends_with($text, "\r") ? "\r" : '';
        $lines = self::splitLines($heldCr === '' ? $text : substr($text, 0, -1));
        $this->buffer = array_pop($lines) . $heldCr;

        return $this->processLines($lines);
    }

    /** @return list<string> data of the last event if the stream ended without a blank line */
    public function finish(): array
    {
        if ($this->done) {
            return [];
        }

        $lines = self::splitLines($this->buffer);
        $this->buffer = '';
        $lines[] = '';

        return $this->processLines($lines);
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function processLines(array $lines): array
    {
        $events = [];
        foreach ($lines as $line) {
            $event = $this->processLine($line);
            if ($this->done) {
                break;
            }
            if ($event !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    private function processLine(string $line): ?string
    {
        if ($line === '') {
            return $this->dispatch();
        }

        $colon = strpos($line, ':');
        $field = $colon === false ? $line : substr($line, 0, $colon);
        if ($field !== 'data') {
            // comment (empty field name), event, id, retry or unknown field
            return null;
        }

        $value = $colon === false ? '' : substr($line, $colon + 1);
        $this->dataLines[] = str_starts_with($value, ' ') ? substr($value, 1) : $value;

        return null;
    }

    private function dispatch(): ?string
    {
        if ($this->dataLines === []) {
            return null;
        }

        $data = implode("\n", $this->dataLines);
        $this->dataLines = [];
        if ($data === self::DONE) {
            $this->done = true;

            return null;
        }

        return $data;
    }

    /** @return non-empty-list<string> */
    private static function splitLines(string $text): array
    {
        $lines = preg_split('/\r\n|\n|\r/', $text);

        return $lines === false || $lines === [] ? [$text] : $lines;
    }
}
