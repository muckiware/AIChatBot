<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Retrieval;

use AiChat\Migration\Migration1767225600AiChatTables;
use AiChat\Service\Embedding\EmbeddingClientInterface;
use AiChat\Service\Index\Chunk;
use AiChat\Service\Index\DocumentScope;
use AiChat\Service\Retrieval\ContentHitFactory;
use AiChat\Service\Retrieval\LanguageLocaleLoader;
use AiChat\Service\Retrieval\MySqlVectorStore;
use AiChat\Service\Retrieval\PluginContentRetriever;
use AiChat\Service\Retrieval\QueryEmbedder;
use AiChat\Service\Settings\ContentSearchSettingsProvider;
use AiChat\Service\Settings\EmbeddingConfigProvider;
use AiChat\Service\Tools\CmsPageLinkBuilder;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Sales channel (customer language German, storefront domain), a third language, plugin tables and
 * helpers to index chunks with vectors of a given similarity to the search question QUERY.
 * Requires KernelTestBehaviour.
 */
trait ContentIndexFixture
{
    private const DOMAIN = 'https://aichat-content.example';

    private const DIMS = 8;

    private Connection $connection;

    private SystemConfigService $systemConfig;

    private string $germanId;

    private string $englishId = Defaults::LANGUAGE_SYSTEM;

    private string $frenchId;

    private string $salesChannelId;

    private SalesChannelContext $salesChannelContext;

    private RecordingVectorStore $store;

    /** @var list<string> */
    private array $seoUrlIds = [];

    private function setUpContentIndex(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $systemConfig = self::getContainer()->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $systemConfig);
        $this->systemConfig = $systemConfig;
        (new Migration1767225600AiChatTables())->update($this->connection);

        $this->germanId = $this->languageIdOf('de-DE');
        $this->frenchId = $this->createLanguage();
        $this->salesChannelId = $this->createSalesChannel();
        $factory = self::getContainer()->get(SalesChannelContextFactory::class);
        self::assertInstanceOf(AbstractSalesChannelContextFactory::class, $factory);
        $this->salesChannelContext = $factory->create(Uuid::randomHex(), $this->salesChannelId);
        self::assertSame($this->germanId, $this->salesChannelContext->getLanguageId(), 'Kundensprache ist Deutsch.');

        $this->store = new RecordingVectorStore(new MySqlVectorStore($this->connection));
        $this->systemConfig->set('AiChatPlugin.config.llmBaseUrl', 'https://embeddings.invalid/v1', $this->salesChannelId);
        $this->systemConfig->set('AiChatPlugin.config.embeddingDimensions', self::DIMS, $this->salesChannelId);
    }

    private function tearDownContentIndex(): void
    {
        $context = Context::createDefaultContext();
        $this->connection->executeStatement(
            'DELETE c FROM ai_chat_chunk c INNER JOIN ai_chat_document d ON d.id = c.document_id WHERE d.sales_channel_id = ?',
            [Uuid::fromHexToBytes($this->salesChannelId)]
        );
        $this->connection->executeStatement('DELETE FROM ai_chat_document WHERE sales_channel_id = ?', [Uuid::fromHexToBytes($this->salesChannelId)]);
        foreach (['llmBaseUrl', 'embeddingDimensions', 'topK', 'minScore', 'fallbackLanguageIds'] as $key) {
            $this->systemConfig->set('AiChatPlugin.config.' . $key, null, $this->salesChannelId);
        }
        if ($this->seoUrlIds !== []) {
            $this->repository('seo_url.repository')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->seoUrlIds), $context);
        }
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], $context);
        $this->repository('language.repository')->delete([['id' => $this->frenchId]], $context);
    }

    private function createRetriever(EmbeddingClientInterface $client): PluginContentRetriever
    {
        $handler = self::getContainer()->get(SeoUrlPlaceholderHandlerInterface::class);
        self::assertInstanceOf(SeoUrlPlaceholderHandlerInterface::class, $handler);

        return new PluginContentRetriever(
            new QueryEmbedder($client, new EmbeddingConfigProvider($this->systemConfig)),
            $this->store,
            new ContentSearchSettingsProvider($this->systemConfig),
            new ContentHitFactory(new CmsPageLinkBuilder($handler), new LanguageLocaleLoader($this->repository('language.repository'))),
        );
    }

    /** @param list<string> $languageIds */
    private function setFallbackLanguages(array $languageIds): void
    {
        $this->systemConfig->set('AiChatPlugin.config.fallbackLanguageIds', json_encode($languageIds, \JSON_THROW_ON_ERROR), $this->salesChannelId);
    }

    /**
     * Search question: unit vector in the plane of axes 1 and 2.
     *
     * @return list<float>
     */
    private static function query(): array
    {
        return [0.0, 0.9, sqrt(0.19), 0.0, 0.0, 0.0, 0.0, 0.0];
    }

    /**
     * Unit vector whose cosine similarity to query() is $score.
     *
     * @return list<float>
     */
    private static function similar(float $score): array
    {
        $vector = array_map(static fn (float $value): float => $score * $value, self::query());
        $vector[7] = sqrt(1 - $score * $score);

        return $vector;
    }

    /**
     * Indexes a document with one chunk per score ("<title> Abschnitt <n>" / "<title> Text <n>").
     *
     * @param list<float> $scores
     *
     * @return string source key (CMS page id for cms_page)
     */
    private function addDocument(string $languageId, string $title, array $scores, string $sourceType = DocumentScope::SOURCE_CMS_PAGE, string $status = 'indexed'): string
    {
        $documentId = Uuid::randomHex();
        $sourceKey = Uuid::randomHex();
        $this->connection->executeStatement(
            'INSERT INTO ai_chat_document (id, sales_channel_id, language_id, source_type, source_key, title, url, content_hash,
                 embedding_model, embedding_dims, status, indexed_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, NULL, \'hash\', \'test-model\', ?, ?, NOW(3), NOW(3), NOW(3))',
            [Uuid::fromHexToBytes($documentId), Uuid::fromHexToBytes($this->salesChannelId), Uuid::fromHexToBytes($languageId), $sourceType, $sourceKey, $title, self::DIMS, $status]
        );

        $chunks = [];
        foreach (array_keys($scores) as $position) {
            $chunks[] = new Chunk($title . ' Text ' . $position, $title . ' Abschnitt ' . $position, $position, 5);
        }
        $this->store->replaceDocument($documentId, $chunks, array_map(self::similar(...), $scores));

        return $sourceKey;
    }

    private function addSeoUrl(string $pageId, string $seoPath): void
    {
        $id = Uuid::randomHex();
        $this->repository('seo_url.repository')->create([[
            'id' => $id,
            'salesChannelId' => $this->salesChannelId,
            'languageId' => $this->germanId,
            'foreignKey' => $pageId,
            'routeName' => CmsPageLinkBuilder::ROUTE,
            'pathInfo' => '/page/cms/' . $pageId,
            'seoPathInfo' => $seoPath,
            'isCanonical' => true,
        ]], Context::createDefaultContext());
        $this->seoUrlIds[] = $id;
    }

    private function localeCodeOf(string $languageId): string
    {
        $code = $this->connection->fetchOne(
            'SELECT locale.code FROM language INNER JOIN locale ON locale.id = language.locale_id WHERE language.id = ?',
            [Uuid::fromHexToBytes($languageId)]
        );
        self::assertIsString($code);

        return $code;
    }

    private function languageIdOf(string $localeCode): string
    {
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(language.id)) FROM language INNER JOIN locale ON locale.id = language.locale_id WHERE locale.code = ?',
            [$localeCode]
        );
        self::assertIsString($id, 'Die Testinstallation braucht die Sprache ' . $localeCode . '.');

        return $id;
    }

    private function createLanguage(): string
    {
        $localeId = $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM locale WHERE code = ?', ['fr-FR']);
        self::assertIsString($localeId, 'Die Testinstallation braucht das Gebietsschema fr-FR.');
        $id = Uuid::randomHex();
        // A root language requires a translation code; a child language of the system language does not.
        $this->repository('language.repository')->create([[
            'id' => $id,
            'name' => 'AiChat Französisch',
            'localeId' => $localeId,
            'parentId' => Defaults::LANGUAGE_SYSTEM,
        ]], Context::createDefaultContext());

        return $id;
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat content test',
            'active' => true,
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'languageId' => $this->germanId,
            'currencyId' => Defaults::CURRENCY,
            'paymentMethodId' => $this->firstId('payment_method'),
            'shippingMethodId' => $this->firstId('shipping_method'),
            'countryId' => $this->firstId('country'),
            'customerGroupId' => $this->firstId('customer_group'),
            'navigationCategoryId' => (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM category WHERE parent_id IS NULL LIMIT 1'),
            'languages' => [['id' => $this->germanId], ['id' => Defaults::LANGUAGE_SYSTEM]],
            'currencies' => [['id' => Defaults::CURRENCY]],
            'domains' => [[
                'url' => self::DOMAIN,
                'languageId' => $this->germanId,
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
