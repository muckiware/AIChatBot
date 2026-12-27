<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Retrieval;

use AiChat\Service\Embedding\EmbeddingException;
use AiChat\Service\Index\DocumentScope;
use AiChat\Service\Retrieval\ContentHit;
use AiChat\Service\Retrieval\ContentHitFactory;
use AiChat\Service\Retrieval\LanguageLocaleLoader;
use AiChat\Service\Retrieval\MySqlVectorStore;
use AiChat\Service\Retrieval\PluginContentRetriever;
use AiChat\Service\Retrieval\QueryEmbedder;
use AiChat\Service\Tools\CmsPageLinkBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * Task 3.6: content passages from the plugin index, first in the customer language, otherwise in the
 * configured fallback languages (D7).
 */
#[CoversClass(PluginContentRetriever::class)]
#[CoversClass(QueryEmbedder::class)]
#[CoversClass(ContentHitFactory::class)]
#[CoversClass(LanguageLocaleLoader::class)]
#[CoversClass(MySqlVectorStore::class)]
#[CoversClass(CmsPageLinkBuilder::class)]
final class ContentRetrieverTest extends TestCase
{
    use ContentIndexFixture;
    use KernelTestBehaviour;

    private QueryVectorEmbeddingClient $client;

    private PluginContentRetriever $retriever;

    protected function setUp(): void
    {
        $this->setUpContentIndex();
        $this->client = new QueryVectorEmbeddingClient(self::query());
        $this->retriever = $this->createRetriever($this->client);
    }

    protected function tearDown(): void
    {
        $this->tearDownContentIndex();
    }

    public function testOhneDeutschenTrefferKommtDerEnglischeAlsAusweich(): void
    {
        $this->addDocument($this->germanId, 'Versand', [0.0]);
        $this->addDocument($this->englishId, 'Shipping', [0.9]);
        $this->setFallbackLanguages([$this->englishId]);

        $hits = $this->retriever->retrieve('Wie lange dauert der Versand?', $this->salesChannelContext, 5, 0.5);

        self::assertCount(1, $hits, 'Nur der englische Abschnitt erreicht die Schwelle.');
        self::assertSame('Shipping', $hits[0]->title);
        self::assertSame('Shipping Abschnitt 0', $hits[0]->heading);
        self::assertSame('Shipping Text 0', $hits[0]->text);
        self::assertTrue($hits[0]->fallback, 'Treffer aus einer Ausweichsprache sind markiert.');
        self::assertSame($this->englishId, $hits[0]->languageId);
        self::assertSame($this->localeCodeOf($this->englishId), $hits[0]->language, 'Gebietsschema der Sprache des Dokuments.');
        self::assertSame('en-GB', $hits[0]->language);
        self::assertEqualsWithDelta(0.9, $hits[0]->score, 0.001, 'Der Score der Ausweichsprache wird nicht herabgesetzt.');
        self::assertSame(1, $this->client->calls, 'Die Frage wird genau einmal eingebettet.');
        self::assertSame([1], $this->client->textCounts, 'Eine Anfrage mit genau einem Text.');
    }

    public function testGuterDeutscherTrefferOhneAusweichsuche(): void
    {
        $this->addDocument($this->germanId, 'Versand', [0.8]);
        $this->addDocument($this->englishId, 'Shipping', [0.95]);
        $this->setFallbackLanguages([$this->englishId]);

        $hits = $this->retriever->retrieve('Versand', $this->salesChannelContext, 5, 0.5);

        self::assertSame(['Versand'], array_map(static fn (ContentHit $hit): string => $hit->title, $hits));
        self::assertFalse($hits[0]->fallback);
        self::assertSame('de-DE', $hits[0]->language);
        self::assertSame([$this->germanId], $this->store->searchedLanguageIds, 'Mit Treffer in der Kundensprache wird keine Ausweichsprache durchsucht.');
    }

    public function testTrefferUnterMinScoreGeltenNichtUndOhneTrefferIstDieListeLeer(): void
    {
        $this->addDocument($this->germanId, 'Versand', [0.49]);
        $this->addDocument($this->englishId, 'Shipping', [0.3]);
        $this->setFallbackLanguages([$this->englishId]);

        self::assertSame([], $this->retriever->retrieve('Versand', $this->salesChannelContext, 5, 0.5));
        self::assertSame([$this->germanId, $this->englishId], $this->store->searchedLanguageIds, 'Erst Kundensprache, dann Ausweichsprache.');
    }

    public function testHoechstensTopKSortiertNachScore(): void
    {
        $this->addDocument($this->germanId, 'Versand', [0.6, 0.9, 0.7]);

        $hits = $this->retriever->retrieve('Versand', $this->salesChannelContext, 2, 0.5);

        self::assertSame(['Versand Abschnitt 1', 'Versand Abschnitt 2'], array_map(static fn (ContentHit $hit): string => $hit->heading, $hits));
        self::assertGreaterThan($hits[1]->score, $hits[0]->score);
    }

    public function testZweiAusweichsprachenErgebenEineGemeinsamSortierteListe(): void
    {
        $this->addDocument($this->germanId, 'Versand', [0.2]);
        $this->addDocument($this->englishId, 'Shipping', [0.6, 0.95]);
        $this->addDocument($this->frenchId, 'Livraison', [0.8]);
        $this->setFallbackLanguages([$this->englishId, $this->frenchId]);

        $hits = $this->retriever->retrieve('Versand', $this->salesChannelContext, 2, 0.5);

        self::assertSame(
            [['Shipping Abschnitt 1', 'en-GB', true], ['Livraison Abschnitt 0', 'fr-FR', true]],
            array_map(static fn (ContentHit $hit): array => [$hit->heading, $hit->language, $hit->fallback], $hits),
            'Treffer beider Ausweichsprachen nach Score sortiert, höchstens topK.'
        );
    }

    public function testKundenspracheInDerAusweichlisteWirdUebersprungen(): void
    {
        $this->addDocument($this->germanId, 'Versand', [0.2]);
        $this->addDocument($this->englishId, 'Shipping', [0.9]);
        $this->setFallbackLanguages([$this->germanId, $this->englishId]);

        $hits = $this->retriever->retrieve('Versand', $this->salesChannelContext, 5, 0.5);

        self::assertSame(['Shipping'], array_map(static fn (ContentHit $hit): string => $hit->title, $hits));
        self::assertSame([$this->germanId, $this->englishId], $this->store->searchedLanguageIds, 'Deutsch wird nur einmal (als Kundensprache) durchsucht.');
    }

    public function testOhneKonfigurierteAusweichsprachenGiltDieSystemsprache(): void
    {
        $this->addDocument($this->englishId, 'Shipping', [0.9]);

        $hits = $this->retriever->retrieve('Versand', $this->salesChannelContext, 5, 0.5);

        self::assertSame(['Shipping'], array_map(static fn (ContentHit $hit): string => $hit->title, $hits));
        self::assertTrue($hits[0]->fallback);
    }

    public function testLinksAusSeoUrlFallbackPfadUndLeerBeiHochgeladenenDokumenten(): void
    {
        $withSeo = $this->addDocument($this->germanId, 'Versand', [0.9]);
        $withoutSeo = $this->addDocument($this->germanId, 'Rückgabe', [0.8]);
        $this->addDocument($this->germanId, 'Handbuch', [0.7], DocumentScope::SOURCE_UPLOAD);
        $this->addSeoUrl($withSeo, 'versand-und-lieferung');

        $urls = [];
        foreach ($this->retriever->retrieve('Versand', $this->salesChannelContext, 5, 0.5) as $hit) {
            $urls[$hit->title] = $hit->url;
        }

        self::assertSame([
            'Versand' => self::DOMAIN . '/versand-und-lieferung',
            'Rückgabe' => self::DOMAIN . '/page/cms/' . $withoutSeo,
            'Handbuch' => '',
        ], $urls, 'SEO-URL, sonst Pfad der CMS-Seite, bei hochgeladenen Dokumenten leer.');
    }

    public function testDokumenteMitStatusStaleOderPendingWerdenNichtGefunden(): void
    {
        $this->addDocument($this->germanId, 'Veraltet', [0.99], DocumentScope::SOURCE_CMS_PAGE, 'stale');
        $this->addDocument($this->germanId, 'Wartend', [0.99], DocumentScope::SOURCE_CMS_PAGE, 'pending');
        $this->addDocument($this->englishId, 'Stale', [0.99], DocumentScope::SOURCE_CMS_PAGE, 'stale');

        self::assertSame([], $this->retriever->retrieve('Versand', $this->salesChannelContext, 5, 0.0));
    }

    public function testFragevektorMitFalscherLaengeIstEinFehler(): void
    {
        $this->addDocument($this->germanId, 'Versand', [0.9]);
        $retriever = $this->createRetriever(new QueryVectorEmbeddingClient([1.0, 0.0, 0.0]));

        $this->expectException(EmbeddingException::class);

        $retriever->retrieve('Versand', $this->salesChannelContext, 5, 0.0);
    }

    public function testKeinVektorIstEinFehler(): void
    {
        $retriever = $this->createRetriever(new QueryVectorEmbeddingClient([]));

        $this->expectException(EmbeddingException::class);

        $retriever->retrieve('Versand', $this->salesChannelContext, 5, 0.0);
    }

    public function testOhneEndpunktIstEsEinFehler(): void
    {
        $this->systemConfig->set('AiChatPlugin.config.llmBaseUrl', null, $this->salesChannelId);

        $this->expectException(\DomainException::class);

        $this->retriever->retrieve('Versand', $this->salesChannelContext, 5, 0.0);
    }
}
