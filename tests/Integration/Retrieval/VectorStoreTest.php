<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Retrieval;

use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Index\Chunk;
use AiChat\Service\Retrieval\MySqlVectorStore;
use AiChat\Service\Retrieval\VectorHit;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Task 2.5: chunks and vectors are stored per document and searched by cosine
 * similarity within one sales channel and language, indexed documents only.
 */
#[CoversClass(MySqlVectorStore::class)]
final class VectorStoreTest extends TestCase
{
    use KernelTestBehaviour;

    private const TABLES = [
        'ai_chat_document',
        'ai_chat_chunk',
        'ai_chat_document_file',
        'ai_chat_session',
        'ai_chat_message',
        'ai_chat_tool_call',
        'ai_chat_index_run',
        'ai_chat_rate_limit',
    ];

    private const DIMS = 8;

    private Connection $connection;

    private MySqlVectorStore $store;

    private string $salesChannelId;

    private string $languageId;

    private string $documentA;

    private string $documentB;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->dropTables();
        (new Migration1767225600AiChatTables())->update($this->connection);

        $this->store = new MySqlVectorStore($this->connection);
        $this->salesChannelId = Uuid::randomHex();
        $this->languageId = Uuid::randomHex();

        $this->documentA = $this->insertDocument($this->salesChannelId, $this->languageId, 'indexed', 'Versand', '/versand');
        $this->documentB = $this->insertDocument($this->salesChannelId, $this->languageId, 'indexed', 'Rückgabe', null);
        $this->store->replaceDocument($this->documentA, $this->chunks('A'), [$this->unit(0), $this->unit(1), $this->unit(2)]);
        $this->store->replaceDocument($this->documentB, $this->chunks('B'), [$this->unit(3), $this->unit(4), $this->unit(5)]);
    }

    protected function tearDown(): void
    {
        $this->dropTables();
    }

    public function testSucheMitDemVektorEinesChunksLiefertGenauDiesenChunkZuerst(): void
    {
        $hits = $this->store->search($this->salesChannelId, $this->languageId, $this->unit(1), 10, 0.0);

        self::assertNotEmpty($hits, 'Die Suche muss Treffer liefern.');
        self::assertContainsOnlyInstancesOf(VectorHit::class, $hits);
        self::assertSame('A-Inhalt-1', $hits[0]->content, 'Der passende Chunk muss an erster Stelle stehen.');
        self::assertSame('A-Titel-1', $hits[0]->heading);
        self::assertSame($this->documentA, $hits[0]->documentId);
        self::assertSame(32, \strlen($hits[0]->chunkId), 'Die Chunk-ID muss als Hex geliefert werden.');
        self::assertGreaterThan(0.99, $hits[0]->score);
        self::assertSame('Versand', $hits[0]->title);
        self::assertSame('/versand', $hits[0]->url);
        self::assertCount(6, $hits, 'Alle sechs Chunks des Scopes erreichen minScore 0.');
        self::assertSame($this->languageId, $hits[0]->languageId, 'Die Sprache des Dokuments wird als Hex geliefert.');
        self::assertSame('cms_page', $hits[0]->sourceType);
        self::assertSame($this->documentA, $hits[0]->sourceKey, 'Der Quellschlüssel des Dokuments wird mitgeliefert.');

        $hitB = $this->store->search($this->salesChannelId, $this->languageId, $this->unit(4), 1, 0.5);
        self::assertCount(1, $hitB);
        self::assertSame('Rückgabe', $hitB[0]->title);
        self::assertSame('', $hitB[0]->url, 'Eine fehlende URL wird als leerer String geliefert.');
    }

    public function testTrefferSindAbsteigendSortiertUndAufLimitBegrenzt(): void
    {
        $query = [0.9, 0.5, 0.1, 0.0, 0.0, 0.0, 0.0, 0.0];

        $hits = $this->store->search($this->salesChannelId, $this->languageId, $query, 2, 0.0);

        self::assertCount(2, $hits);
        self::assertSame(['A-Inhalt-0', 'A-Inhalt-1'], [$hits[0]->content, $hits[1]->content]);
        self::assertGreaterThan($hits[1]->score, $hits[0]->score);
    }

    public function testReplaceDocumentErsetztStattZuErgaenzen(): void
    {
        $newChunks = [
            new Chunk('Neu-0', 'Neu', 0, 2),
            new Chunk('Neu-1', 'Neu', 1, 2),
            new Chunk('Neu-2', 'Neu', 2, 2),
        ];

        $this->store->replaceDocument($this->documentA, $newChunks, [$this->unit(6), $this->unit(7), $this->unit(0)]);

        self::assertSame(3, $this->chunkCount($this->documentA), 'Die Chunk-Anzahl bleibt gleich.');
        $hits = $this->store->search($this->salesChannelId, $this->languageId, $this->unit(6), 1, 0.5);
        self::assertCount(1, $hits);
        self::assertSame('Neu-0', $hits[0]->content, 'Der neue Inhalt muss auffindbar sein.');
        $contents = array_map(
            static fn (VectorHit $hit): string => $hit->content,
            $this->store->search($this->salesChannelId, $this->languageId, $this->unit(1), 10, 0.0)
        );
        self::assertNotContains('A-Inhalt-1', $contents, 'Alte Chunks dürfen nicht mehr gefunden werden.');
    }

    public function testLeereChunkListeLoeschtNur(): void
    {
        $this->store->replaceDocument($this->documentA, [], []);

        self::assertSame(0, $this->chunkCount($this->documentA));
        self::assertSame(3, $this->chunkCount($this->documentB), 'Andere Dokumente bleiben unberührt.');
    }

    public function testMinScoreUeberDemBestenScoreLiefertLeereListe(): void
    {
        $query = [0.9, 0.5, 0.1, 0.0, 0.0, 0.0, 0.0, 0.0];
        $best = $this->store->search($this->salesChannelId, $this->languageId, $query, 1, 0.0);
        self::assertCount(1, $best);

        $hits = $this->store->search($this->salesChannelId, $this->languageId, $query, 10, $best[0]->score + 0.001);

        self::assertSame([], $hits);
    }

    public function testChunksAndererSalesChannelsOderSprachenErscheinenNicht(): void
    {
        $otherChannel = $this->insertDocument(Uuid::randomHex(), $this->languageId, 'indexed', 'Fremder Kanal', '/k');
        $otherLanguage = $this->insertDocument($this->salesChannelId, Uuid::randomHex(), 'indexed', 'Fremde Sprache', '/s');
        $this->store->replaceDocument($otherChannel, [new Chunk('Kanal', '', 0, 1)], [$this->unit(7)]);
        $this->store->replaceDocument($otherLanguage, [new Chunk('Sprache', '', 0, 1)], [$this->unit(7)]);

        $hits = $this->store->search($this->salesChannelId, $this->languageId, $this->unit(7), 10, 0.0);

        $documentIds = array_unique(array_map(static fn (VectorHit $hit): string => $hit->documentId, $hits));
        sort($documentIds);
        $expected = [$this->documentA, $this->documentB];
        sort($expected);
        self::assertSame($expected, $documentIds, 'Nur Dokumente des gesuchten Scopes dürfen erscheinen.');
    }

    public function testDokumentMitStatusStaleWirdNichtGefunden(): void
    {
        $stale = $this->insertDocument($this->salesChannelId, $this->languageId, 'stale', 'Veraltet', '/alt');
        $this->store->replaceDocument($stale, [new Chunk('Veraltet', '', 0, 1)], [$this->unit(7)]);

        $hits = $this->store->search($this->salesChannelId, $this->languageId, $this->unit(7), 10, 0.5);

        self::assertSame([], $hits, 'Chunks eines veralteten Dokuments dürfen nicht erscheinen.');
    }

    public function testVektorenMitAndererLaengeWerdenUebersprungen(): void
    {
        $hits = $this->store->search($this->salesChannelId, $this->languageId, [1.0, 0.0, 0.0], 10, 0.0);

        self::assertSame([], $hits);
    }

    /** @return list<Chunk> */
    private function chunks(string $prefix): array
    {
        $chunks = [];
        for ($i = 0; $i < 3; ++$i) {
            $chunks[] = new Chunk($prefix . '-Inhalt-' . $i, $prefix . '-Titel-' . $i, $i, 3);
        }

        return $chunks;
    }

    /** @return list<float> */
    private function unit(int $axis): array
    {
        $vector = array_fill(0, self::DIMS, 0.0);
        $vector[$axis] = 1.0;

        return $vector;
    }

    private function insertDocument(string $salesChannelId, string $languageId, string $status, string $title, ?string $url): string
    {
        $id = Uuid::randomHex();
        $this->connection->executeStatement(
            'INSERT INTO ai_chat_document
                (id, sales_channel_id, language_id, source_type, source_key, title, url, content_hash,
                 embedding_model, embedding_dims, status, indexed_at, created_at, updated_at)
             VALUES (:id, :sc, :lang, \'cms_page\', :key, :title, :url, \'hash\',
                 \'test-model\', :dims, :status, NOW(3), NOW(3), NOW(3))',
            [
                'id' => hex2bin($id),
                'sc' => hex2bin($salesChannelId),
                'lang' => hex2bin($languageId),
                'key' => $id,
                'title' => $title,
                'url' => $url,
                'dims' => self::DIMS,
                'status' => $status,
            ]
        );

        return $id;
    }

    private function chunkCount(string $documentId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ai_chat_chunk WHERE document_id = ?',
            [hex2bin($documentId)]
        );
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
}
