<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Llm;

use AiChat\Service\Llm\LlmConfig;
use AiChat\Service\Llm\LlmException;
use AiChat\Service\Llm\LlmResponseAccumulator;
use AiChat\Service\Llm\LlmResult;
use AiChat\Service\Llm\LlmToolCall;
use AiChat\Service\Llm\OpenAiCompatibleLlmClient;
use AiChat\Service\Llm\SseParser;
use AiChat\Service\Logging\EndpointRequestLog;
use AiChat\Tests\Unit\Service\Agent\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(OpenAiCompatibleLlmClient::class)]
#[CoversClass(LlmResponseAccumulator::class)]
#[CoversClass(LlmResult::class)]
#[CoversClass(LlmToolCall::class)]
#[CoversClass(LlmException::class)]
#[CoversClass(SseParser::class)]
#[CoversClass(EndpointRequestLog::class)]
final class OpenAiCompatibleLlmClientTest extends TestCase
{
    private const API_KEY = 'sk-test-geheim-123';

    private const MESSAGES = [['role' => 'user', 'content' => 'Hallo']];

    /** @var list<string> */
    private array $tokens = [];

    public function testTextantwortLiefertFragmenteInReihenfolgeUndTokenverbrauch(): void
    {
        $response = self::stream([
            self::delta(['role' => 'assistant', 'content' => '']),
            self::delta(['content' => 'Hal']),
            self::delta(['content' => 'lo ']),
            self::delta(['content' => 'Welt!']),
            self::delta([], 'stop'),
            ['choices' => [], 'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 3, 'total_tokens' => 15]],
        ]);

        $result = $this->callClient($response);

        self::assertSame(['Hal', 'lo ', 'Welt!'], $this->tokens, 'Fragmente unverändert und in Reihenfolge; leeres Fragment ohne Aufruf.');
        self::assertSame('Hallo Welt!', $result->content);
        self::assertSame([], $result->toolCalls);
        self::assertSame('stop', $result->finishReason);
        self::assertSame(12, $result->promptTokens);
        self::assertSame(3, $result->completionTokens);
    }

    public function testWerkzeugaufrufAusDreiFragmenten(): void
    {
        $response = self::stream([
            self::delta(['content' => 'Ich suche.']),
            self::delta(['tool_calls' => [['index' => 0, 'id' => 'call_abc', 'type' => 'function', 'function' => ['name' => 'search_products', 'arguments' => '']]]]),
            self::delta(['tool_calls' => [['index' => 0, 'function' => ['arguments' => '{"term":']]]]),
            self::delta(['tool_calls' => [['index' => 0, 'function' => ['arguments' => '"grill"}']]]]),
            self::delta([], 'tool_calls'),
        ]);

        $result = $this->callClient($response, [self::toolDefinition()]);

        self::assertSame(['Ich suche.'], $this->tokens, 'Text vor dem Werkzeugaufruf wird trotzdem geliefert.');
        self::assertSame('Ich suche.', $result->content);
        self::assertEquals([new LlmToolCall('call_abc', 'search_products', '{"term":"grill"}')], $result->toolCalls);
        self::assertSame('tool_calls', $result->finishReason);
    }

    public function testZweiAufrufeMitGemischtenFragmenten(): void
    {
        $response = self::stream([
            self::delta(['content' => null, 'tool_calls' => [['index' => 1, 'id' => 'call_2', 'function' => ['name' => 'get_facets', 'arguments' => '{"te']]]]),
            self::delta(['tool_calls' => [['index' => 0, 'id' => 'call_1', 'function' => ['name' => 'search_products', 'arguments' => '{"term"']]]]),
            self::delta(['tool_calls' => [['index' => 1, 'function' => ['arguments' => 'rm":"kaffee"}']]]]),
            self::delta(['tool_calls' => [['index' => 0, 'function' => ['arguments' => ':"grill"}']]]]),
            self::delta([], 'tool_calls'),
        ]);

        $result = $this->callClient($response, [self::toolDefinition()]);

        self::assertEquals([
            new LlmToolCall('call_1', 'search_products', '{"term":"grill"}'),
            new LlmToolCall('call_2', 'get_facets', '{"term":"kaffee"}'),
        ], $result->toolCalls, 'Nach index sortiert, Teile je Aufruf zusammengesetzt.');
        self::assertNull($result->content, 'Ohne Textfragment bleibt content null.');
        self::assertSame([], $this->tokens);
    }

    public function testFehlendeIdUndLeereArgumente(): void
    {
        $response = self::stream([
            self::delta(['tool_calls' => [['index' => 0, 'function' => ['name' => 'get_categories']]]]),
            self::delta(['tool_calls' => [['index' => 3, 'id' => '', 'function' => ['name' => 'get_facets', 'arguments' => '']]]]),
        ]);

        $result = $this->callClient($response, [self::toolDefinition()]);

        self::assertEquals([
            new LlmToolCall('call_0', 'get_categories', ''),
            new LlmToolCall('call_3', 'get_facets', ''),
        ], $result->toolCalls, 'Ohne id: call_<index>; ohne arguments: leerer String.');
    }

    public function testWerkzeugaufrufOhneIndexNutztDiePositionImFragment(): void
    {
        $response = self::stream([
            self::delta(['tool_calls' => [
                ['id' => 'a', 'function' => ['name' => 'get_facets', 'arguments' => '{}']],
                ['id' => 'b', 'function' => ['name' => 'get_categories', 'arguments' => '{"term":"x"}']],
            ]]),
        ]);

        $result = $this->callClient($response, [self::toolDefinition()]);

        self::assertEquals([
            new LlmToolCall('a', 'get_facets', '{}'),
            new LlmToolCall('b', 'get_categories', '{"term":"x"}'),
        ], $result->toolCalls);
    }

    public function testReasoningFragmenteLoesenKeinOnTokenAus(): void
    {
        $response = self::stream([
            self::delta(['reasoning_content' => 'Ich überlege …']),
            self::delta(['content' => '', 'reasoning' => 'weiter']),
            self::delta(['content' => 'versteckt', 'reasoning_content' => 'noch']),
            self::delta(['content' => 'Antwort', 'reasoning' => null, 'reasoning_content' => '']),
            self::delta([], 'stop'),
        ]);

        $result = $this->callClient($response);

        self::assertSame(['Antwort'], $this->tokens, 'Nur Fragmente ohne Reasoning-Text gehen an onToken; reasoning: null zählt nicht.');
        self::assertSame('Antwort', $result->content);
    }

    public function testStromOhneDoneUndOhneUsage(): void
    {
        $response = self::stream([self::delta(['content' => 'Hi']), self::delta([], 'stop')], done: false);

        $result = $this->callClient($response);

        self::assertSame('Hi', $result->content);
        self::assertSame('stop', $result->finishReason);
        self::assertSame(0, $result->promptTokens, 'Ohne usage bleibt der Verbrauch 0.');
        self::assertSame(0, $result->completionTokens);
    }

    public function testChunksOhneChoicesUndOhneFinishReason(): void
    {
        $response = self::stream([
            ['id' => 'x', 'object' => 'chat.completion.chunk'],
            self::delta(['content' => 'Hi']),
            ['usage' => ['prompt_tokens' => 5, 'completion_tokens' => 1]],
        ]);

        $result = $this->callClient($response);

        self::assertSame('Hi', $result->content);
        self::assertSame('', $result->finishReason, 'Ohne finish_reason vom Endpunkt bleibt er leer.');
        self::assertSame([5, 1], [$result->promptTokens, $result->completionTokens]);
    }

    public function testUsageImLetztenChunkMitChoices(): void
    {
        $chunk = self::delta(['content' => 'Hi'], 'stop');
        $chunk['usage'] = ['prompt_tokens' => 7, 'completion_tokens' => 2];

        $result = $this->callClient(self::stream([self::delta(['content' => '']), $chunk]));

        self::assertSame([7, 2], [$result->promptTokens, $result->completionTokens]);
    }

    public function testUngueltigeDataZeileWirdIgnoriert(): void
    {
        $body = "data: {kein json\n\n"
            . "data: \"nur ein string\"\n\n"
            . 'data: ' . json_encode(self::delta(['content' => 'ok'])) . "\n\n"
            . "data: [DONE]\n\n";

        $result = $this->callClient(new MockResponse([$body]));

        self::assertSame(['ok'], $this->tokens);
        self::assertSame('ok', $result->content);
    }

    public function testNachDoneWirdNichtsMehrGelesen(): void
    {
        $body = 'data: ' . json_encode(self::delta(['content' => 'eins'])) . "\n\ndata: [DONE]\n\n"
            . 'data: ' . json_encode(self::delta(['content' => 'zwei'])) . "\n\n";

        $result = $this->callClient(new MockResponse([$body]));

        self::assertSame('eins', $result->content);
    }

    public function testAnfrageMitWerkzeugen(): void
    {
        $response = self::stream([self::delta(['content' => 'Hi'])]);
        $tools = [self::toolDefinition()];

        $this->callClient($response, $tools, new LlmConfig('https://llm.example/v1/', self::API_KEY, 'gpt-test', 0.7, 500, 45));

        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame('https://llm.example/v1/chat/completions', $response->getRequestUrl());
        self::assertSame([
            'model' => 'gpt-test',
            'messages' => self::MESSAGES,
            'stream' => true,
            'stream_options' => ['include_usage' => true],
            'temperature' => 0.7,
            'max_tokens' => 500,
            'tools' => $tools,
            'tool_choice' => 'auto',
        ], self::requestBody($response));

        $options = $response->getRequestOptions();
        self::assertContains('Authorization: Bearer ' . self::API_KEY, $options['headers'], 'Schlüssel per auth_bearer am Request.');
        self::assertContains('Accept: text/event-stream', $options['headers']);
        self::assertSame(45.0, $options['timeout'], 'Leerlauf-Zeitlimit aus der Konfiguration.');
        self::assertSame(45.0, $options['max_duration'], 'Gesamtdauer aus der Konfiguration.');
    }

    public function testAnfrageOhneWerkzeugeOhneMaxTokensUndOhneSchluessel(): void
    {
        $response = self::stream([self::delta(['content' => 'Hi'])]);

        $this->callClient($response, [], new LlmConfig('https://llm.example/v1', '', 'local-model', 0.0, 0, 30));

        $body = self::requestBody($response);
        self::assertArrayNotHasKey('tools', $body);
        self::assertArrayNotHasKey('tool_choice', $body);
        self::assertArrayNotHasKey('max_tokens', $body, 'maxTokens 0 sendet keinen Parameter.');
        self::assertSame(0, $body['temperature'], 'Temperatur 0 wird gesendet (JSON-Zahl).');
        foreach ($response->getRequestOptions()['headers'] as $header) {
            self::assertStringStartsNotWith('Authorization', $header, 'Ohne Schlüssel keine Authorization.');
        }
    }

    #[DataProvider('httpFehler')]
    public function testHttpFehlerErgibtLlmExceptionOhneSchluessel(int $status): void
    {
        $body = '{"error":{"message":"Bad key ' . self::API_KEY . ' for   this request",' . "\n" . '"code":' . $status . '}}';
        $response = new MockResponse($body, ['http_code' => $status]);

        $exception = $this->runExpectingException($response);

        self::assertSame($status, $exception->getStatusCode());
        self::assertStringContainsString('HTTP ' . $status, $exception->getMessage());
        self::assertStringNotContainsString(self::API_KEY, $exception->getMessage(), 'Der Schlüssel taucht nie in der Meldung auf.');
        self::assertStringContainsString('Bad key [redacted] for this request', $exception->getMessage(), 'Bereinigter Antworttext, Leerraum zusammengefasst.');
        self::assertSame([], $this->tokens);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function httpFehler(): iterable
    {
        yield '401' => [401];
        yield '429' => [429];
        yield '500' => [500];
    }

    public function testHttpFehlerKuerztDenAntworttextAuf200Zeichen(): void
    {
        $response = new MockResponse(str_repeat('x', 500) . 'ENDE', ['http_code' => 502]);

        $exception = $this->runExpectingException($response);

        self::assertStringNotContainsString('ENDE', $exception->getMessage());
        self::assertStringContainsString(str_repeat('x', 200), $exception->getMessage());
        self::assertStringNotContainsString(str_repeat('x', 201), $exception->getMessage());
    }

    public function testJsonAntwortStattStromErgibtLlmExceptionMitStatusOhneSchluessel(): void
    {
        $body = json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Antwort ' . self::API_KEY]]]]);
        $response = new MockResponse((string) $body, ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json; charset=utf-8']]);

        $exception = $this->runExpectingException($response);

        self::assertSame(200, $exception->getStatusCode());
        self::assertStringContainsString('HTTP 200', $exception->getMessage());
        self::assertStringNotContainsString(self::API_KEY, $exception->getMessage(), 'Der Schlüssel taucht nie in der Meldung auf.');
        self::assertStringNotContainsString('Antwort', $exception->getMessage(), 'Der Antworttext (Modellausgabe) steht nicht in der Meldung.');
        self::assertSame([], $this->tokens);
    }

    public function testStromOhneContentTypeBleibtErlaubt(): void
    {
        $body = 'data: ' . json_encode(self::delta(['content' => 'Hi'])) . "\n\ndata: [DONE]\n\n";

        $result = $this->callClient(new MockResponse([$body]));

        self::assertSame('Hi', $result->content);
    }

    public function testTransportfehlerErgibtStatus0OhneSchluessel(): void
    {
        $response = new MockResponse('', ['error' => 'Could not resolve host with ' . self::API_KEY]);

        $exception = $this->runExpectingException($response);

        self::assertSame(0, $exception->getStatusCode());
        self::assertStringNotContainsString(self::API_KEY, $exception->getMessage());
        self::assertStringContainsString('Could not resolve host', $exception->getMessage());
    }

    public function testZeitlimitImStromErgibtStatus0(): void
    {
        $response = new MockResponse((static function () {
            yield 'data: ' . json_encode(self::delta(['content' => 'Hal'])) . "\n\n";
            yield ''; // MockResponse: an empty chunk simulates the idle timeout
        })());

        $exception = $this->runExpectingException($response);

        self::assertSame(0, $exception->getStatusCode());
        self::assertStringContainsString('timeout', strtolower($exception->getMessage()));
        self::assertSame(['Hal'], $this->tokens);
    }

    public function testVerbindungsabbruchNachZweiFragmenten(): void
    {
        $response = new MockResponse((static function () {
            yield 'data: ' . json_encode(self::delta(['content' => 'Hal'])) . "\n\n";
            yield 'data: ' . json_encode(self::delta(['content' => 'lo'])) . "\n\ndata: {\"cho";
            yield new TransportException('Connection reset by peer');
        })());

        $exception = $this->runExpectingException($response);

        self::assertSame(0, $exception->getStatusCode());
        self::assertSame(['Hal', 'lo'], $this->tokens, 'Die Fragmente vor dem Abbruch kamen bei onToken an.');
    }

    /**
     * @param list<array<string, mixed>> $tools
     */
    public function testJeAnfrageEineLogzeileMitDienstHostStatusDauerTokenWerkzeugenUndFinishReason(): void
    {
        $logger = new RecordingLogger();
        $response = self::stream([
            self::delta(['content' => 'Geheime Antwort']),
            self::delta(['tool_calls' => [['index' => 0, 'id' => 'c1', 'function' => ['name' => 'search_products', 'arguments' => '{"term":"grill"}']]]]),
            self::delta(['tool_calls' => [['index' => 1, 'id' => 'c2', 'function' => ['name' => 'get_facets', 'arguments' => '{"term":"grill"}']]]]),
            self::delta([], 'tool_calls'),
            ['choices' => [], 'usage' => ['prompt_tokens' => 1450, 'completion_tokens' => 37]],
        ]);

        $this->callClient($response, [self::toolDefinition()], null, $logger);

        self::assertCount(1, $logger->records, 'Genau eine Logzeile je Anfrage.');
        $record = $logger->records[0];
        self::assertSame('info', $record['level']);
        $context = $record['context'];
        self::assertSame('llm', $context['service'] ?? null);
        self::assertSame('llm.example', $context['host'] ?? null, 'Nur der Host, kein Pfad.');
        self::assertSame(200, $context['status'] ?? null);
        self::assertIsInt($context['durationMs'] ?? null);
        self::assertGreaterThanOrEqual(0, $context['durationMs']);
        self::assertSame(1450, $context['promptTokens'] ?? null);
        self::assertSame(37, $context['completionTokens'] ?? null);
        self::assertSame(2, $context['toolCalls'] ?? null);
        self::assertSame('tool_calls', $context['finishReason'] ?? null);
        self::assertStringContainsString('service=llm host=llm.example status=200', $record['message'], 'Die Werte stehen auch in der Meldung (dev.sw.log gibt den Kontext nicht aus).');
        self::assertStringContainsString('promptTokens=1450 completionTokens=37 toolCalls=2 finishReason=tool_calls', $record['message']);
        $this->assertNoContentInLog($logger, ['Hallo', 'Geheime Antwort', 'grill', '/v1', 'chat/completions']);
    }

    public function testHttpFehlerWirdMitStatusProtokolliert(): void
    {
        $logger = new RecordingLogger();
        try {
            $this->callClient(new MockResponse('{"error":"Hallo ' . self::API_KEY . '"}', ['http_code' => 429]), [], null, $logger);
            self::fail('Erwartet wurde eine LlmException.');
        } catch (LlmException) {
        }

        self::assertCount(1, $logger->records);
        self::assertSame(429, $logger->records[0]['context']['status'] ?? null);
        self::assertNull($logger->records[0]['context']['promptTokens'] ?? null, 'Ohne Antwort kein Verbrauch.');
        $this->assertNoContentInLog($logger, ['Hallo']);
    }

    public function testTransportfehlerWirdMitStatus0Protokolliert(): void
    {
        $logger = new RecordingLogger();
        try {
            $this->callClient(new MockResponse('', ['error' => 'Verbindung zu ' . self::API_KEY . ' fehlgeschlagen']), [], null, $logger);
            self::fail('Erwartet wurde eine LlmException.');
        } catch (LlmException) {
        }

        self::assertSame(0, $logger->records[0]['context']['status'] ?? null);
        $this->assertNoContentInLog($logger, []);
    }

    public function testAbbruchDurchDenAufruferWirdOhneVerbrauchProtokolliert(): void
    {
        $logger = new RecordingLogger();
        $client = new OpenAiCompatibleLlmClient(new MockHttpClient(self::stream([self::delta(['content' => 'Hal']), self::delta(['content' => 'lo'])])), $logger);

        try {
            $client->stream(new LlmConfig('https://llm.example/v1', self::API_KEY, 'gpt-test'), self::MESSAGES, [], static function (): void {
                throw new \RuntimeException('Zeitlimit');
            });
            self::fail('Die Ausnahme des Aufrufers wird weitergereicht.');
        } catch (\RuntimeException $e) {
            self::assertSame('Zeitlimit', $e->getMessage());
        }

        self::assertCount(1, $logger->records, 'Auch ein abgebrochener Aufruf erhält seine Logzeile.');
        self::assertSame(200, $logger->records[0]['context']['status'] ?? null);
        self::assertTrue($logger->records[0]['context']['aborted'] ?? null, 'Der Abbruch ist gekennzeichnet.');
        self::assertNull($logger->records[0]['context']['promptTokens'] ?? null, 'Der Endpunkt liefert den Verbrauch erst am Ende des Stroms.');
    }

    /** @param list<string> $forbidden */
    private function assertNoContentInLog(RecordingLogger $logger, array $forbidden): void
    {
        $log = serialize($logger->records);
        foreach ([...$forbidden, self::API_KEY, 'Bearer'] as $text) {
            self::assertStringNotContainsString($text, $log, 'Nicht im Log: ' . $text);
        }
    }

    private function callClient(MockResponse $response, array $tools = [], ?LlmConfig $config = null, ?RecordingLogger $logger = null): LlmResult
    {
        $client = new OpenAiCompatibleLlmClient(new MockHttpClient($response), $logger);

        return $client->stream(
            $config ?? new LlmConfig('https://llm.example/v1', self::API_KEY, 'gpt-test'),
            self::MESSAGES,
            $tools,
            function (string $token): void {
                $this->tokens[] = $token;
            },
        );
    }

    private function runExpectingException(MockResponse $response): LlmException
    {
        try {
            $this->callClient($response);
        } catch (LlmException $exception) {
            return $exception;
        }

        self::fail('Erwartet wurde eine LlmException.');
    }

    /**
     * @param list<array<string, mixed>> $chunks
     */
    private static function stream(array $chunks, bool $done = true): MockResponse
    {
        $parts = array_map(static fn (array $chunk): string => 'data: ' . json_encode($chunk) . "\n\n", $chunks);
        if ($done) {
            $parts[] = "data: [DONE]\n\n";
        }

        return new MockResponse($parts, ['response_headers' => ['content-type' => 'text/event-stream']]);
    }

    /**
     * @param array<string, mixed> $delta
     *
     * @return array<string, mixed>
     */
    private static function delta(array $delta, ?string $finishReason = null): array
    {
        return ['id' => 'chatcmpl-1', 'object' => 'chat.completion.chunk', 'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finishReason]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function toolDefinition(): array
    {
        return ['type' => 'function', 'function' => ['name' => 'search_products', 'description' => 'Search', 'parameters' => ['type' => 'object', 'properties' => ['term' => ['type' => 'string']]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function requestBody(MockResponse $response): array
    {
        $body = $response->getRequestOptions()['body'];
        self::assertIsString($body);
        $decoded = json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
