<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Logging;

use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Logging\ChatLogger;
use AiChat\Tests\Unit\Service\Agent\ManualClock;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Task 4.5: sessions are recognised by the hash of the widget session id; message contents and tool
 * arguments are only stored when AiChatPlugin.config.logMessages is enabled for the sales channel (A7).
 */
#[CoversClass(ChatLogger::class)]
final class ChatLoggerTest extends TestCase
{
    use KernelTestBehaviour;

    private const LOG_MESSAGES = 'AiChatPlugin.config.logMessages';

    private const START = 1_780_000_000.25;

    private Connection $connection;

    private ManualClock $clock;

    private SalesChannelFixture $salesChannels;

    private ChatLogger $logger;

    private string $salesChannelId;

    protected function setUp(): void
    {
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $systemConfig = $container->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $systemConfig);
        $salesChannelRepository = $container->get('sales_channel.repository');
        self::assertInstanceOf(EntityRepository::class, $salesChannelRepository);

        (new Migration1767225600AiChatTables())->update($this->connection);
        $this->clearLogTables();
        $this->salesChannels = new SalesChannelFixture($this->connection, $salesChannelRepository, $systemConfig);
        $this->salesChannelId = $this->salesChannels->create();
        $this->clock = new ManualClock(self::START);
        $this->logger = new ChatLogger($this->connection, $systemConfig, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->salesChannels->cleanUp();
        $this->clearLogTables();
    }

    public function testNeueSitzungSpeichertNurDenHashDerKundenSitzung(): void
    {
        $clientSessionId = 'widget-' . Uuid::randomHex();

        $id = $this->logger->startSession($this->salesChannelId, $clientSessionId, 'de-DE');

        self::assertTrue(Uuid::isValid($id), 'startSession gibt die Hex-ID der Sitzungszeile zurück.');
        $row = $this->session($id);
        self::assertSame(hash('sha256', $clientSessionId), $row['session_hash'], 'Die Sitzung wird über den SHA-256-Hash erkannt.');
        self::assertSame($this->salesChannelId, $row['sales_channel'], 'Der Sales Channel wird gespeichert.');
        self::assertSame('de-DE', $row['locale']);
        self::assertSame('2026-05-28 20:26:40.250', $row['started_at'], 'started_at ist die Zeit der Uhr in UTC.');
        self::assertSame($row['started_at'], $row['last_activity_at'], 'Bei einer neuen Sitzung sind Start und letzte Aktivität gleich.');
        self::assertSame(0, (int) $row['prompt_tokens'], 'Eine neue Sitzung hat 0 Prompt-Token.');
        self::assertSame(0, (int) $row['completion_tokens'], 'Eine neue Sitzung hat 0 Completion-Token.');
        self::assertStringNotContainsString(
            $clientSessionId,
            serialize($this->connection->fetchAllAssociative('SELECT * FROM ai_chat_session')),
            'Die rohe Kunden-Sitzungs-ID steht in keiner Spalte.'
        );
    }

    public function testBekannteSitzungWirdAufgefrischtUndAndereErgibtNeueZeile(): void
    {
        $clientSessionId = 'widget-' . Uuid::randomHex();
        $id = $this->logger->startSession($this->salesChannelId, $clientSessionId, 'de-DE');
        $this->clock->advance(90.5);

        $again = $this->logger->startSession($this->salesChannelId, $clientSessionId, 'en-GB');

        self::assertSame($id, $again, 'Dieselbe Kunden-Sitzung ergibt dieselbe Zeile.');
        self::assertSame(1, $this->sessionCount(), 'Es entsteht keine zweite Zeile.');
        $row = $this->session($id);
        self::assertSame('2026-05-28 20:26:40.250', $row['started_at'], 'started_at bleibt unverändert.');
        self::assertSame('2026-05-28 20:28:10.750', $row['last_activity_at'], 'last_activity_at wird neu gesetzt.');
        self::assertSame('en-GB', $row['locale'], 'Die übergebene Sprache ersetzt die alte.');

        $this->logger->startSession($this->salesChannelId, $clientSessionId, null);
        self::assertSame('en-GB', $this->session($id)['locale'], 'Ohne Sprache bleibt die gespeicherte erhalten.');

        $other = $this->logger->startSession($this->salesChannelId, 'widget-' . Uuid::randomHex(), null);
        self::assertNotSame($id, $other, 'Eine andere Kunden-Sitzung erhält eine eigene Zeile.');
        self::assertSame(2, $this->sessionCount());
    }

    public function testOhneFreigabeWerdenWederInhaltNochArgumenteGespeichert(): void
    {
        $sessionId = $this->logger->startSession($this->salesChannelId, 'widget-' . Uuid::randomHex(), null);

        $this->logger->logMessage($sessionId, 'user', 'Ich suche eine rote Jacke', null);
        $this->logger->logMessage($sessionId, 'tool', 'Ergebnis mit drei Treffern', 'search_products');
        $this->logger->logToolCall($sessionId, null, 'search_products', ['query' => 'rote Jacke'], 3, 412, 'ok');

        $messages = $this->connection->fetchAllAssociative(
            'SELECT role, content, tool_name, created_at FROM ai_chat_message WHERE session_id = ? ORDER BY role DESC',
            [Uuid::fromHexToBytes($sessionId)]
        );
        self::assertCount(2, $messages, 'Beide Nachrichten werden protokolliert.');
        self::assertSame(['user', null, null], [$messages[0]['role'], $messages[0]['content'], $messages[0]['tool_name']], 'Rolle wird gespeichert, Inhalt bleibt leer.');
        self::assertSame(['tool', null, 'search_products'], [$messages[1]['role'], $messages[1]['content'], $messages[1]['tool_name']], 'Werkzeugname wird gespeichert, Inhalt bleibt leer.');
        self::assertSame('2026-05-28 20:26:40.250', $messages[0]['created_at'], 'created_at kommt von der Uhr (UTC).');

        $call = $this->toolCall($sessionId);
        self::assertSame('search_products', $call['tool']);
        self::assertNull($call['arguments'], 'Ohne Freigabe bleiben die Argumente leer.');
        self::assertSame(3, (int) $call['result_count'], 'Die Trefferzahl wird immer gespeichert.');
        self::assertSame(412, (int) $call['duration_ms'], 'Die Dauer wird immer gespeichert.');
        self::assertSame('ok', $call['status'], 'Der Status wird immer gespeichert.');
        self::assertNull($call['message_id'], 'Ohne Nachrichten-ID bleibt message_id leer.');

        $stored = serialize([
            $this->connection->fetchAllAssociative('SELECT * FROM ai_chat_message'),
            $this->connection->fetchAllAssociative('SELECT * FROM ai_chat_tool_call'),
        ]);
        self::assertStringNotContainsString('rote Jacke', $stored, 'Der Fragetext steht nirgends in den Tabellen.');
    }

    public function testMitFreigabeWerdenInhaltGekuerztUndArgumenteAlsJsonGespeichert(): void
    {
        $this->salesChannels->setConfig(self::LOG_MESSAGES, true, $this->salesChannelId);
        $sessionId = $this->logger->startSession($this->salesChannelId, 'widget-' . Uuid::randomHex(), null);
        $messageId = Uuid::randomHex();

        $this->logger->logMessage($sessionId, 'user', str_repeat('ä', 2500), null);
        $this->logger->logToolCall($sessionId, $messageId, 'search_products', ['query' => 'Jacke für Kinder', 'limit' => 5], 0, 120, 'empty');

        $content = $this->connection->fetchOne('SELECT content FROM ai_chat_message WHERE session_id = ?', [Uuid::fromHexToBytes($sessionId)]);
        self::assertIsString($content, 'Mit Freigabe wird der Inhalt gespeichert.');
        self::assertSame(str_repeat('ä', 2000), $content, 'Der Inhalt wird auf 2.000 Zeichen gekürzt (Zeichen, nicht Bytes).');

        $call = $this->toolCall($sessionId);
        self::assertIsString($call['arguments'], 'Mit Freigabe werden die Argumente gespeichert.');
        // assertEquals: MySQL normalises the key order of JSON columns.
        self::assertEquals(
            ['query' => 'Jacke für Kinder', 'limit' => 5],
            json_decode($call['arguments'], true, 4, \JSON_THROW_ON_ERROR),
            'Die Argumente sind als JSON lesbar (Schlüssel und Werte, Reihenfolge egal).'
        );
        self::assertSame($messageId, $call['message'], 'Die Nachrichten-ID wird übernommen.');
        self::assertSame(0, (int) $call['result_count']);
        self::assertSame('empty', $call['status']);
    }

    public function testFreigabeGiltNurFuerDenEigenenSalesChannel(): void
    {
        $this->salesChannels->setConfig(self::LOG_MESSAGES, true, $this->salesChannelId);
        $otherSalesChannelId = $this->salesChannels->create();
        $sessionId = $this->logger->startSession($otherSalesChannelId, 'widget-' . Uuid::randomHex(), null);

        $this->logger->logMessage($sessionId, 'user', 'Frage im anderen Shop', null);
        $this->logger->logToolCall($sessionId, null, 'get_product', ['id' => 'abc'], 1, 50, 'ok');

        self::assertNull(
            $this->connection->fetchOne('SELECT content FROM ai_chat_message WHERE session_id = ?', [Uuid::fromHexToBytes($sessionId)]),
            'Der andere Sales Channel speichert trotz Freigabe beim ersten keinen Inhalt.'
        );
        self::assertNull($this->toolCall($sessionId)['arguments'], 'Auch die Argumente bleiben beim anderen Sales Channel leer.');
    }

    public function testLogMessageGibtDieIdDerNachrichtFuerDenWerkzeugaufrufZurueck(): void
    {
        $sessionId = $this->logger->startSession($this->salesChannelId, 'widget-' . Uuid::randomHex(), null);

        $first = $this->logger->logMessage($sessionId, 'assistant', null, null);
        $second = $this->logger->logMessage($sessionId, 'tool', null, 'search_products');

        self::assertTrue(Uuid::isValid($first), 'logMessage gibt eine Hex-ID zurück.');
        self::assertNotSame($first, $second, 'Jede Nachricht erhält eine eigene ID.');
        self::assertSame(
            'tool',
            $this->connection->fetchOne('SELECT role FROM ai_chat_message WHERE id = ?', [Uuid::fromHexToBytes($second)]),
            'Die zurückgegebene ID ist die der angelegten Zeile in ai_chat_message.'
        );

        $this->logger->logToolCall($sessionId, $second, 'search_products', null, 2, 30, 'ok');
        self::assertSame($second, $this->toolCall($sessionId)['message'], 'Der Werkzeugaufruf verweist auf die zurückgegebene ID.');
    }

    public function testAddUsageAddiertDieToken(): void
    {
        $sessionId = $this->logger->startSession($this->salesChannelId, 'widget-' . Uuid::randomHex(), null);

        $this->logger->addUsage($sessionId, 120, 30);
        $row = $this->session($sessionId);
        self::assertSame([120, 30], [(int) $row['prompt_tokens'], (int) $row['completion_tokens']], 'Der erste Aufruf addiert zu 0.');

        $this->logger->addUsage($sessionId, 80, 12);
        $row = $this->session($sessionId);
        self::assertSame([200, 42], [(int) $row['prompt_tokens'], (int) $row['completion_tokens']], 'Ein zweiter Aufruf addiert weiter.');
    }

    public function testRecentTurnsLiefertDieLetztenZuegeMitInhaltAeltesterZuerst(): void
    {
        $this->salesChannels->setConfig(self::LOG_MESSAGES, true, $this->salesChannelId);
        $sessionId = $this->logger->startSession($this->salesChannelId, 'widget-' . Uuid::randomHex(), null);
        $otherSessionId = $this->logger->startSession($this->salesChannelId, 'widget-' . Uuid::randomHex(), null);
        $this->logger->logMessage($otherSessionId, 'user', 'Fremde Frage', null);
        for ($i = 1; $i <= 4; ++$i) {
            $this->clock->advance(1.0);
            $this->logger->logMessage($sessionId, 'user', 'Frage ' . $i, null);
            $this->clock->advance(1.0);
            $this->logger->logMessage($sessionId, 'tool', 'Werkzeug ' . $i, 'search_products');
            $this->clock->advance(1.0);
            $this->logger->logMessage($sessionId, 'assistant', 'Antwort ' . $i, null);
        }
        $this->clock->advance(1.0);
        $this->logger->logMessage($sessionId, 'user', '   ', null);

        $turns = $this->logger->recentTurns($sessionId, 6);

        self::assertSame([
            ['role' => 'user', 'text' => 'Frage 2'],
            ['role' => 'assistant', 'text' => 'Antwort 2'],
            ['role' => 'user', 'text' => 'Frage 3'],
            ['role' => 'assistant', 'text' => 'Antwort 3'],
            ['role' => 'user', 'text' => 'Frage 4'],
            ['role' => 'assistant', 'text' => 'Antwort 4'],
        ], $turns, 'Die letzten sechs Nachrichten von Kunde und Assistent mit Inhalt, älteste zuerst; keine Werkzeug- oder fremden Nachrichten.');
        self::assertSame([['role' => 'assistant', 'text' => 'Antwort 4']], $this->logger->recentTurns($sessionId, 1), 'Das Limit gilt.');
    }

    public function testRecentTurnsIstOhneGespeichertenInhaltLeer(): void
    {
        $sessionId = $this->logger->startSession($this->salesChannelId, 'widget-' . Uuid::randomHex(), null);
        $this->logger->logMessage($sessionId, 'user', 'Frage ohne Freigabe', null);
        $this->logger->logMessage($sessionId, 'assistant', 'Antwort ohne Freigabe', null);

        self::assertSame([], $this->logger->recentTurns($sessionId, 6), 'Ohne logMessages gibt es keinen Verlauf.');
    }

    /** @return array<string, mixed> */
    private function session(string $id): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT session_hash, LOWER(HEX(sales_channel_id)) AS sales_channel, locale, prompt_tokens, completion_tokens,
                    started_at, last_activity_at
             FROM ai_chat_session WHERE id = ?',
            [Uuid::fromHexToBytes($id)]
        );
        self::assertIsArray($row, 'Die Sitzungszeile existiert.');

        return $row;
    }

    /** @return array<string, mixed> */
    private function toolCall(string $sessionId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT tool, arguments, result_count, duration_ms, status, message_id, LOWER(HEX(message_id)) AS message
             FROM ai_chat_tool_call WHERE session_id = ?',
            [Uuid::fromHexToBytes($sessionId)]
        );
        self::assertIsArray($row, 'Der Werkzeugaufruf ist protokolliert.');

        return $row;
    }

    private function sessionCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ai_chat_session');
    }

    private function clearLogTables(): void
    {
        foreach (['ai_chat_tool_call', 'ai_chat_message', 'ai_chat_session'] as $table) {
            $this->connection->executeStatement('DELETE FROM `' . $table . '`');
        }
    }
}
