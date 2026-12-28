<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Command;

use AiChat\Command\EvalCommand;
use AiChat\Command\EvalOptions;
use AiChat\Command\EvalRun;
use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Evaluation\CountingLlmClient;
use AiChat\Service\Evaluation\EvalEnvironment;
use AiChat\Service\Evaluation\EvalEnvironmentFactory;
use AiChat\Service\Evaluation\EvalReport;
use AiChat\Service\Evaluation\EvalSessionCleaner;
use AiChat\Service\Evaluation\EvalTurnRunner;
use AiChat\Service\Evaluation\ExpectationResolver;
use AiChat\Service\Llm\LlmClientInterface;
use AiChat\Service\Llm\LlmException;
use AiChat\Store\ChatTurnRunner;
use AiChat\Store\SseEventSink;
use AiChat\Tests\Integration\Store\QueueLlmClient;
use AiChat\Tests\Unit\Service\Agent\ScriptedStep;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Task 3.7: ai-chat:eval:run sends every question through the agent of the route (scripted chat model),
 * scores the answers, writes the protocol as JSON, ends with exit code 1 below the target value and
 * removes the sessions of the run from the chat log.
 */
#[CoversClass(EvalCommand::class)]
#[CoversClass(EvalOptions::class)]
#[CoversClass(EvalRun::class)]
#[CoversClass(EvalTurnRunner::class)]
#[CoversClass(EvalEnvironmentFactory::class)]
#[CoversClass(EvalEnvironment::class)]
#[CoversClass(EvalSessionCleaner::class)]
#[CoversClass(ExpectationResolver::class)]
#[CoversClass(EvalReport::class)]
#[CoversClass(CountingLlmClient::class)]
#[CoversClass(ChatTurnRunner::class)]
#[CoversClass(SseEventSink::class)]
final class EvalCommandTest extends TestCase
{
    use KernelTestBehaviour;

    private const PREFIX = 'AiChatPlugin.config.';

    private const PRODUCT_NUMBER = 'AICHAT-EVAL-001';

    private static QueueLlmClient $llm;

    private Connection $connection;

    private SystemConfigService $systemConfig;

    private Filesystem $filesystem;

    private string $workDir;

    private string $salesChannelId;

    private string $productId;

    public static function setUpBeforeClass(): void
    {
        // Fresh kernel, so the fake can replace the chat model before the command is built.
        KernelLifecycleManager::bootKernel();
        self::$llm = new QueueLlmClient();
        self::getContainer()->set(LlmClientInterface::class, self::$llm);
    }

    public static function tearDownAfterClass(): void
    {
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
        self::$llm->script([]);
        $this->salesChannelId = $this->createSalesChannel();
        $this->productId = $this->createProduct();
        foreach (['llmBaseUrl' => 'https://llm.example.com/v1', 'llmApiKey' => 'sk-eval-test', 'llmModel' => 'eval-model'] as $field => $value) {
            $this->systemConfig->set(self::PREFIX . $field, $value, $this->salesChannelId);
        }

        $this->filesystem = new Filesystem();
        $this->workDir = sys_get_temp_dir() . '/aichat-eval-' . Uuid::randomHex();
        $this->filesystem->mkdir($this->workDir);
    }

    protected function tearDown(): void
    {
        $context = Context::createDefaultContext();
        $this->repository('product.repository')->delete([['id' => $this->productId]], $context);
        foreach (['llmBaseUrl', 'llmApiKey', 'llmModel'] as $field) {
            $this->systemConfig->set(self::PREFIX . $field, null, $this->salesChannelId);
        }
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], $context);
        $this->filesystem->remove($this->workDir);
    }

    public function testBelegteUndVerneinteFrageBestehenUndDieSitzungenWerdenEntfernt(): void
    {
        self::$llm->script([
            ScriptedStep::toolCall('call-1', 'search_products', '{}'),
            ScriptedStep::text('Diese ', 'Karte passt.'),
            ScriptedStep::text('Das weiß ich leider nicht.'),
        ]);
        $sessionsBefore = $this->sessionCount();

        [$exitCode, $display, $result] = $this->runEval([
            $this->question('p01', 'product', 'Habt ihr einen Testgrill?', [self::PRODUCT_NUMBER]),
            $this->question('u01', 'unanswerable', 'Wie wird das Wetter?', 'refusal'),
        ]);

        self::assertSame(Command::SUCCESS, $exitCode, 'Zielwert 100 %: Exit-Code 0. Ausgabe: ' . $display);
        self::assertSame('eval-model', $result['model'], 'Das Modell steht im Kopf des Ergebnisses.');
        self::assertSame(1.0, $result['metrics']['all']['targetRate']);
        self::assertTrue($result['targetReached']);
        [$product, $refusal] = $result['results'];
        self::assertSame(['p01', 'de', 'product'], [$product['id'], $product['lang'], $product['type']]);
        self::assertSame(['search_products'], $product['toolCalls']);
        self::assertSame(2, $product['modelCalls'], 'Werkzeugaufruf und Antwort: zwei Modellaufrufe.');
        self::assertSame([self::PRODUCT_NUMBER], $product['products'], 'Produktnummern aus dem products-Ereignis.');
        self::assertSame('Diese Karte passt.', $product['text']);
        self::assertSame('ok', $product['status']);
        self::assertTrue($product['passed']);
        self::assertIsFloat($product['firstTextSeconds']);
        self::assertSame(1, $refusal['modelCalls']);
        self::assertTrue($refusal['passed'], 'Text ohne Karten und Quellen ist korrekt verneint.');
        self::assertFalse($refusal['retried']);

        self::assertSame($sessionsBefore, $this->sessionCount(), 'Die Sitzungen des Laufs sind aus dem Chat-Log entfernt.');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ai_chat_tool_call WHERE session_id NOT IN (SELECT id FROM ai_chat_session)'), 'Keine verwaisten Werkzeugaufrufe.');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ai_chat_message WHERE session_id NOT IN (SELECT id FROM ai_chat_session)'), 'Keine verwaisten Nachrichten.');
        self::assertStringNotContainsString('Testgrill', $display, 'Die Frage erscheint nicht im Terminal.');
        self::assertStringNotContainsString('Karte passt', $display, 'Die Antwort erscheint nicht im Terminal.');
        self::assertStringContainsString('Zielwert', $display, 'Die Kennzahlen stehen als Tabelle im Terminal.');
    }

    public function testUnterNeunzigProzentEndetMitExitCodeEinsUndNenntDenGrund(): void
    {
        self::$llm->script([ScriptedStep::text('Welche Art von Grill suchen Sie?')]);

        [$exitCode, $display, $result] = $this->runEval([$this->question('p01', 'product', 'Ich suche einen Grill', [self::PRODUCT_NUMBER])]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertFalse($result['results'][0]['passed']);
        self::assertSame('no product cards', $result['results'][0]['reason']);
        self::assertStringContainsString('no product cards', $display, 'Nicht bestandene Fragen stehen mit Grund in der Liste.');
        self::assertStringContainsString('p01/de', $display);
    }

    public function testMinutengrenzeDesEndpunktsWiederholtDieFrageEinmal(): void
    {
        self::$llm->script([
            new LlmException('LLM request failed with HTTP 429', 429),
            ScriptedStep::text('Das weiß ich nicht.'),
        ]);

        [$exitCode, , $result] = $this->runEval([$this->question('u01', 'unanswerable', 'Wie wird das Wetter?', 'refusal')]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertTrue($result['results'][0]['retried'], 'Die Wiederholung steht im Protokoll.');
        self::assertTrue($result['results'][0]['passed']);
        self::assertSame(2, self::$llm->callCount());
    }

    public function testUnbekannteErwartungBrichtVorDemErstenModellaufrufAb(): void
    {
        [$exitCode, $display] = $this->runEval([$this->question('p01', 'product', 'Frage', ['GIBT-ES-NICHT'])], expectFile: false);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('product GIBT-ES-NICHT', $display);
        self::assertSame(0, self::$llm->callCount(), 'Ohne auflösbare Erwartung kein Modellaufruf.');
    }

    /**
     * @param list<array<string, mixed>> $questions
     *
     * @return array{int, string, array<string, mixed>}
     */
    private function runEval(array $questions, bool $expectFile = true): array
    {
        $file = $this->workDir . '/questions.json';
        $out = $this->workDir . '/result.json';
        file_put_contents($file, json_encode(['shop' => 'Test', 'model' => '', 'questions' => $questions], \JSON_THROW_ON_ERROR));
        $command = self::getContainer()->get(EvalCommand::class);
        self::assertInstanceOf(EvalCommand::class, $command);

        $tester = new CommandTester($command);
        $exitCode = $tester->execute(['file' => $file, '--sales-channel' => $this->salesChannelId, '--pause' => '0', '--out' => $out]);
        if (!$expectFile) {
            self::assertFileDoesNotExist($out);

            return [$exitCode, $tester->getDisplay(), []];
        }
        $result = json_decode((string) file_get_contents($out), true, 32, \JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        /** @var array<string, mixed> $result */
        return [$exitCode, $tester->getDisplay(), $result];
    }

    /**
     * @param list<string>|string $expect
     *
     * @return array<string, mixed>
     */
    private function question(string $id, string $type, string $q, array|string $expect): array
    {
        return ['id' => $id, 'lang' => 'de', 'type' => $type, 'q' => $q, 'expect' => $expect];
    }

    private function sessionCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ai_chat_session');
    }

    private function createProduct(): string
    {
        $id = Uuid::randomHex();
        $this->repository('product.repository')->create([[
            'id' => $id,
            'productNumber' => self::PRODUCT_NUMBER,
            'stock' => 10,
            'active' => true,
            'name' => 'Testgrill',
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 19.99, 'net' => 16.8, 'linked' => false]],
            'taxId' => $this->firstId('tax'),
            'visibilities' => [['salesChannelId' => $this->salesChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ]], Context::createDefaultContext());

        return $id;
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat eval test',
            'active' => true,
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'currencyId' => Defaults::CURRENCY,
            'paymentMethodId' => $this->firstId('payment_method'),
            'shippingMethodId' => $this->firstId('shipping_method'),
            'countryId' => $this->firstId('country'),
            'customerGroupId' => $this->firstId('customer_group'),
            'navigationCategoryId' => (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM category WHERE parent_id IS NULL LIMIT 1'),
            'languages' => [['id' => Defaults::LANGUAGE_SYSTEM]],
            'currencies' => [['id' => Defaults::CURRENCY]],
            'countries' => [['id' => $this->firstId('country')]],
            'paymentMethods' => [['id' => $this->firstId('payment_method')]],
            'shippingMethods' => [['id' => $this->firstId('shipping_method')]],
            'domains' => [[
                'url' => 'https://aichat-eval.example',
                'languageId' => Defaults::LANGUAGE_SYSTEM,
                'currencyId' => Defaults::CURRENCY,
                'snippetSetId' => $this->firstId('snippet_set'),
            ]],
        ]], Context::createDefaultContext());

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
