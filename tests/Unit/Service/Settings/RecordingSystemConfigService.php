<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Settings;

use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * In-memory system configuration without kernel: values per sales channel, no inheritance from the
 * global value. Records every get() call with its key and sales channel id.
 */
final class RecordingSystemConfigService extends SystemConfigService
{
    /** @var list<array{string, ?string}> */
    public array $calls = [];

    /** @var array<string, array<string, mixed>> values per sales channel id */
    private array $values = [];

    public function __construct()
    {
    }

    public function setValue(string $key, mixed $value, string $salesChannelId): void
    {
        $this->values[$salesChannelId][$key] = $value;
    }

    /**
     * @return array<mixed>|bool|float|int|string|null
     */
    public function get(string $key, ?string $salesChannelId = null)
    {
        $this->calls[] = [$key, $salesChannelId];
        $value = $this->values[$salesChannelId ?? ''][$key] ?? null;

        return \is_array($value) || \is_bool($value) || \is_float($value) || \is_int($value) || \is_string($value) ? $value : null;
    }
}
