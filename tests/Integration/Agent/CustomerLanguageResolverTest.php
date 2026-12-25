<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Agent;

use AiChat\Service\Agent\CustomerLanguage;
use AiChat\Service\Agent\CustomerLanguageResolver;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Task 4.2: locale code and the name of the customer's language, translated into that language
 * (locale.name in the context language, as the storefront language switcher shows it).
 */
#[CoversClass(CustomerLanguageResolver::class)]
#[CoversClass(CustomerLanguage::class)]
final class CustomerLanguageResolverTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    private string $germanId;

    private string $englishId;

    private string $salesChannelId;

    private CustomerLanguageResolver $resolver;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;

        $this->germanId = $this->languageIdOf('de-DE');
        $this->englishId = $this->languageIdOf('en-GB');
        $this->salesChannelId = $this->createSalesChannel();
        $this->resolver = new CustomerLanguageResolver($this->repository('language.repository'));
    }

    protected function tearDown(): void
    {
        $this->repository('sales_channel.repository')->delete([['id' => $this->salesChannelId]], Context::createDefaultContext());
    }

    public function testDeutscherKontextLiefertDeDeUndDeutsch(): void
    {
        $language = $this->resolver->resolve($this->contextIn($this->germanId));

        self::assertSame('de-DE', $language->locale);
        self::assertSame('Deutsch', $language->name, 'Name der Sprache auf Deutsch.');
    }

    public function testEnglischerKontextLiefertEnGbUndEnglish(): void
    {
        $language = $this->resolver->resolve($this->contextIn($this->englishId));

        self::assertSame('en-GB', $language->locale);
        self::assertSame('English', $language->name, 'Name der Sprache auf Englisch.');
    }

    private function contextIn(string $languageId): SalesChannelContext
    {
        $factory = self::getContainer()->get(SalesChannelContextFactory::class);
        self::assertInstanceOf(AbstractSalesChannelContextFactory::class, $factory);

        $context = $factory->create(Uuid::randomHex(), $this->salesChannelId, [SalesChannelContextService::LANGUAGE_ID => $languageId]);
        self::assertSame($languageId, $context->getLanguageId(), 'Der Kontext läuft in der gewünschten Sprache.');

        return $context;
    }

    private function createSalesChannel(): string
    {
        $id = Uuid::randomHex();
        $this->repository('sales_channel.repository')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat customer language test',
            'active' => true,
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'languageId' => $this->germanId,
            'currencyId' => Defaults::CURRENCY,
            'paymentMethodId' => $this->firstId('payment_method'),
            'shippingMethodId' => $this->firstId('shipping_method'),
            'countryId' => $this->firstId('country'),
            'customerGroupId' => $this->firstId('customer_group'),
            'navigationCategoryId' => (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM category WHERE parent_id IS NULL LIMIT 1'),
            'languages' => [['id' => $this->germanId], ['id' => $this->englishId]],
            'currencies' => [['id' => Defaults::CURRENCY]],
        ]], Context::createDefaultContext());

        return $id;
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
