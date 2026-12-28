<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Embedding;

use AiChat\Service\Embedding\EmbeddingConfig;
use AiChat\Service\Embedding\EmbeddingException;
use AiChat\Service\Embedding\OpenAiCompatibleEmbeddingClient;
use AiChat\Service\Logging\EndpointRequestLog;
use AiChat\Tests\Unit\Service\Agent\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(OpenAiCompatibleEmbeddingClient::class)]
#[CoversClass(EmbeddingConfig::class)]
#[CoversClass(EmbeddingException::class)]
#[CoversClass(EndpointRequestLog::class)]
final class OpenAiCompatibleEmbeddingClientTest extends TestCase
{
    private const FAKE_KEY = 'sk-unit-test-not-a-real-key';

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    public function testVierzigTexteErgebenDreiBatchesUndVektorenInEingabereihenfolge(): void
    {
        $texts = array_map(static fn (int $i): string => 'text-' . $i, range(0, 39));
        $client = $this->clientAnsweringInReverseOrder();

        $vectors = (new OpenAiCompatibleEmbeddingClient($client))->embed($texts, $this->config(batchSize: 16));

        self::assertCount(3, $this->requests, 'Drei Requests für 40 Texte bei Batchgrösse 16');
        self::assertSame([16, 16, 8], array_map(fn (array $r): int => \count($this->body($r)['input']), $this->requests));
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://api.example.test/v1/embeddings', $this->requests[0]['url']);
        self::assertSame('text-16', $this->body($this->requests[1])['input'][0], 'Zweiter Batch beginnt mit Text 16');
        self::assertCount(40, $vectors);
        foreach ($vectors as $i => $vector) {
            self::assertSame([(float) $i, 1.0], $vector, 'Vektor ' . $i . ' steht an seiner Eingabeposition');
        }
    }

    public function testHttp400LoestExceptionMitStatusUndAntworttextAus(): void
    {
        $client = $this->recordingClient(new MockResponse('{"error": {"message": "Batch too large"}}', ['http_code' => 400]));

        try {
            (new OpenAiCompatibleEmbeddingClient($client))->embed(['a'], $this->config());
            self::fail('Bei HTTP 400 muss eine EmbeddingException fliegen');
        } catch (EmbeddingException $e) {
            self::assertSame(400, $e->getStatusCode());
            self::assertStringContainsString('Batch too large', $e->getMessage());
            self::assertStringContainsString('400', $e->getMessage());
        }
    }

    public function testLangerFehlertextWirdAufHoechstens200ZeichenGekuerzt(): void
    {
        $client = $this->recordingClient(new MockResponse(str_repeat('x', 1000), ['http_code' => 500]));

        try {
            (new OpenAiCompatibleEmbeddingClient($client))->embed(['a'], $this->config());
            self::fail('Bei HTTP 500 muss eine EmbeddingException fliegen');
        } catch (EmbeddingException $e) {
            self::assertSame(500, $e->getStatusCode());
            self::assertStringContainsString(str_repeat('x', 200), $e->getMessage());
            self::assertStringNotContainsString(str_repeat('x', 201), $e->getMessage());
        }
    }

    public function testGesetzterKeyStehtImHeaderAberNichtInDerExceptionNachricht(): void
    {
        $echoingBody = '{"error": {"message": "Incorrect API key provided: ' . self::FAKE_KEY . '"}}';
        $client = $this->recordingClient(new MockResponse($echoingBody, ['http_code' => 401]));

        try {
            (new OpenAiCompatibleEmbeddingClient($client))->embed(['a'], $this->config(apiKey: self::FAKE_KEY));
            self::fail('Bei HTTP 401 muss eine EmbeddingException fliegen');
        } catch (EmbeddingException $e) {
            self::assertSame(401, $e->getStatusCode());
            self::assertFalse(str_contains($e->getMessage(), self::FAKE_KEY), 'Der API-Key darf nicht in der Nachricht stehen');
        }

        self::assertContains('Authorization: Bearer ' . self::FAKE_KEY, $this->headers($this->requests[0], 'authorization'));
        self::assertContains('Content-Type: application/json', $this->headers($this->requests[0], 'content-type'));
    }

    public function testLeererKeyErzeugtKeinenAuthorizationHeader(): void
    {
        $client = $this->recordingClient($this->okResponse(1));

        (new OpenAiCompatibleEmbeddingClient($client))->embed(['a'], $this->config(apiKey: ''));

        self::assertSame([], $this->headers($this->requests[0], 'authorization'), 'Ohne Key kein Authorization-Header');
    }

    public function testDimensionsNullWirdNichtGesendet(): void
    {
        $client = $this->recordingClient($this->okResponse(1));

        (new OpenAiCompatibleEmbeddingClient($client))->embed(['a'], $this->config(dimensions: 0));

        $body = $this->body($this->requests[0]);
        self::assertArrayNotHasKey('dimensions', $body);
        self::assertSame('test-embed', $body['model']);
        self::assertSame(['a'], $body['input']);
    }

    public function testDimensions512WirdGesendet(): void
    {
        $client = $this->recordingClient($this->okResponse(1));

        (new OpenAiCompatibleEmbeddingClient($client))->embed(['a'], $this->config(dimensions: 512));

        self::assertSame(512, $this->body($this->requests[0])['dimensions']);
    }

    public function testLeereEingabelisteOhneHttpAufruf(): void
    {
        $client = $this->recordingClient();

        $vectors = (new OpenAiCompatibleEmbeddingClient($client))->embed([], $this->config());

        self::assertSame([], $vectors);
        self::assertSame(0, $client->getRequestsCount(), 'Kein HTTP-Aufruf bei leerer Eingabe');
    }

    public function testUnterschiedlicheVektorlaengenLoesenExceptionAus(): void
    {
        $body = json_encode(['data' => [
            ['index' => 0, 'embedding' => [0.1, 0.2]],
            ['index' => 1, 'embedding' => [0.1, 0.2, 0.3]],
        ]], \JSON_THROW_ON_ERROR);
        $client = $this->recordingClient(new MockResponse($body));

        $this->expectException(EmbeddingException::class);
        (new OpenAiCompatibleEmbeddingClient($client))->embed(['a', 'b'], $this->config());
    }

    public function testVerbindungsfehlerErgibtStatuscodeNull(): void
    {
        $client = $this->recordingClient(new MockResponse('', ['error' => 'Could not resolve host']));

        try {
            (new OpenAiCompatibleEmbeddingClient($client))->embed(['a'], $this->config(apiKey: self::FAKE_KEY));
            self::fail('Bei einem Verbindungsfehler muss eine EmbeddingException fliegen');
        } catch (EmbeddingException $e) {
            self::assertSame(0, $e->getStatusCode());
            self::assertFalse(str_contains($e->getMessage(), self::FAKE_KEY), 'Der API-Key darf nicht in der Nachricht stehen');
        }
    }

    public function testBatchgroesseUnterEinsWirdAbgelehnt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->config(batchSize: 0);
    }

    public function testTimeoutStehtInDenRequestOptionsJedesBatches(): void
    {
        $client = $this->recordingClient($this->okResponse(1), $this->okResponse(1));

        (new OpenAiCompatibleEmbeddingClient($client))->embed(['a', 'b'], $this->config(batchSize: 1, timeout: 45));

        self::assertCount(2, $this->requests);
        foreach ($this->requests as $request) {
            self::assertEquals(45, $request['options']['timeout'], 'Jeder Request trägt den konfigurierten Timeout');
        }
    }

    public function testTimeoutStandardIstDreissigSekunden(): void
    {
        $config = new EmbeddingConfig(baseUrl: 'https://api.example.test/v1', apiKey: '', model: 'm', dimensions: 0);

        self::assertSame(30, $config->timeout);
        self::assertSame(16, $config->batchSize);
    }

    public function testTimeoutUnterEinsWirdAbgelehnt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->config(timeout: 0);
    }

    public function testJeBatchEineLogzeileMitDienstHostStatusDauerUndZahlDerEingabenOhneInhalt(): void
    {
        $logger = new RecordingLogger();
        $texts = array_map(static fn (int $i): string => 'Kauf widerrufen ' . $i, range(0, 19));

        (new OpenAiCompatibleEmbeddingClient($this->recordingClient($this->okResponse(16), $this->okResponse(4)), $logger))
            ->embed($texts, $this->config(apiKey: self::FAKE_KEY, batchSize: 16));

        self::assertCount(2, $logger->records, 'Eine Logzeile je HTTP-Anfrage (zwei Batches).');
        self::assertSame([16, 4], array_map(static fn (array $r): mixed => $r['context']['inputs'] ?? null, $logger->records));
        $record = $logger->records[0];
        self::assertSame('info', $record['level']);
        self::assertSame('embedding', $record['context']['service'] ?? null);
        self::assertSame('api.example.test', $record['context']['host'] ?? null);
        self::assertSame(200, $record['context']['status'] ?? null);
        self::assertIsInt($record['context']['durationMs'] ?? null);
        self::assertStringContainsString('service=embedding host=api.example.test status=200', $record['message']);
        self::assertStringContainsString('inputs=16', $record['message']);
        $log = serialize($logger->records);
        foreach (['Kauf widerrufen', self::FAKE_KEY, 'test-embed', '/v1/embeddings'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $log, 'Nicht im Log: ' . $forbidden);
        }
    }

    public function testFehlgeschlageneAnfrageWirdMitStatusProtokolliert(): void
    {
        $logger = new RecordingLogger();
        try {
            (new OpenAiCompatibleEmbeddingClient($this->recordingClient(new MockResponse('{"error":"Kauf"}', ['http_code' => 401])), $logger))
                ->embed(['Kauf widerrufen'], $this->config());
            self::fail('Bei HTTP 401 muss eine EmbeddingException fliegen');
        } catch (EmbeddingException) {
        }

        self::assertCount(1, $logger->records);
        self::assertSame(401, $logger->records[0]['context']['status'] ?? null);
        self::assertSame(1, $logger->records[0]['context']['inputs'] ?? null);
        self::assertStringNotContainsString('Kauf', serialize($logger->records));
    }

    private function config(string $apiKey = '', int $dimensions = 0, int $batchSize = 16, int $timeout = 30): EmbeddingConfig
    {
        return new EmbeddingConfig(
            baseUrl: 'https://api.example.test/v1',
            apiKey: $apiKey,
            model: 'test-embed',
            dimensions: $dimensions,
            batchSize: $batchSize,
            timeout: $timeout,
        );
    }

    private function recordingClient(MockResponse ...$responses): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return array_shift($responses) ?? self::fail('Unerwarteter zusätzlicher Request');
        });
    }

    /** Answers each batch with vectors [globalIndex, 1.0], listing data[] in reverse order. */
    private function clientAnsweringInReverseOrder(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $request = ['method' => $method, 'url' => $url, 'options' => $options];
            $this->requests[] = $request;
            $data = [];
            foreach ($this->body($request)['input'] as $index => $text) {
                $data[] = ['object' => 'embedding', 'index' => $index, 'embedding' => [(float) substr($text, 5), 1.0]];
            }

            return new MockResponse(json_encode(['data' => array_reverse($data)], \JSON_THROW_ON_ERROR));
        });
    }

    private function okResponse(int $count): MockResponse
    {
        $data = array_map(static fn (int $i): array => ['index' => $i, 'embedding' => [0.5, 0.5]], range(0, $count - 1));

        return new MockResponse(json_encode(['data' => $data], \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array{options: array<string, mixed>} $request
     *
     * @return array<string, mixed>
     */
    private function body(array $request): array
    {
        $body = $request['options']['body'] ?? '';
        self::assertIsString($body);

        return json_decode($body, true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array{options: array<string, mixed>} $request
     *
     * @return list<string>
     */
    private function headers(array $request, string $name): array
    {
        return $request['options']['normalized_headers'][$name] ?? [];
    }
}
