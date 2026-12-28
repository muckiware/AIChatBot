<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Tools;

use AiChat\Service\Retrieval\ContentHit;
use AiChat\Service\Retrieval\ContentRetrieverInterface;
use AiChat\Service\Settings\ContentSearchSettings;
use AiChat\Service\Settings\ContentSearchSettingsProvider;
use AiChat\Service\Tools\SearchContentTool;
use AiChat\Tests\Integration\Retrieval\ContentIndexFixture;
use AiChat\Tests\Integration\Retrieval\QueryVectorEmbeddingClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * Task 3.6: search_content returns the best content passages for a customer question with the settings
 * of the sales channel (topK, minScore, fallbackLanguageIds).
 */
#[CoversClass(SearchContentTool::class)]
#[CoversClass(ContentHit::class)]
#[CoversClass(ContentSearchSettings::class)]
#[CoversClass(ContentSearchSettingsProvider::class)]
final class SearchContentToolTest extends TestCase
{
    use ContentIndexFixture;
    use KernelTestBehaviour;

    private RecordingLogger $logger;

    private SearchContentTool $tool;

    protected function setUp(): void
    {
        $this->setUpContentIndex();
        $this->logger = new RecordingLogger();
        $this->tool = $this->createTool($this->createRetriever(new QueryVectorEmbeddingClient(self::query())));
    }

    protected function tearDown(): void
    {
        $this->tearDownContentIndex();
    }

    public function testErgebnisformMitGerundetemScore(): void
    {
        $pageId = $this->addDocument($this->germanId, 'Versand', [0.8765]);

        $result = $this->tool->execute(['query' => 'Wie lange dauert der Versand?'], $this->salesChannelContext);

        self::assertNull($result->error);
        self::assertFalse($result->isEmpty);
        self::assertSame([
            'total' => 1,
            'items' => [[
                'title' => 'Versand',
                'url' => self::DOMAIN . '/page/cms/' . $pageId,
                'heading' => 'Versand Abschnitt 0',
                'text' => 'Versand Text 0',
                'languageId' => $this->germanId,
                'language' => 'de-DE',
                'score' => 0.88,
                'fallback' => false,
            ]],
            'isEmpty' => false,
        ], $result->data, 'Daten für das Modell; Score auf zwei Nachkommastellen gerundet.');
    }

    public function testOhneDokumenteIstDasErgebnisLeer(): void
    {
        $result = $this->tool->execute(['query' => 'Versand'], $this->salesChannelContext);

        self::assertNull($result->error);
        self::assertTrue($result->isEmpty);
        self::assertSame(['total' => 0, 'items' => [], 'isEmpty' => true], $result->data);
    }

    public function testTopKUndMinScoreAusDerKonfiguration(): void
    {
        $this->addDocument($this->germanId, 'Versand', [0.95, 0.85, 0.7]);
        $this->systemConfig->set(ContentSearchSettingsProvider::TOP_K_KEY, 1, $this->salesChannelId);

        self::assertSame(['Versand Abschnitt 0'], $this->headings(), 'topK 1 liefert nur den besten Abschnitt.');

        $this->systemConfig->set(ContentSearchSettingsProvider::TOP_K_KEY, 10, $this->salesChannelId);
        $this->systemConfig->set(ContentSearchSettingsProvider::MIN_SCORE_KEY, 0.8, $this->salesChannelId);

        self::assertSame(['Versand Abschnitt 0', 'Versand Abschnitt 1'], $this->headings(), 'minScore 0,8 schließt den Abschnitt mit 0,7 aus.');
    }

    public function testAusweichsprachenAusDerKonfiguration(): void
    {
        $this->addDocument($this->englishId, 'Shipping', [0.9]);
        $this->addDocument($this->frenchId, 'Livraison', [0.8]);
        $this->setFallbackLanguages([$this->frenchId]);

        $items = $this->items();

        self::assertSame([['Livraison', 'fr-FR', true]], array_map(static fn (array $item): array => [$item['title'], $item['language'], $item['fallback']], $items), 'Nur die konfigurierte Ausweichsprache, nicht die Systemsprache.');
    }

    public function testUnzulaessigeWerteFallenAufDenStandard(): void
    {
        $this->addDocument($this->germanId, 'Versand', [0.95, 0.9, 0.85, 0.8, 0.75, 0.7, 0.55, 0.45]);
        $this->systemConfig->set(ContentSearchSettingsProvider::TOP_K_KEY, 0, $this->salesChannelId);
        $this->systemConfig->set(ContentSearchSettingsProvider::MIN_SCORE_KEY, 3, $this->salesChannelId);

        $items = $this->items();

        self::assertCount(ContentSearchSettings::DEFAULT_TOP_K, $items, 'topK 0 ist unzulässig: Standard 5.');

        $this->systemConfig->set(ContentSearchSettingsProvider::TOP_K_KEY, 20, $this->salesChannelId);
        $scores = array_column($this->items(), 'score');

        self::assertCount(7, $scores, 'minScore 3 ist unzulässig: Standard 0,5 schließt nur 0,45 aus.');
        foreach ($scores as $score) {
            self::assertGreaterThanOrEqual(0.5, $score);
        }
    }

    public function testUngueltigeArgumenteRufenDenRetrieverNichtAuf(): void
    {
        $retriever = $this->createMock(ContentRetrieverInterface::class);
        $retriever->expects(self::never())->method('retrieve');

        $result = $this->createTool($retriever)->execute(['query' => 5], $this->salesChannelContext);

        self::assertSame('Argument "query" must be of type string.', $result->error);
        self::assertSame([], $result->data);
    }

    public function testLeereOderNurLeerraumFrageRuftDenRetrieverNichtAuf(): void
    {
        $retriever = $this->createMock(ContentRetrieverInterface::class);
        $retriever->expects(self::never())->method('retrieve');
        $tool = $this->createTool($retriever);

        foreach (['', '   ', "\t\n "] as $query) {
            $result = $tool->execute(['query' => $query], $this->salesChannelContext);

            self::assertSame('Argument "query" must be at least 1 characters long.', $result->error, 'Leere Frage wird vor dem Endpunkt abgewiesen.');
            self::assertSame([], $result->data);
        }
        self::assertSame([], $this->logger->records, 'Eine abgewiesene Frage ist kein Fehler fürs Log.');
    }

    public function testFehlerImRetrieverWirdZuAllgemeinerMeldungUndLogtNurDieKlasse(): void
    {
        $retriever = $this->createStub(ContentRetrieverInterface::class);
        $retriever->method('retrieve')->willThrowException(new \RuntimeException('Fehler bei Frage Versand nach Wien'));

        $result = $this->createTool($retriever)->execute(['query' => 'Versand nach Wien'], $this->salesChannelContext);

        self::assertSame('Content search failed', $result->error);
        self::assertSame([], $result->data);
        self::assertSame(
            [['level' => LogLevel::ERROR, 'message' => 'AiChat search_content failed', 'context' => ['exception' => \RuntimeException::class]]],
            $this->logger->records,
            'Ins Log kommt nur die Exception-Klasse, kein Fragetext.'
        );
    }

    public function testFehlenderEndpunktIstEinFehlerDesWerkzeugs(): void
    {
        $this->addDocument($this->germanId, 'Versand', [0.9]);
        $this->systemConfig->set('AiChatPlugin.config.llmBaseUrl', null, $this->salesChannelId);

        $result = $this->tool->execute(['query' => 'Versand'], $this->salesChannelContext);

        self::assertSame('Content search failed', $result->error, 'Kein leerer Treffer, sondern ein Fehler.');
        self::assertSame([['level' => LogLevel::ERROR, 'message' => 'AiChat search_content failed', 'context' => ['exception' => \DomainException::class]]], $this->logger->records);
    }

    public function testSchemaUndNameFuerDasModell(): void
    {
        self::assertSame('search_content', $this->tool->name());
        self::assertStringContainsString('fallback', $this->tool->description());
        $parameters = $this->tool->parameters();
        self::assertSame('object', $parameters['type']);
        self::assertSame(['query'], $parameters['required']);
        $properties = (array) $parameters['properties'];
        self::assertSame(['query'], array_keys($properties));
        self::assertIsArray($properties['query']);
        self::assertSame('string', $properties['query']['type']);
        self::assertSame(1, $properties['query']['minLength']);
        self::assertIsString($properties['query']['description']);
        self::assertStringContainsString('word for word', $properties['query']['description'], 'Die ganze Frage findet mehr Abschnitte als Stichwörter (Task 3.7).');
    }

    private function createTool(ContentRetrieverInterface $retriever): SearchContentTool
    {
        return new SearchContentTool($retriever, new ContentSearchSettingsProvider($this->systemConfig), $this->logger);
    }

    /**
     * @return list<array{title: string, url: string, heading: string, text: string, languageId: string, language: string, score: float, fallback: bool}>
     */
    private function items(): array
    {
        $result = $this->tool->execute(['query' => 'Versand'], $this->salesChannelContext);
        self::assertNull($result->error, 'Die Inhaltssuche darf keinen Fehler liefern.');

        /** @var array{total: int, items: list<array{title: string, url: string, heading: string, text: string, languageId: string, language: string, score: float, fallback: bool}>, isEmpty: bool} $data */
        $data = $result->data;
        self::assertSame(\count($data['items']), $data['total']);

        return $data['items'];
    }

    /** @return list<string> */
    private function headings(): array
    {
        return array_column($this->items(), 'heading');
    }
}
