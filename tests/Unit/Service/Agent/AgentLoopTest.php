<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Agent;

use AiChat\Service\Agent\AgentErrorCode;
use AiChat\Service\Agent\AgentEvent;
use AiChat\Service\Agent\AgentLimits;
use AiChat\Service\Agent\AgentLoop;
use AiChat\Service\Agent\AgentRequest;
use AiChat\Service\Agent\AgentRun;
use AiChat\Service\Agent\AgentTurnStatus;
use AiChat\Service\Agent\CustomerLanguage;
use AiChat\Service\Agent\PromptBuilder;
use AiChat\Service\Agent\ToolCallHandler;
use AiChat\Service\Agent\ToolExecutorInterface;
use AiChat\Service\Agent\ToolResultEvents;
use AiChat\Service\Llm\LlmConfig;
use AiChat\Service\Llm\LlmException;
use AiChat\Service\Llm\LlmToolCall;
use AiChat\Service\Settings\AddressForm;
use AiChat\Service\Tools\ToolInterface;
use AiChat\Service\Tools\ToolResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AgentLoop::class)]
#[CoversClass(AgentRun::class)]
#[CoversClass(ToolCallHandler::class)]
#[CoversClass(ToolResultEvents::class)]
#[CoversClass(AgentRequest::class)]
#[CoversClass(AgentEvent::class)]
#[CoversClass(AgentTurnStatus::class)]
#[CoversClass(AgentErrorCode::class)]
final class AgentLoopTest extends TestCase
{
    private const SECRET_QUESTION = 'Geheime Kundenfrage zu Grills';

    private ManualClock $clock;

    private RecordingEventSink $sink;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new ManualClock();
        $this->sink = new RecordingEventSink();
        $this->logger = new RecordingLogger();
    }

    public function testTextDirektSendetTokenJeFragmentUndDoneOk(): void
    {
        $client = new ScriptedLlmClient([ScriptedStep::text('Hallo', ', wie kann ich helfen?')]);
        $executor = $this->executor();

        $this->runTurn($client, $executor);

        self::assertSame(['token', 'token', 'done'], $this->sink->types(), 'Ein token je Fragment, dann done.');
        self::assertSame(['t' => 'Hallo'], $this->sink->events[0]->data);
        self::assertSame(['t' => ', wie kann ich helfen?'], $this->sink->events[1]->data);
        self::assertSame([
            'status' => 'ok',
            'text' => 'Hallo, wie kann ich helfen?',
            'toolCalls' => [],
            'usage' => ['promptTokens' => 10, 'completionTokens' => 5],
        ], $this->done()->data, 'done enthält Status, Text, Werkzeuge und Verbrauch.');
        self::assertSame([], $executor->executed, 'Kein Werkzeug ausgeführt.');
        self::assertCount(1, $client->calls);
    }

    public function testPromptGehtMitWerkzeugschemasAnDasModell(): void
    {
        $client = new ScriptedLlmClient([ScriptedStep::text('Hallo')]);

        $this->runTurn($client, $this->executor());

        $messages = $client->calls[0]['messages'];
        self::assertSame('system', $messages[0]['role'], 'Die Systemnachricht kommt vom PromptBuilder.');
        self::assertSame(['role' => 'user', 'content' => self::SECRET_QUESTION], $messages[\count($messages) - 1], 'Die Frage steht zuletzt.');
        self::assertSame(
            ['search_products', 'search_content', 'get_product'],
            array_map(static fn (array $tool): mixed => $tool['function']['name'], $client->calls[0]['tools']),
            'Alle Werkzeuge gehen als Schema an das Modell.'
        );
    }

    public function testSucheNachProduktenSendetProdukteDannTextUndHaengtToolNachrichtAn(): void
    {
        $items = [['productId' => 'p1', 'name' => 'Grill'], ['productId' => 'p2', 'name' => 'Kugelgrill']];
        $client = new ScriptedLlmClient([
            ScriptedStep::toolCall('call_1', 'search_products', '{"term": "Grill"}'),
            ScriptedStep::text('Hier sind zwei Grills.'),
        ]);
        $executor = $this->executor(['search_products' => ToolResult::fromData(['total' => 2, 'items' => $items, 'limit' => 8, 'isEmpty' => false])]);

        $this->runTurn($client, $executor);

        self::assertSame(['products', 'token', 'done'], $this->sink->types());
        self::assertSame(['items' => $items], $this->sink->events[0]->data, 'products enthält die Items des Ergebnisses.');
        self::assertSame('ok', $this->done()->data['status']);
        self::assertSame(['search_products'], $this->done()->data['toolCalls']);
        self::assertSame(['promptTokens' => 20, 'completionTokens' => 10], $this->done()->data['usage'], 'Verbrauch aller Modellaufrufe addiert.');
        self::assertSame([['name' => 'search_products', 'arguments' => ['term' => 'Grill']]], $executor->executed, 'Genau ein Aufruf mit den dekodierten Argumenten.');

        $messages = $client->calls[1]['messages'];
        $assistant = $messages[\count($messages) - 2];
        self::assertSame('assistant', $assistant['role']);
        self::assertNull($assistant['content'], 'Ohne Text vor dem Aufruf ist der Inhalt null.');
        self::assertSame(
            [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'search_products', 'arguments' => '{"term": "Grill"}']]],
            $assistant['tool_calls'],
            'assistant-Nachricht mit tool_calls im OpenAI-Format.'
        );
        $tool = $messages[\count($messages) - 1];
        self::assertSame('tool', $tool['role']);
        self::assertSame('call_1', $tool['tool_call_id'], 'tool-Nachricht mit der id des Aufrufs.');
        self::assertSame(['total' => 2, 'items' => $items, 'limit' => 8, 'isEmpty' => false], self::decode($tool['content']), 'Daten als JSON-Text.');
    }

    public function testTextVorDemWerkzeugaufrufBleibtInDerAssistantNachricht(): void
    {
        $client = new ScriptedLlmClient([
            new ScriptedStep(['Ich suche ', 'kurz.'], [new LlmToolCall('call_1', 'search_products', '{"term":"Grill"}')]),
            ScriptedStep::text(' Gefunden.'),
        ]);

        $this->runTurn($client, $this->executor());

        $messages = $client->calls[1]['messages'];
        self::assertSame('Ich suche kurz.', $messages[\count($messages) - 2]['content']);
        self::assertSame('Ich suche kurz. Gefunden.', $this->done()->data['text'], 'Der Text aller Modellaufrufe zählt.');
    }

    public function testSucheNachInhaltenSendetQuellenNurMitUrlUndOhneDuplikate(): void
    {
        $items = [
            ['title' => 'Versand', 'url' => 'https://shop.example/page/cms/1', 'heading' => 'Österreich', 'text' => '…', 'score' => 0.8],
            ['title' => 'Handbuch', 'url' => '', 'heading' => 'Pflege', 'text' => '…', 'score' => 0.7],
            ['title' => 'Versand', 'url' => 'https://shop.example/page/cms/1', 'heading' => 'Schweiz', 'text' => '…', 'score' => 0.6],
        ];
        $client = new ScriptedLlmClient([
            ScriptedStep::toolCall('call_1', 'search_content', '{"query":"Versand"}'),
            ScriptedStep::text('Der Versand dauert zwei Tage.'),
        ]);

        $this->runTurn($client, $this->executor(['search_content' => ToolResult::fromData(['total' => 3, 'items' => $items, 'isEmpty' => false])]));

        self::assertSame(['citations', 'token', 'done'], $this->sink->types());
        self::assertSame(
            ['items' => [['title' => 'Versand', 'url' => 'https://shop.example/page/cms/1']]],
            $this->sink->events[0]->data,
            'Nur title und url, ohne leere URL und ohne doppelte URL.'
        );
    }

    public function testLeeresOderFehlerhaftesErgebnisSendetKeineProdukte(): void
    {
        $client = new ScriptedLlmClient([
            new ScriptedStep([], [
                new LlmToolCall('call_1', 'search_products', '{"term":"Grill"}'),
                new LlmToolCall('call_2', 'get_product', '{"id":"x"}'),
            ]),
            ScriptedStep::text('Leider nichts gefunden.'),
        ]);

        $this->runTurn($client, $this->executor([
            'search_products' => ToolResult::fromData(['total' => 0, 'items' => [], 'isEmpty' => true], true),
            'get_product' => ToolResult::fromError('Product not found'),
        ]));

        self::assertSame(['token', 'done'], $this->sink->types(), 'Aus leeren Ergebnissen und Fehlern kommen keine Ereignisse.');
        $tool = $client->calls[1]['messages'][\count($client->calls[1]['messages']) - 1];
        self::assertSame(['error' => 'Product not found'], self::decode($tool['content']), 'Fehlerergebnis als {error: Meldung}.');
    }

    public function testVierLeereErgebnisseHintereinanderEndenMitNoResults(): void
    {
        $client = new ScriptedLlmClient([
            ScriptedStep::toolCall('c1', 'search_products', '{"term":"a"}'),
            ScriptedStep::toolCall('c2', 'search_products', '{"term":"b"}'),
            ScriptedStep::toolCall('c3', 'search_products', '{"term":"c"}'),
            ScriptedStep::toolCall('c4', 'search_products', '{"term":"d"}'),
            ScriptedStep::text('nie erreicht'),
        ]);
        $executor = $this->executor(['search_products' => ToolResult::fromData(['total' => 0, 'items' => [], 'isEmpty' => true], true)]);

        $this->runTurn($client, $executor);

        self::assertSame('no_results', $this->done()->data['status']);
        self::assertCount(4, $executor->executed, 'Vier Werkzeugaufrufe.');
        self::assertCount(4, $client->calls, 'Kein fünfter Modellaufruf.');
        self::assertSame(['done'], $this->sink->types());
    }

    public function testEinTrefferSetztDieZaehlungLeererErgebnisseZurueck(): void
    {
        $empty = ToolResult::fromData(['total' => 0, 'items' => [], 'isEmpty' => true], true);
        $client = new ScriptedLlmClient([
            ScriptedStep::toolCall('c1', 'search_products', '{"term":"a"}'),
            ScriptedStep::toolCall('c2', 'search_products', '{"term":"b"}'),
            ScriptedStep::toolCall('c3', 'search_products', '{"term":"c"}'),
            ScriptedStep::toolCall('c4', 'get_product', '{"id":"p1"}'),
            ScriptedStep::toolCall('c5', 'search_products', '{"term":"d"}'),
            ScriptedStep::text('Antwort'),
        ]);

        $this->runTurn($client, $this->executor(['search_products' => $empty, 'get_product' => ToolResult::fromData(['productId' => 'p1'])]));

        self::assertSame('ok', $this->done()->data['status'], 'Nach einem Treffer beginnt die Zählung neu.');
    }

    public function testSechsModellaufrufeMitWerkzeugaufrufenEndenMitStepLimit(): void
    {
        $steps = [];
        for ($i = 1; $i <= 7; ++$i) {
            $steps[] = ScriptedStep::toolCall('c' . $i, 'get_product', \sprintf('{"id":"p%d"}', $i));
        }
        $client = new ScriptedLlmClient($steps);

        $this->runTurn($client, $this->executor());

        self::assertSame('step_limit', $this->done()->data['status']);
        self::assertCount(6, $client->calls, 'Höchstens sechs Modellaufrufe (Standard maxSteps).');
        self::assertCount(6, $this->done()->data['toolCalls']);
    }

    public function testMaxStepsAusDenGrenzenGilt(): void
    {
        $client = new ScriptedLlmClient([
            ScriptedStep::toolCall('c1', 'get_product', '{"id":"p1"}'),
            ScriptedStep::toolCall('c2', 'get_product', '{"id":"p2"}'),
        ]);

        $this->runTurn($client, $this->executor(), new AgentLimits(maxSteps: 1));

        self::assertSame('step_limit', $this->done()->data['status']);
        self::assertCount(1, $client->calls);
    }

    public function testUnbekanntesWerkzeugLiefertFehlerergebnisUndDieSchleifeLaeuftWeiter(): void
    {
        $client = new ScriptedLlmClient([
            ScriptedStep::toolCall('call_1', 'delete_shop', '{}'),
            ScriptedStep::text('Das kann ich nicht.'),
        ]);
        $executor = $this->executor();

        $this->runTurn($client, $executor);

        $tool = self::lastMessage($client, 1);
        self::assertSame('call_1', $tool['tool_call_id']);
        self::assertSame(['error' => 'Unknown tool "delete_shop".'], self::decode($tool['content']));
        self::assertSame([], $executor->executed);
        self::assertSame('ok', $this->done()->data['status']);
        self::assertSame([], $this->done()->data['toolCalls'], 'Nicht ausgeführte Aufrufe stehen nicht in toolCalls.');
    }

    public function testGleicherAufrufWirdNurEinmalAusgefuehrtUndBekommtEinenHinweis(): void
    {
        $client = new ScriptedLlmClient([
            ScriptedStep::toolCall('call_1', 'get_product', '{"id":"p1","x":{"b":1,"a":2}}'),
            ScriptedStep::toolCall('call_2', 'get_product', '  {"x":{"a":2,"b":1}, "id":"p1"} '),
            ScriptedStep::text('Fertig.'),
        ]);
        $executor = $this->executor();

        $this->runTurn($client, $executor);

        self::assertCount(1, $executor->executed, 'Das Werkzeug läuft nur einmal, auch bei anderer Schlüsselreihenfolge.');
        $second = self::lastMessage($client, 2);
        self::assertSame('call_2', $second['tool_call_id']);
        self::assertSame(['productId' => 'p1', 'note' => 'already requested in this turn'], self::decode($second['content']), 'Früheres Ergebnis mit note.');
        self::assertSame(['get_product'], $this->done()->data['toolCalls']);
        self::assertSame('ok', $this->done()->data['status']);
    }

    public function testDritteInhaltssucheWirdNichtAusgefuehrt(): void
    {
        $client = new ScriptedLlmClient([
            ScriptedStep::toolCall('c1', 'search_content', '{"query":"Versand"}'),
            ScriptedStep::toolCall('c2', 'search_content', '{"query":"Lieferzeit"}'),
            ScriptedStep::toolCall('c3', 'search_content', '{"query":"Rückgabe"}'),
            ScriptedStep::text('Antwort'),
        ]);
        $executor = $this->executor(['search_content' => ToolResult::fromData(['total' => 1, 'items' => [['title' => 'Versand', 'url' => 'https://s/1']], 'isEmpty' => false])]);

        $this->runTurn($client, $executor);

        self::assertCount(2, $executor->executed, 'Höchstens zwei Inhaltssuchen je Zug.');
        $content = self::decode(self::lastMessage($client, 3)['content']);
        self::assertSame(['error' => ToolCallHandler::SEARCH_CONTENT_LIMIT], $content, 'Die dritte Suche ist ein Fehlerergebnis.');
        self::assertStringContainsString('answer from the sections you already have', ToolCallHandler::SEARCH_CONTENT_LIMIT, 'Die Meldung sagt dem Modell, aus den bisherigen Abschnitten zu antworten.');
        self::assertSame(2, \count($this->sink->ofType('citations')));
    }

    public function testUngueltigesJsonInDenArgumentenRuftDasWerkzeugNichtAuf(): void
    {
        $client = new ScriptedLlmClient([
            new ScriptedStep([], [
                new LlmToolCall('c1', 'search_products', '{"term": "Gri'),
                new LlmToolCall('c2', 'search_products', '"Grill"'),
                new LlmToolCall('c3', 'search_products', ''),
            ]),
            ScriptedStep::text('Antwort'),
        ]);
        $executor = $this->executor();

        $this->runTurn($client, $executor);

        self::assertSame([], $executor->executed, 'Das Werkzeug wird nicht aufgerufen.');
        $messages = $client->calls[1]['messages'];
        foreach (\array_slice($messages, -3) as $message) {
            self::assertSame(['error' => 'Arguments must be a valid JSON object.'], self::decode($message['content']));
        }
        self::assertSame('ok', $this->done()->data['status']);
    }

    public function testZeitgrenzeMittenImStromEndetMitTimeLimitUndBisherigemText(): void
    {
        $clock = $this->clock;
        $client = new ScriptedLlmClient([new ScriptedStep(
            ['Eins ', 'zwei ', 'drei ', 'vier'],
            beforeFragment: static function (int $index) use ($clock): void {
                if ($index === 2) {
                    $clock->advance(31);
                }
            },
        )]);

        $this->runTurn($client, $this->executor());

        self::assertSame(['token', 'token', 'done'], $this->sink->types());
        self::assertSame('time_limit', $this->done()->data['status']);
        self::assertSame('Eins zwei ', $this->done()->data['text'], 'Text der Fragmente vor der Grenze.');
        self::assertSame(3, $client->deliveredFragments, 'Der Strom wird nach der Grenze nicht weiter gelesen.');
    }

    public function testZeitgrenzeVorEinemWerkzeugaufrufFuehrtDasWerkzeugNichtAus(): void
    {
        $clock = $this->clock;
        $client = new ScriptedLlmClient([new ScriptedStep(
            ['Ich suche.'],
            [new LlmToolCall('c1', 'search_products', '{"term":"Grill"}')],
            afterStream: static fn () => $clock->advance(30.5),
        )]);
        $executor = $this->executor();

        $this->runTurn($client, $executor);

        self::assertSame([], $executor->executed, 'Werkzeug nicht ausgeführt.');
        self::assertSame(['status' => 'time_limit', 'text' => 'Ich suche.', 'toolCalls' => [], 'usage' => ['promptTokens' => 10, 'completionTokens' => 5]], $this->done()->data);
    }

    public function testZeitgrenzeVorDemNaechstenModellaufruf(): void
    {
        $clock = $this->clock;
        $executor = new FakeToolExecutor(['get_product' => ToolResult::fromData(['productId' => 'p1'])]);
        $client = new ScriptedLlmClient([
            new ScriptedStep([], [new LlmToolCall('c1', 'get_product', '{"id":"p1"}')], afterStream: static fn () => $clock->advance(29)),
            ScriptedStep::text('nie erreicht'),
        ]);
        $slowExecutor = new class($executor, $clock) implements ToolExecutorInterface {
            public function __construct(private readonly FakeToolExecutor $inner, private readonly ManualClock $clock)
            {
            }

            public function execute(ToolInterface $tool, array $arguments): ToolResult
            {
                $this->clock->advance(2);

                return $this->inner->execute($tool, $arguments);
            }
        };

        $this->runTurn($client, $slowExecutor);

        self::assertCount(1, $client->calls, 'Nach Ablauf der Zeit kein weiterer Modellaufruf.');
        self::assertSame('time_limit', $this->done()->data['status']);
        self::assertSame(['get_product'], $this->done()->data['toolCalls']);
    }

    public function testVerbrauchtesTokenbudgetVerhindertDenNaechstenModellaufruf(): void
    {
        $client = new ScriptedLlmClient([
            new ScriptedStep([], [new LlmToolCall('c1', 'get_product', '{"id":"p1"}')], promptTokens: 80, completionTokens: 20),
            ScriptedStep::text('nie erreicht'),
        ]);

        $this->runTurn($client, $this->executor(), new AgentLimits(tokenBudget: 100));

        self::assertCount(1, $client->calls, 'Kein weiterer Modellaufruf.');
        self::assertSame(['error'], $this->sink->types(), 'Nur ein error, kein done.');
        self::assertSame('BUDGET_EXCEEDED', $this->sink->events[0]->data['code']);
        self::assertSame(AgentErrorCode::BudgetExceeded->message(new CustomerLanguage('de-DE', 'Deutsch')), $this->sink->events[0]->data['message']);
        self::assertSame(['promptTokens' => 80, 'completionTokens' => 20], $this->sink->events[0]->data['usage'], 'Der error nennt den bisherigen Verbrauch.');
    }

    public function testFehlerDesModellsNachDemErstenAufrufNenntDenBisherigenVerbrauch(): void
    {
        $client = new ScriptedLlmClient([
            new ScriptedStep([], [new LlmToolCall('c1', 'get_product', '{"id":"p1"}')], promptTokens: 30, completionTokens: 7),
            new LlmException('HTTP 503', 503),
        ]);

        $this->runTurn($client, $this->executor());

        self::assertSame(['error'], $this->sink->types(), 'Nur ein error, kein done.');
        self::assertSame('PROVIDER_UNAVAILABLE', $this->sink->events[0]->data['code']);
        self::assertSame(['promptTokens' => 30, 'completionTokens' => 7], $this->sink->events[0]->data['usage'], 'Die Token des ersten Aufrufs stehen im error.');
    }

    public function testFehlerDesModellsWirdZuProviderUnavailableOhneMeldung(): void
    {
        $secret = 'HTTP 429: ' . self::SECRET_QUESTION;
        $client = new ScriptedLlmClient([new LlmException($secret, 429)]);

        $this->runTurn($client, $this->executor(), language: new CustomerLanguage('en-GB', 'English'));

        self::assertSame(['error'], $this->sink->types());
        self::assertSame(
            ['code' => 'PROVIDER_UNAVAILABLE', 'message' => AgentErrorCode::PROVIDER_UNAVAILABLE_EN, 'usage' => ['promptTokens' => 0, 'completionTokens' => 0]],
            $this->sink->events[0]->data,
            'Englische Meldung für en-GB, ohne Text der Exception; ohne erfolgreichen Aufruf kein Verbrauch.'
        );
        $log = serialize($this->logger->records);
        self::assertStringNotContainsString('429: ', $log, 'Die Meldung der Exception steht nicht im Log.');
        self::assertStringNotContainsString(self::SECRET_QUESTION, $log);
        self::assertStringContainsString(LlmException::class, $log, 'Ins Log kommt die Exception-Klasse.');
    }

    public function testFehlermeldungenSindDeutschFuerDeutscheGebietsschemas(): void
    {
        $client = new ScriptedLlmClient([LlmException::connectionFailed('timeout')]);

        $this->runTurn($client, $this->executor(), language: new CustomerLanguage('de-AT', 'Deutsch'));

        self::assertSame(AgentErrorCode::PROVIDER_UNAVAILABLE_DE_SIE, $this->sink->events[0]->data['message']);
    }

    public function testErrorEreignisTraegtDieMeldungInDerEingestelltenAnrede(): void
    {
        $this->runTurn(new ScriptedLlmClient([LlmException::connectionFailed('timeout')]), $this->executor(), addressForm: AddressForm::Du);

        self::assertSame(AgentErrorCode::PROVIDER_UNAVAILABLE_DE_DU, $this->sink->events[0]->data['message'], 'Du-Fassung bei addressForm du.');
    }

    public function testBudgetFehlerTraegtDieMeldungInDerEingestelltenAnrede(): void
    {
        $client = new ScriptedLlmClient([
            new ScriptedStep([], [new LlmToolCall('c1', 'get_product', '{"id":"p1"}')], promptTokens: 80, completionTokens: 20),
            ScriptedStep::text('nie erreicht'),
        ]);

        $this->runTurn($client, $this->executor(), new AgentLimits(tokenBudget: 100), addressForm: AddressForm::Du);

        self::assertSame(AgentErrorCode::BUDGET_EXCEEDED_DE_DU, $this->sink->events[0]->data['message']);
    }

    public function testDieAnredeErreichtDenPrompt(): void
    {
        $client = new ScriptedLlmClient([ScriptedStep::text('Gern.')]);

        $this->runTurn($client, $this->executor(), addressForm: AddressForm::Du);

        $system = $client->calls[0]['messages'][0]['content'] ?? null;
        self::assertIsString($system);
        self::assertStringContainsString('mit Du an', $system, 'Die Schleife gibt die Anrede an den Prompt weiter.');
    }

    public function testRateLimitHatEigenenCodeUndMeldungAufDeutschUndEnglisch(): void
    {
        self::assertSame('RATE_LIMIT', AgentErrorCode::RateLimit->value, 'Der Code für das Rate-Limit lautet RATE_LIMIT.');
        self::assertSame(
            AgentErrorCode::RATE_LIMIT_DE_SIE,
            AgentErrorCode::RateLimit->message(new CustomerLanguage('de-DE', 'Deutsch')),
            'Deutsche Meldung für de-DE.'
        );
        self::assertSame(
            AgentErrorCode::RATE_LIMIT_EN,
            AgentErrorCode::RateLimit->message(new CustomerLanguage('en-GB', 'English')),
            'Englische Meldung für en-GB.'
        );
        self::assertNotSame(AgentErrorCode::RATE_LIMIT_DE_SIE, AgentErrorCode::RATE_LIMIT_EN, 'Die beiden Meldungen unterscheiden sich.');
    }

    /** @return iterable<string, array{AgentErrorCode, string, string, string}> */
    public static function routeErrorCodes(): iterable
    {
        yield 'abgeschaltet' => [AgentErrorCode::Disabled, 'DISABLED', AgentErrorCode::DISABLED_DE, AgentErrorCode::DISABLED_EN];
        yield 'Rate-Limit' => [AgentErrorCode::RateLimit, 'RATE_LIMIT', AgentErrorCode::RATE_LIMIT_DE_SIE, AgentErrorCode::RATE_LIMIT_EN];
        yield 'ungültige Eingabe' => [AgentErrorCode::InvalidInput, 'INVALID_INPUT', AgentErrorCode::INVALID_INPUT_DE_SIE, AgentErrorCode::INVALID_INPUT_EN];
    }

    #[DataProvider('routeErrorCodes')]
    public function testFehlercodesDerRouteHabenCodeUndMeldungAufDeutschUndEnglisch(AgentErrorCode $code, string $value, string $german, string $english): void
    {
        self::assertSame($value, $code->value, 'Der Code steht so im error-Ereignis.');
        self::assertSame($german, $code->message(new CustomerLanguage('de-CH', 'Deutsch')), 'Deutsche Meldung für de-CH.');
        self::assertSame($english, $code->message(new CustomerLanguage('fr-FR', 'Français')), 'Englische Meldung für andere Sprachen.');
        self::assertNotSame($german, $english, 'Die beiden Meldungen unterscheiden sich.');
        self::assertNotSame('', trim($german), 'Die deutsche Meldung ist nicht leer.');
        self::assertNotSame('', trim($english), 'Die englische Meldung ist nicht leer.');
    }

    public function testDasLogEnthaeltKeineFrageUndKeineAntwort(): void
    {
        $client = new ScriptedLlmClient([
            ScriptedStep::toolCall('c1', 'search_products', '{"term":"Geheimbegriff"}'),
            ScriptedStep::text('Geheime Antwort'),
        ]);

        $this->runTurn($client, $this->executor());

        $log = serialize($this->logger->records);
        foreach ([self::SECRET_QUESTION, 'Geheimbegriff', 'Geheime Antwort'] as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
    }

    /**
     * @param array<string, ToolResult> $results
     */
    private function executor(array $results = []): FakeToolExecutor
    {
        return new FakeToolExecutor($results + [
            'search_products' => ToolResult::fromData(['total' => 1, 'items' => [['productId' => 'p1']], 'limit' => 8, 'isEmpty' => false]),
            'search_content' => ToolResult::fromData(['total' => 0, 'items' => [], 'isEmpty' => true], true),
            'get_product' => ToolResult::fromData(['productId' => 'p1']),
        ]);
    }

    private function runTurn(
        ScriptedLlmClient $client,
        ToolExecutorInterface $executor,
        AgentLimits $limits = new AgentLimits(),
        CustomerLanguage $language = new CustomerLanguage('de-DE', 'Deutsch'),
        AddressForm $addressForm = AddressForm::Sie,
    ): void {
        $tools = [
            new FakeTool('search_products', 'Search products.', ['type' => 'object', 'properties' => []]),
            new FakeTool('search_content', 'Search content.', ['type' => 'object', 'properties' => []]),
            new FakeTool('get_product', 'Get product.', ['type' => 'object', 'properties' => []]),
        ];
        $request = new AgentRequest($language, [], self::SECRET_QUESTION, '', new LlmConfig('https://llm.example/v1', '', 'model'), $tools, $limits, $addressForm);

        (new AgentLoop($client, new PromptBuilder(), $this->logger, $this->clock))->run($request, $executor, $this->sink);
    }

    private function done(): AgentEvent
    {
        $done = $this->sink->ofType('done');
        self::assertCount(1, $done, 'Genau ein done-Ereignis.');

        return $done[0];
    }

    /**
     * @return array<string, mixed>
     */
    private static function lastMessage(ScriptedLlmClient $client, int $call): array
    {
        $messages = $client->calls[$call]['messages'];

        return $messages[\count($messages) - 1];
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function decode(mixed $json): array
    {
        self::assertIsString($json);
        $data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
