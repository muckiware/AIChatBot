<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Store;

use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Agent\AgentErrorCode;
use AiChat\Service\Agent\CustomerLanguage;
use AiChat\Service\Llm\LlmClientInterface;
use AiChat\Service\Llm\LlmException;
use AiChat\Service\Logging\UtcTime;
use AiChat\Service\Settings\AddressForm;
use AiChat\Store\AiChatRequest;
use AiChat\Store\AiChatRoute;
use AiChat\Store\SseWriter;
use AiChat\Tests\Unit\Service\Agent\ScriptedStep;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Response;

/**
 * Task 5.2: POST /store-api/ai-chat checks input and limits, runs one dialogue turn through the agent
 * and streams the events as server-sent events. The chat model is a scripted fake in the test kernel.
 */
#[CoversClass(AiChatRoute::class)]
#[CoversClass(AiChatRequest::class)]
#[CoversClass(SseWriter::class)]
final class AiChatRouteTest extends TestCase
{
    use KernelTestBehaviour;

    private const PATH = '/store-api/ai-chat';

    private const PREFIX = 'AiChatPlugin.config.';

    private const DOMAIN = 'https://aichat-route.example';

    private const QUESTION = 'Welche Zebrakaffee-Sorten gibt es?';

    private static QueueLlmClient $llm;

    private Connection $connection;

    private SystemConfigService $systemConfig;

    private string $salesChannelId;

    private string $accessKey;

    /** @var list<string> */
    private array $productIds = [];

    public static function setUpBeforeClass(): void
    {
        // Fresh kernel, so the fake can replace the chat model before the route is built.
        KernelLifecycleManager::bootKernel();
        self::$llm = new QueueLlmClient();
        self::getContainer()->set(LlmClientInterface::class, self::$llm);
    }

    public static function tearDownAfterClass(): void
    {
        // The next test class gets a kernel without the fake.
        KernelLifecycleManager::bootKernel();
    }

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $systemConfig = self::getContainer()->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $systemConfig);
        $this->systemConfig = $systemConfig;

        (new Migration1767225600AiChatTables())->update($this->connection);
        $this->clearLogTables();
        self::$llm->script([]);
        $this->accessKey = AccessKeyHelper::generateAccessKey('sales-channel');
        $this->salesChannelId = $this->createSalesChannel();
    }

    protected function tearDown(): void
    {
        $context = Context::createDefaultContext();
        if ($this->productIds !== []) {
            $this->repository('product.repository')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->productIds), $context);
        }
        foreach (['enabled', 'llmBaseUrl', 'llmApiKey', 'llmModel', 'dailyTokenBudget', 'logMessages', 'timeBudgetSeconds', 'addressForm', 'rateLimitPerMinute'] as $field) {
            $this->systemConfig->set(self::PREFIX . $field, null, $this->salesChannelId);
        }
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], $context);
        $this->clearLogTables();
    }

    public function testTextantwortKommtAlsTokenUndDoneMitSitzungsIdUndWirdProtokolliert(): void
    {
        $this->enable(logMessages: true);
        self::$llm->script([ScriptedStep::text('Hallo', ' aus dem Shop')]);
        $sessionId = Uuid::randomHex();

        $response = $this->post(['sessionId' => $sessionId, 'message' => '  ' . self::QUESTION . '  ']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream; charset=utf-8', $response->getHeader('Content-Type'), 'Die Antwort ist ein SSE-Strom.');
        self::assertStringContainsString('no-cache', (string) $response->getHeader('Cache-Control'));
        self::assertSame('no', $response->getHeader('X-Accel-Buffering'), 'Nginx puffert den Strom nicht.');

        $events = $this->events($response);
        $types = array_column($events, 'event');
        self::assertSame(['token', 'token', 'done'], $types, 'Erst die Textstücke, dann genau ein done.');
        self::assertSame(['t' => 'Hallo'], $events[0]['data']);
        $done = $events[2]['data'];
        self::assertSame($sessionId, $done['sessionId'] ?? null, 'done nennt die Sitzungs-ID des Clients.');
        self::assertSame('ok', $done['status'] ?? null);
        self::assertSame([], $done['toolCalls'] ?? null, 'Ohne Werkzeug ist die Liste leer.');
        self::assertSame('Hallo aus dem Shop', $done['text'] ?? null);

        $config = self::$llm->configs[0];
        self::assertSame('https://llm.example.com/v1', $config->baseUrl, 'Die Einstellungen des Sales Channels gehen an das Modell.');
        self::assertSame('test-model', $config->model);
        self::assertSame(0, $config->maxTokens);
        self::assertSame(40, $config->timeout, 'Timeout = Zeitbudget (30 s) plus 10 Sekunden.');
        $lastMessage = self::$llm->calls()[0]['messages'];
        self::assertSame(['role' => 'user', 'content' => self::QUESTION], end($lastMessage), 'Die Frage geht getrimmt an das Modell.');
        $tools = array_map(static fn (array $tool): mixed => $tool['function']['name'] ?? null, self::$llm->calls()[0]['tools']);
        self::assertSame(['search_products', 'get_categories', 'get_facets', 'get_product', 'search_content'], $tools, 'Die fünf Werkzeuge in fester Reihenfolge.');

        self::assertSame([['user', self::QUESTION], ['assistant', 'Hallo aus dem Shop']], $this->messages($sessionId), 'Frage und Antwort stehen im Chat-Log.');
        $session = $this->session($sessionId);
        self::assertSame(10, (int) $session['prompt_tokens'], 'Die Token aus done werden der Sitzung gutgeschrieben.');
        self::assertSame(5, (int) $session['completion_tokens']);
    }

    public function testFolgefrageBekommtDieBisherigenZuegeDerSitzung(): void
    {
        $this->enable(logMessages: true);
        self::$llm->script([ScriptedStep::text('Erste Antwort'), ScriptedStep::text('Zweite Antwort')]);
        $sessionId = Uuid::randomHex();

        $this->post(['sessionId' => $sessionId, 'message' => 'Erste Frage']);
        $this->post(['sessionId' => $sessionId, 'message' => 'Zweite Frage']);

        $messages = self::$llm->calls()[1]['messages'];
        $history = array_map(static fn (array $message): array => [$message['role'], $message['content']], \array_slice($messages, 1));
        self::assertSame([
            ['user', 'Erste Frage'],
            ['assistant', 'Erste Antwort'],
            ['user', 'Zweite Frage'],
        ], $history, 'Der zweite Zug kennt Frage und Antwort des ersten, die neue Frage steht nur einmal am Ende.');
    }

    public function testOhneLogMessagesGibtEsKeinenVerlauf(): void
    {
        $this->enable(logMessages: false);
        self::$llm->script([ScriptedStep::text('Erste Antwort'), ScriptedStep::text('Zweite Antwort')]);
        $sessionId = Uuid::randomHex();

        $this->post(['sessionId' => $sessionId, 'message' => 'Erste Frage']);
        $this->post(['sessionId' => $sessionId, 'message' => 'Zweite Frage']);

        $messages = self::$llm->calls()[1]['messages'];
        self::assertCount(2, $messages, 'Nur System-Nachricht und neue Frage, weil ohne Freigabe kein Inhalt gespeichert wird.');
        self::assertSame([['user', null], ['assistant', null], ['user', null], ['assistant', null]], $this->messages($sessionId), 'Rollen ja, Inhalte nein.');
    }

    public function testWerkzeugaufrufWirdInDoneGenanntUndProtokolliert(): void
    {
        $this->enable(logMessages: true);
        self::$llm->script([
            ScriptedStep::toolCall('c1', 'get_categories', '{"term":"Nichtvorhandenes Xylophon"}'),
            ScriptedStep::text('Dazu habe ich keine Kategorie gefunden.'),
        ]);
        $sessionId = Uuid::randomHex();

        $events = $this->events($this->post(['sessionId' => $sessionId, 'message' => 'Habt ihr Xylophone?']));

        $done = $this->last($events, 'done');
        self::assertSame(['get_categories'], $done['toolCalls'] ?? null, 'done nennt das ausgeführte Werkzeug.');
        $calls = $this->connection->fetchAllAssociative(
            'SELECT tool, arguments, result_count, duration_ms, status, LOWER(HEX(message_id)) AS message_id FROM ai_chat_tool_call'
        );
        self::assertCount(1, $calls, 'Ein Eintrag je Werkzeugaufruf.');
        self::assertSame('get_categories', $calls[0]['tool']);
        self::assertSame('empty', $calls[0]['status'], 'Ohne Treffer ist der Status empty.');
        self::assertSame(0, (int) $calls[0]['result_count']);
        self::assertIsNumeric($calls[0]['duration_ms'], 'Die Dauer wird gespeichert.');
        self::assertGreaterThanOrEqual(0, (int) $calls[0]['duration_ms']);
        self::assertSame(['term' => 'Nichtvorhandenes Xylophon'], json_decode((string) $calls[0]['arguments'], true), 'Mit logMessages werden die Argumente gespeichert.');
        $userMessageId = $this->connection->fetchOne("SELECT LOWER(HEX(id)) FROM ai_chat_message WHERE role = 'user'");
        self::assertSame($userMessageId, $calls[0]['message_id'], 'Der Werkzeugaufruf hängt an der Frage des Zugs.');
    }

    public function testProduktsucheMitTrefferSendetProductsVorDone(): void
    {
        $this->enable(logMessages: false);
        $this->createProduct('Zebrakaffee Hochland', 'AICHAT-ROUTE-1');
        self::$llm->script([
            ScriptedStep::toolCall('c1', 'search_products', '{"term":"Zebrakaffee"}'),
            ScriptedStep::text('Ich habe einen Zebrakaffee gefunden.'),
        ]);

        $events = $this->events($this->post(['sessionId' => Uuid::randomHex(), 'message' => self::QUESTION]));

        $types = array_column($events, 'event');
        self::assertContains('products', $types, 'Treffer der Produktsuche kommen als products-Ereignis.');
        self::assertLessThan(array_search('done', $types, true), array_search('products', $types, true), 'products kommt vor done.');
        $products = $this->last($events, 'products');
        $items = $products['items'] ?? [];
        self::assertIsArray($items);
        self::assertSame(['AICHAT-ROUTE-1'], array_column($items, 'productNumber'), 'Das Testprodukt ist der Treffer.');
        self::assertSame(['search_products'], $this->last($events, 'done')['toolCalls'] ?? null);
        $calls = $this->connection->fetchAllAssociative('SELECT status, result_count, arguments FROM ai_chat_tool_call');
        self::assertSame([['status' => 'ok', 'result_count' => 1, 'arguments' => null]], array_map(
            static fn (array $call): array => ['status' => $call['status'], 'result_count' => (int) $call['result_count'], 'arguments' => $call['arguments']],
            $calls
        ), 'Ohne logMessages werden Status und Trefferzahl gespeichert, die Argumente nicht.');
    }

    public function testAbgeschalteterBotLiefertDisabled(): void
    {
        $this->enable(logMessages: false);
        $this->systemConfig->set(self::PREFIX . 'enabled', false, $this->salesChannelId);

        $response = $this->post(['sessionId' => Uuid::randomHex(), 'message' => self::QUESTION]);

        self::assertSame(200, $response->getStatusCode());
        $this->assertSingleError($response, 'DISABLED');
        self::assertSame(0, self::$llm->callCount(), 'Das Modell wird nicht gefragt.');
        self::assertSame(0, $this->rowCount('ai_chat_session'), 'Ohne Bot kein Chat-Log.');
    }

    public function testOhneEndpunktLiefertDisabled(): void
    {
        $this->enable(logMessages: false);
        $this->systemConfig->set(self::PREFIX . 'llmBaseUrl', 'http://llm.example.com/v1', $this->salesChannelId);

        $response = $this->post(['sessionId' => Uuid::randomHex(), 'message' => self::QUESTION]);

        self::assertSame(200, $response->getStatusCode());
        $this->assertSingleError($response, 'DISABLED');
        self::assertSame(0, self::$llm->callCount());
    }

    /** @return iterable<string, array{string, string}> */
    public static function addressForms(): iterable
    {
        yield 'du' => ['du', AgentErrorCode::RATE_LIMIT_DE_DU];
        yield 'sie' => ['sie', AgentErrorCode::RATE_LIMIT_DE_SIE];
    }

    #[DataProvider('addressForms')]
    public function testDisabledUndRateLimitMeldenInDerEingestelltenAnrede(string $addressForm, string $rateLimitMessage): void
    {
        $this->enable(logMessages: false);
        $this->systemConfig->set(self::PREFIX . 'addressForm', $addressForm, $this->salesChannelId);
        $german = $this->germanLanguageId();
        self::$llm->script(array_fill(0, 10, ScriptedStep::text('Antwort')));
        $sessionId = Uuid::randomHex();

        for ($i = 1; $i <= 10; ++$i) {
            $this->post(['sessionId' => $sessionId, 'message' => 'Frage ' . $i], $german);
        }
        $rateLimit = $this->events($this->post(['sessionId' => $sessionId, 'message' => 'Frage 11'], $german));
        self::assertSame('RATE_LIMIT', $rateLimit[0]['data']['code'] ?? null);
        self::assertSame($rateLimitMessage, $rateLimit[0]['data']['message'] ?? null, 'RATE_LIMIT in der Anrede ' . $addressForm . '.');

        $this->systemConfig->set(self::PREFIX . 'enabled', false, $this->salesChannelId);
        $disabled = $this->events($this->post(['sessionId' => Uuid::randomHex(), 'message' => self::QUESTION], $german));
        self::assertSame('DISABLED', $disabled[0]['data']['code'] ?? null);
        self::assertSame(AgentErrorCode::Disabled->message(new CustomerLanguage('de-DE', 'Deutsch'), AddressForm::from($addressForm)), $disabled[0]['data']['message'] ?? null);
    }

    public function testUngueltigeEingabeMeldetInDerEingestelltenAnrede(): void
    {
        $this->enable(logMessages: false);
        $this->systemConfig->set(self::PREFIX . 'addressForm', 'du', $this->salesChannelId);

        $events = $this->events($this->post(['sessionId' => Uuid::randomHex(), 'message' => ''], $this->germanLanguageId()));

        self::assertSame(AgentErrorCode::INVALID_INPUT_DE_DU, $events[0]['data']['message'] ?? null);
    }

    public function testFehlerDesAgentenMeldetInDerEingestelltenAnrede(): void
    {
        $this->enable(logMessages: false);
        $this->systemConfig->set(self::PREFIX . 'addressForm', 'du', $this->salesChannelId);
        self::$llm->script([new LlmException('LLM request failed with HTTP 503', 503)]);

        $events = $this->events($this->post(['sessionId' => Uuid::randomHex(), 'message' => self::QUESTION], $this->germanLanguageId()));

        self::assertSame(AgentErrorCode::PROVIDER_UNAVAILABLE_DE_DU, $events[0]['data']['message'] ?? null, 'Route und ChatTurnRunner geben die Anrede an die Schleife weiter.');
    }

    public function testElfteAnfrageDerselbenSitzungLiefertRateLimit(): void
    {
        $this->enable(logMessages: false);
        // Das Limit je Sales Channel (Standard 10) würde sonst zuerst greifen.
        $this->systemConfig->set(self::PREFIX . 'rateLimitPerMinute', 0, $this->salesChannelId);
        self::$llm->script(array_fill(0, 10, ScriptedStep::text('Antwort')));
        $sessionId = Uuid::randomHex();

        for ($i = 1; $i <= 10; ++$i) {
            $events = $this->events($this->post(['sessionId' => $sessionId, 'message' => 'Frage ' . $i]));
            self::assertSame('done', end($events)['event'] ?? null, 'Anfrage ' . $i . ' ist erlaubt.');
        }
        $response = $this->post(['sessionId' => $sessionId, 'message' => 'Frage 11']);

        self::assertSame(200, $response->getStatusCode());
        $this->assertSingleError($response, 'RATE_LIMIT');
        self::assertSame(10, self::$llm->callCount(), 'Die elfte Anfrage erreicht das Modell nicht.');
    }

    public function testElfteAnfrageVerschiedenerSitzungenImSalesChannelLiefertRateLimit(): void
    {
        $this->enable(logMessages: false);
        self::$llm->script(array_fill(0, 10, ScriptedStep::text('Antwort')));

        for ($i = 1; $i <= 10; ++$i) {
            $events = $this->events($this->post(['sessionId' => Uuid::randomHex(), 'message' => 'Frage ' . $i]));
            self::assertSame('done', end($events)['event'] ?? null, 'Anfrage ' . $i . ' (eigene Sitzung) ist erlaubt.');
        }
        $response = $this->post(['sessionId' => Uuid::randomHex(), 'message' => 'Frage 11']);

        $this->assertSingleError($response, 'RATE_LIMIT');
        self::assertSame(10, self::$llm->callCount(), 'Die elfte Anfrage erreicht das Modell nicht (Standard 10 je Sales Channel).');
    }

    public function testRateLimitNullSchaltetDasLimitJeSalesChannelAb(): void
    {
        $this->enable(logMessages: false);
        $this->systemConfig->set(self::PREFIX . 'rateLimitPerMinute', 0, $this->salesChannelId);
        self::$llm->script(array_fill(0, 26, ScriptedStep::text('Antwort')));

        for ($i = 1; $i <= 26; ++$i) {
            $events = $this->events($this->post(['sessionId' => Uuid::randomHex(), 'message' => 'Frage ' . $i]));
            self::assertSame('done', end($events)['event'] ?? null, 'Mit 0 ist Anfrage ' . $i . ' erlaubt.');
        }
    }

    public function testVerbrauchtesTagesbudgetLiefertBudgetExceeded(): void
    {
        $this->enable(logMessages: false);
        $this->systemConfig->set(self::PREFIX . 'dailyTokenBudget', 1000, $this->salesChannelId);
        $now = UtcTime::format(microtime(true));
        $this->connection->insert('ai_chat_session', [
            'id' => Uuid::randomBytes(),
            'sales_channel_id' => Uuid::fromHexToBytes($this->salesChannelId),
            'session_hash' => hash('sha256', 'andere Sitzung'),
            'locale' => 'de-DE',
            'prompt_tokens' => 700,
            'completion_tokens' => 300,
            'started_at' => $now,
            'last_activity_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->systemConfig->set(self::PREFIX . 'addressForm', 'du', $this->salesChannelId);

        $response = $this->post(['sessionId' => Uuid::randomHex(), 'message' => self::QUESTION], $this->germanLanguageId());

        self::assertSame(200, $response->getStatusCode());
        $this->assertSingleError($response, 'BUDGET_EXCEEDED');
        self::assertSame(
            AgentErrorCode::DAILY_BUDGET_EXCEEDED_DE_DU,
            $this->events($response)[0]['data']['message'] ?? null,
            'Das Tagesbudget meldet sich mit eigenem Text (in der eingestellten Anrede), nicht mit dem des Zugbudgets.'
        );
        self::assertSame(0, self::$llm->callCount());
        self::assertSame(1, $this->rowCount('ai_chat_session'), 'Für die abgewiesene Anfrage entsteht keine Sitzung.');
    }

    public function testRestDesTagesbudgetsIstDasTokenbudgetDesZugs(): void
    {
        $this->enable(logMessages: false);
        $this->systemConfig->set(self::PREFIX . 'dailyTokenBudget', 1010, $this->salesChannelId);
        $now = UtcTime::format(microtime(true));
        $this->connection->insert('ai_chat_session', [
            'id' => Uuid::randomBytes(),
            'sales_channel_id' => Uuid::fromHexToBytes($this->salesChannelId),
            'session_hash' => hash('sha256', 'andere Sitzung'),
            'locale' => 'de-DE',
            'prompt_tokens' => 1000,
            'completion_tokens' => 0,
            'started_at' => $now,
            'last_activity_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::$llm->script([
            ScriptedStep::toolCall('c1', 'get_categories', '{"term":"Budget"}'),
            ScriptedStep::text('nie erreicht'),
        ]);

        $sessionId = Uuid::randomHex();
        $response = $this->post(['sessionId' => $sessionId, 'message' => self::QUESTION], $this->germanLanguageId());

        $this->assertSingleError($response, 'BUDGET_EXCEEDED');
        self::assertSame(AgentErrorCode::BUDGET_EXCEEDED_DE_SIE, $this->events($response)[0]['data']['message'] ?? null, 'Das erschöpfte Zugbudget behält den bisherigen Text.');
        self::assertSame(1, self::$llm->callCount(), 'Nach dem ersten Aufruf (15 Token) ist der Rest von 10 Token verbraucht.');
        $session = $this->session($sessionId);
        self::assertSame(10, (int) $session['prompt_tokens'], 'Auch ein Zug, der mit BUDGET_EXCEEDED endet, bucht seine Token.');
        self::assertSame(5, (int) $session['completion_tokens']);
    }

    public function testFehlerDesModellsNachDemErstenAufrufBuchtDieVerbrauchtenToken(): void
    {
        $this->enable(logMessages: false);
        self::$llm->script([
            ScriptedStep::toolCall('c1', 'get_categories', '{"term":"Grill"}'),
            new LlmException('LLM request failed with HTTP 503', 503),
        ]);
        $sessionId = Uuid::randomHex();

        $response = $this->post(['sessionId' => $sessionId, 'message' => self::QUESTION]);

        $this->assertSingleError($response, 'PROVIDER_UNAVAILABLE');
        $session = $this->session($sessionId);
        self::assertSame(10, (int) $session['prompt_tokens'], 'Die Token des ersten Aufrufs zählen für das Tagesbudget.');
        self::assertSame(5, (int) $session['completion_tokens']);
    }

    /** @return iterable<string, array{string|null}> */
    public static function invalidBodies(): iterable
    {
        yield 'leere Frage' => [json_encode(['sessionId' => Uuid::randomHex(), 'message' => "  \n "], \JSON_THROW_ON_ERROR)];
        yield 'zu lange Frage' => [json_encode(['sessionId' => Uuid::randomHex(), 'message' => str_repeat('ä', 2001)], \JSON_THROW_ON_ERROR)];
        yield 'Frage ist keine Zeichenkette' => [json_encode(['sessionId' => Uuid::randomHex(), 'message' => ['Frage']], \JSON_THROW_ON_ERROR)];
        yield 'Sitzungs-ID weder UUID noch Hex' => [json_encode(['sessionId' => 'meine-sitzung', 'message' => self::QUESTION], \JSON_THROW_ON_ERROR)];
        yield 'Sitzungs-ID zu kurz' => [json_encode(['sessionId' => 'abc123', 'message' => self::QUESTION], \JSON_THROW_ON_ERROR)];
        yield 'Sitzungs-ID fehlt' => [json_encode(['message' => self::QUESTION], \JSON_THROW_ON_ERROR)];
        yield 'fehlender Body' => [null];
    }

    #[DataProvider('invalidBodies')]
    public function testUngueltigeEingabeLiefert400MitInvalidInput(?string $body): void
    {
        $this->enable(logMessages: true);

        $response = $this->postRaw($body);

        self::assertSame(400, $response->getStatusCode(), 'Ungültige Eingabe ist ein Fehler des Clients.');
        self::assertStringStartsWith('text/event-stream', (string) $response->getHeader('Content-Type'), 'Auch der Fehler kommt als SSE, damit das Widget nur einen Leseweg braucht.');
        $this->assertSingleError($response, 'INVALID_INPUT');
        self::assertSame(0, self::$llm->callCount());
        self::assertSame(0, $this->rowCount('ai_chat_session'), 'Nichts im Chat-Log.');
        self::assertSame(0, $this->rowCount('ai_chat_message'));
    }

    public function testUuidMitBindestrichenIstEineGueltigeSitzungsId(): void
    {
        $this->enable(logMessages: false);
        self::$llm->script([ScriptedStep::text('Ja')]);
        $sessionId = '0F8FAD5B-D9CB-469F-A165-70867728950E';

        $events = $this->events($this->post(['sessionId' => $sessionId, 'message' => self::QUESTION]));

        self::assertSame($sessionId, $this->last($events, 'done')['sessionId'] ?? null);
    }

    public function testFehlerDesModellsLiefertProviderUnavailable(): void
    {
        $this->enable(logMessages: false);
        self::$llm->script([new LlmException('LLM request failed with HTTP 503: ' . self::QUESTION, 503)]);

        $response = $this->post(['sessionId' => Uuid::randomHex(), 'message' => self::QUESTION]);

        self::assertSame(200, $response->getStatusCode(), 'Fehler des Agenten kommen im Strom.');
        $this->assertSingleError($response, 'PROVIDER_UNAVAILABLE');
        self::assertStringNotContainsString('503', (string) $response->getContent(), 'Die Meldung der Exception erreicht den Browser nicht.');
    }

    public function testOhneZugangsschluesselAntwortetDieStoreApiSelbst(): void
    {
        $this->enable(logMessages: false);

        $browser = $this->browser();
        $browser->request('POST', self::PATH, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(['sessionId' => Uuid::randomHex(), 'message' => self::QUESTION], \JSON_THROW_ON_ERROR));
        $response = $browser->getInternalResponse();

        self::assertGreaterThanOrEqual(400, $response->getStatusCode(), 'Ohne sw-access-key lehnt die Store-API ab.');
        self::assertStringNotContainsString('event:', (string) $response->getContent(), 'Kein Ereignis des Plugins.');
        self::assertIsArray(json_decode((string) $response->getContent(), true)['errors'] ?? null, 'Die übliche Fehlerantwort der Store-API.');
        self::assertSame(0, self::$llm->callCount());
    }

    private function assertSingleError(Response $response, string $code): void
    {
        $events = $this->events($response);
        self::assertSame(['error'], array_column($events, 'event'), 'Genau ein error-Ereignis.');
        self::assertSame($code, $events[0]['data']['code'] ?? null);
        self::assertIsString($events[0]['data']['message'] ?? null, 'Das Ereignis hat eine Meldung für den Kunden.');
        self::assertNotSame('', $events[0]['data']['message']);
    }

    /**
     * @return list<array{event: string, data: array<string, mixed>}>
     */
    private function events(Response $response): array
    {
        $content = (string) $response->getContent();
        self::assertStringEndsWith("\n\n", $content, 'Jedes Ereignis endet mit einer Leerzeile.');

        $events = [];
        foreach (explode("\n\n", rtrim($content, "\n")) as $block) {
            $lines = explode("\n", $block);
            self::assertCount(2, $lines, 'Ein Ereignis besteht aus einer event- und einer data-Zeile.');
            self::assertStringStartsWith('event: ', $lines[0]);
            self::assertStringStartsWith('data: ', $lines[1]);
            $data = json_decode(substr($lines[1], 6), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            $events[] = ['event' => substr($lines[0], 7), 'data' => $data];
        }

        return $events;
    }

    /**
     * @param list<array{event: string, data: array<string, mixed>}> $events
     *
     * @return array<string, mixed>
     */
    private function last(array $events, string $type): array
    {
        $matching = array_values(array_filter($events, static fn (array $event): bool => $event['event'] === $type));
        self::assertNotSame([], $matching, 'Ereignis ' . $type . ' fehlt.');

        return end($matching)['data'];
    }

    /** @param array<string, mixed> $body */
    private function post(array $body, ?string $languageId = null): Response
    {
        return $this->postRaw(json_encode($body, \JSON_THROW_ON_ERROR), $languageId);
    }

    private function postRaw(?string $body, ?string $languageId = null): Response
    {
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'text/event-stream',
            'HTTP_SW_ACCESS_KEY' => $this->accessKey,
        ];
        if ($languageId !== null) {
            $server['HTTP_SW_LANGUAGE_ID'] = $languageId;
        }
        $browser = $this->browser();
        $browser->request('POST', self::PATH, [], [], $server, $body);

        // The internal response holds the content the browser captured from the streamed response.
        return $browser->getInternalResponse();
    }

    private function browser(): KernelBrowser
    {
        return KernelLifecycleManager::createBrowser(self::getKernel());
    }

    private function enable(bool $logMessages): void
    {
        $values = [
            'enabled' => true,
            'llmBaseUrl' => 'https://llm.example.com/v1/',
            'llmApiKey' => 'sk-route-test',
            'llmModel' => 'test-model',
            'logMessages' => $logMessages,
            'dailyTokenBudget' => 0,
            'timeBudgetSeconds' => 30,
        ];
        foreach ($values as $field => $value) {
            $this->systemConfig->set(self::PREFIX . $field, $value, $this->salesChannelId);
        }
    }

    /** @return list<array{string, string|null}> role and content, oldest first */
    private function messages(string $clientSessionId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT m.role, m.content FROM ai_chat_message m
             INNER JOIN ai_chat_session s ON s.id = m.session_id
             WHERE s.session_hash = ? ORDER BY m.created_at, m.role DESC',
            [hash('sha256', $clientSessionId)]
        );

        return array_map(static fn (array $row): array => [(string) $row['role'], $row['content'] === null ? null : (string) $row['content']], $rows);
    }

    /** @return array<string, mixed> */
    private function session(string $clientSessionId): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM ai_chat_session WHERE session_hash = ?', [hash('sha256', $clientSessionId)]);
        self::assertIsArray($row, 'Die Sitzung steht im Chat-Log.');

        return $row;
    }

    private function rowCount(string $table): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `' . $table . '`');
    }

    private function clearLogTables(): void
    {
        foreach (['ai_chat_tool_call', 'ai_chat_message', 'ai_chat_session', 'ai_chat_rate_limit'] as $table) {
            $this->connection->executeStatement('DELETE FROM `' . $table . '`');
        }
    }

    private function createProduct(string $name, string $number): void
    {
        $id = Uuid::randomHex();
        $this->repository('product.repository')->create([[
            'id' => $id,
            'productNumber' => $number,
            'stock' => 10,
            'active' => true,
            'name' => $name,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 19.99, 'net' => 16.8, 'linked' => false]],
            'taxId' => $this->firstId('tax'),
            'visibilities' => [['salesChannelId' => $this->salesChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ]], Context::createDefaultContext());
        $this->productIds[] = $id;
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat route test',
            'active' => true,
            'accessKey' => $this->accessKey,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'currencyId' => Defaults::CURRENCY,
            'paymentMethodId' => $this->firstId('payment_method'),
            'shippingMethodId' => $this->firstId('shipping_method'),
            'countryId' => $this->firstId('country'),
            'customerGroupId' => $this->firstId('customer_group'),
            'navigationCategoryId' => (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM category WHERE parent_id IS NULL LIMIT 1'),
            'languages' => array_map(static fn (string $languageId): array => ['id' => $languageId], array_values(array_unique([Defaults::LANGUAGE_SYSTEM, $this->germanLanguageId()]))),
            'currencies' => [['id' => Defaults::CURRENCY]],
            'countries' => [['id' => $this->firstId('country')]],
            'paymentMethods' => [['id' => $this->firstId('payment_method')]],
            'shippingMethods' => [['id' => $this->firstId('shipping_method')]],
            'domains' => [[
                'url' => self::DOMAIN,
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->firstId('snippet_set'),
            ]],
        ]], Context::createDefaultContext());

        return $id;
    }

    private function germanLanguageId(): string
    {
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(language.id)) FROM language INNER JOIN locale ON locale.id = language.locale_id WHERE locale.code = ?',
            ['de-DE']
        );
        self::assertIsString($id, 'Die Testinstallation braucht die Sprache de-DE.');

        return $id;
    }

    private function firstId(string $table): string
    {
        return (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM `' . $table . '` LIMIT 1');
    }

    private function repository(string $id): EntityRepository
    {
        $repository = self::getContainer()->get($id);
        self::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
