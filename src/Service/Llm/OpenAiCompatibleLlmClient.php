<?php declare(strict_types=1);

namespace AiChat\Service\Llm;

use AiChat\Service\Logging\EndpointRequestLog;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Calls POST {baseUrl}/chat/completions with "stream": true and assembles the server-sent events
 * into text (passed on fragment by fragment), tool calls and token usage.
 * An endpoint that ignores "stream" and answers with Content-Type application/json is rejected with an
 * LlmException (HTTP status, no body); a stream without Content-Type header is accepted.
 * Every call gets one log line without content (EndpointRequestLog), also when it fails or is aborted.
 */
final readonly class OpenAiCompatibleLlmClient implements LlmClientInterface
{
    public const MAX_ERROR_SNIPPET_CHARS = 200;

    private EndpointRequestLog $requestLog;

    public function __construct(
        private HttpClientInterface $httpClient,
        ?LoggerInterface $logger = null,
    ) {
        $this->requestLog = new EndpointRequestLog($logger ?? new NullLogger());
    }

    public function stream(LlmConfig $config, array $messages, array $tools, callable $onToken): LlmResult
    {
        $startedAt = hrtime(true);
        $status = 0;
        $result = null;
        try {
            $response = $this->send($config, $this->options($config, $messages, $tools));
            $status = $response->getStatusCode();

            return $result = $this->read($response, $config, $onToken);
        } catch (LlmException $exception) {
            $status = $exception->getStatusCode() ?: $status;

            throw $exception;
        } finally {
            $this->requestLog->chat($config->baseUrl, $status, $startedAt, $result);
        }
    }

    /** @param array<string, mixed> $options */
    private function send(LlmConfig $config, array $options): ResponseInterface
    {
        try {
            $response = $this->httpClient->request('POST', rtrim($config->baseUrl, '/') . '/chat/completions', $options);
            $statusCode = $response->getStatusCode();
            if ($statusCode < 400 && $this->isJson($response)) {
                $response->cancel();

                throw LlmException::notStreamed($statusCode);
            }
            if ($statusCode < 400) {
                return $response;
            }
            $body = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw LlmException::connectionFailed($this->snippet($e->getMessage(), $config->apiKey));
        }

        throw LlmException::httpError($statusCode, $this->snippet($body, $config->apiKey));
    }

    /** An endpoint that ignores "stream" answers application/json; a response without Content-Type is read as a stream. */
    private function isJson(ResponseInterface $response): bool
    {
        $contentType = $response->getHeaders(false)['content-type'][0] ?? '';

        return str_starts_with(strtolower(trim($contentType)), 'application/json');
    }

    /** @param callable(string): void $onToken */
    private function read(ResponseInterface $response, LlmConfig $config, callable $onToken): LlmResult
    {
        $parser = new SseParser();
        $accumulator = new LlmResponseAccumulator();
        try {
            foreach ($this->httpClient->stream($response) as $chunk) {
                $this->handleEvents($parser->feed($chunk->getContent()), $accumulator, $onToken);
                if ($parser->isDone()) {
                    $response->cancel();
                    break;
                }
            }
        } catch (TransportExceptionInterface $e) {
            throw LlmException::streamFailed($this->snippet($e->getMessage(), $config->apiKey));
        }
        $this->handleEvents($parser->finish(), $accumulator, $onToken);

        return $accumulator->result();
    }

    /**
     * Events that are not a JSON object are ignored.
     *
     * @param list<string>           $events
     * @param callable(string): void $onToken
     */
    private function handleEvents(array $events, LlmResponseAccumulator $accumulator, callable $onToken): void
    {
        foreach ($events as $data) {
            $chunk = json_decode($data, true);
            if (\is_array($chunk)) {
                $accumulator->add($chunk, $onToken);
            }
        }
    }

    /**
     * Idle "timeout" aborts a hanging endpoint and a stream that stops sending; "max_duration" caps the
     * whole call, so a stream that keeps trickling (e.g. keep-alive comments) ends as well.
     * The key goes via "auth_bearer" (not a raw header) so request loggers that dump "headers" never see it.
     *
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $tools
     *
     * @return array<string, mixed>
     */
    private function options(LlmConfig $config, array $messages, array $tools): array
    {
        $options = [
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'text/event-stream'],
            'body' => $this->encode($this->payload($config, $messages, $tools)),
            'timeout' => (float) $config->timeout,
            'max_duration' => (float) $config->timeout,
        ];
        if ($config->apiKey !== '') {
            $options['auth_bearer'] = $config->apiKey;
        }

        return $options;
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param list<array<string, mixed>> $tools
     *
     * @return array<string, mixed>
     */
    private function payload(LlmConfig $config, array $messages, array $tools): array
    {
        $payload = [
            'model' => $config->model,
            'messages' => $messages,
            'stream' => true,
            'stream_options' => ['include_usage' => true],
            'temperature' => $config->temperature,
        ];
        if ($config->maxTokens > 0) {
            $payload['max_tokens'] = $config->maxTokens;
        }
        if ($tools !== []) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function encode(array $payload): string
    {
        try {
            return json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\JsonException $e) {
            throw LlmException::invalidRequest($e->getMessage());
        }
    }

    private function snippet(string $text, string $apiKey): string
    {
        $redacted = $apiKey === '' ? $text : str_replace($apiKey, '[redacted]', $text);

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $redacted)), 0, self::MAX_ERROR_SNIPPET_CHARS);
    }
}
