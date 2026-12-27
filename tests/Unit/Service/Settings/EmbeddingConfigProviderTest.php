<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Settings;

use AiChat\Service\Settings\EmbeddingConfigProvider;
use AiChat\Service\Settings\EndpointUrl;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Task 5.2 (Teil A): Der Embedding-Endpunkt folgt derselben Regel wie der Chat-Endpunkt:
 * https:// immer, http:// nur für lokale Hosts.
 */
#[CoversClass(EmbeddingConfigProvider::class)]
#[CoversClass(EndpointUrl::class)]
final class EmbeddingConfigProviderTest extends TestCase
{
    private const SHOP = '0a6e3b1ff1b54e4c9a0d0f7c2c3a1b2d';

    private RecordingSystemConfigService $config;

    protected function setUp(): void
    {
        $this->config = new RecordingSystemConfigService();
    }

    /** @return iterable<string, array{string, string}> */
    public static function acceptedUrls(): iterable
    {
        yield 'https' => ['https://llm.example.com/v1/', 'https://llm.example.com/v1'];
        yield 'http localhost' => ['http://localhost:11434/v1', 'http://localhost:11434/v1'];
        yield 'http 127.0.0.1' => ['http://127.0.0.1:8080/v1/', 'http://127.0.0.1:8080/v1'];
        yield 'http host.docker.internal' => ['http://host.docker.internal:11434/v1', 'http://host.docker.internal:11434/v1'];
        yield 'http ::1' => ['http://[::1]:11434/v1', 'http://[::1]:11434/v1'];
    }

    #[DataProvider('acceptedUrls')]
    public function testHttpsUndLokaleHttpAdressenWerdenUebernommen(string $url, string $expected): void
    {
        $this->config->setValue('AiChatPlugin.config.llmBaseUrl', $url, self::SHOP);

        $config = (new EmbeddingConfigProvider($this->config))->forSalesChannel(self::SHOP);

        self::assertSame($expected, $config->baseUrl, 'Die Adresse wird ohne Schrägstrich am Ende übernommen.');
    }

    /** @return iterable<string, array{mixed}> */
    public static function rejectedUrls(): iterable
    {
        yield 'http example.com' => ['http://example.com/v1'];
        yield 'http mit lokalem Namen als Subdomain' => ['http://localhost.example.com/v1'];
        yield 'ohne Schema' => ['example.com/v1'];
        yield 'anderes Schema' => ['ftp://localhost/v1'];
        yield 'leer' => [''];
        yield 'keine Zeichenkette' => [42];
    }

    #[DataProvider('rejectedUrls')]
    public function testNichtLokaleHttpAdresseGiltAlsNichtKonfiguriert(mixed $url): void
    {
        $this->config->setValue('AiChatPlugin.config.llmBaseUrl', $url, self::SHOP);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage(EmbeddingConfigProvider::MISSING_ENDPOINT);

        (new EmbeddingConfigProvider($this->config))->forSalesChannel(self::SHOP);
    }
}
