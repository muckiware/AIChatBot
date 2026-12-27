<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\Logging;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Creates real sales channels (system_config rows need one) and removes them together with the
 * AiChat settings the test has set.
 */
final class SalesChannelFixture
{
    /** @var list<string> */
    private array $salesChannelIds = [];

    /** @var list<array{string, string}> config key and sales channel id */
    private array $configKeys = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityRepository $salesChannelRepository,
        private readonly SystemConfigService $systemConfig,
    ) {
    }

    public function create(): string
    {
        $id = Uuid::randomHex();
        $this->salesChannelRepository->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'AiChat logging test',
            'active' => true,
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'currencyId' => Defaults::CURRENCY,
            'paymentMethodId' => $this->firstId('payment_method'),
            'shippingMethodId' => $this->firstId('shipping_method'),
            'countryId' => $this->firstId('country'),
            'customerGroupId' => $this->firstId('customer_group'),
            'navigationCategoryId' => (string) $this->connection->fetchOne(
                'SELECT LOWER(HEX(id)) FROM category WHERE parent_id IS NULL LIMIT 1'
            ),
            'languages' => [['id' => Defaults::LANGUAGE_SYSTEM]],
            'currencies' => [['id' => Defaults::CURRENCY]],
        ]], Context::createDefaultContext());
        $this->salesChannelIds[] = $id;

        return $id;
    }

    public function setConfig(string $key, mixed $value, string $salesChannelId): void
    {
        $this->systemConfig->set($key, $value, $salesChannelId);
        $this->configKeys[] = [$key, $salesChannelId];
    }

    public function cleanUp(): void
    {
        foreach ($this->configKeys as [$key, $salesChannelId]) {
            $this->systemConfig->set($key, null, $salesChannelId);
        }
        if ($this->salesChannelIds !== []) {
            $this->salesChannelRepository->delete(
                array_map(static fn (string $id): array => ['id' => $id], $this->salesChannelIds),
                Context::createDefaultContext()
            );
        }
        $this->configKeys = [];
        $this->salesChannelIds = [];
    }

    private function firstId(string $table): string
    {
        return (string) $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM `' . $table . '` LIMIT 1');
    }
}
