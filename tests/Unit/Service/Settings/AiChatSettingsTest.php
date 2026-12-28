<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Settings;

use AiChat\Service\Settings\AddressForm;
use AiChat\Service\Settings\AiChatSettings;
use AiChat\Service\Settings\AiChatSettingsProvider;
use AiChat\Service\Settings\ContactUrl;
use AiChat\Service\Settings\EndpointUrl;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(AddressForm::class)]
#[CoversClass(AiChatSettings::class)]
#[CoversClass(AiChatSettingsProvider::class)]
#[CoversClass(EndpointUrl::class)]
#[CoversClass(ContactUrl::class)]
final class AiChatSettingsTest extends TestCase
{
    private const PREFIX = 'AiChatPlugin.config.';

    private const SHOP_A = '0a6e3b1ff1b54e4c9a0d0f7c2c3a1b2d';

    private const SHOP_B = '98432def39fc4624b33213a56b8c944d';

    private const API_KEY = ' sk-test-Geheim/42 ';

    private RecordingSystemConfigService $config;

    protected function setUp(): void
    {
        $this->config = new RecordingSystemConfigService();
    }

    public function testOhneWerteGeltenDieStandards(): void
    {
        $settings = $this->settings(self::SHOP_A);

        self::assertFalse($settings->enabled, 'Nach der Installation ist der Bot aus.');
        self::assertSame('', $settings->llmBaseUrl, 'Ohne Endpunkt ist der Bot nicht konfiguriert.');
        self::assertFalse($settings->isConfigured(), 'Ohne Endpunkt meldet isConfigured() falsch.');
        self::assertSame('', $settings->llmApiKey());
        self::assertSame('', $settings->llmModel);
        self::assertSame(0.2, $settings->temperature);
        self::assertSame(6, $settings->maxSteps);
        self::assertSame(30, $settings->timeBudgetSeconds);
        self::assertSame(200000, $settings->dailyTokenBudget);
        self::assertSame('', $settings->systemPrompt, 'Ohne eigenen Prompt bleibt der Text leer (der eingebaute gilt).');
        self::assertFalse($settings->consentRequired);
        self::assertFalse($settings->dropDataOnUninstall);
        self::assertSame(AddressForm::Sie, $settings->addressForm, 'Ohne Einstellung siezt der Bot.');
        self::assertSame('', $settings->contactUrl, 'Ohne Angabe gibt es keinen Kontaktweg.');
        self::assertSame(10, $settings->rateLimitPerMinute, 'Standard: 10 Anfragen je Minute und Sales Channel.');
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function contactUrls(): iterable
    {
        yield 'Kontaktseite https' => ['https://shop.example/kontakt', 'https://shop.example/kontakt'];
        yield 'http mit Leerraum' => ['  http://shop.example/kontakt ', 'http://shop.example/kontakt'];
        yield 'mailto' => ['mailto:service@shop.example', 'mailto:service@shop.example'];
        yield 'MAILTO groß' => ['MAILTO:service@shop.example', 'MAILTO:service@shop.example'];
        yield 'nur E-Mail ohne mailto' => ['service@shop.example', ''];
        yield 'javascript' => ['javascript:alert(1)', ''];
        yield 'https ohne Host' => ['https://', ''];
        yield 'mailto ohne Adresse' => ['mailto:', ''];
        yield 'leer' => ['', ''];
        yield 'keine Zeichenkette' => [42, ''];
    }

    #[DataProvider('contactUrls')]
    public function testKontaktwegNurAlsWebadresseOderMailto(mixed $value, string $expected): void
    {
        $this->set('contactUrl', $value, self::SHOP_A);

        self::assertSame($expected, $this->settings(self::SHOP_A)->contactUrl);
    }

    /** @return iterable<string, array{mixed, int}> */
    public static function rateLimits(): iterable
    {
        yield 'Standard' => [null, 10];
        yield '0 schaltet ab' => [0, 0];
        yield '30' => [30, 30];
        yield 'als Text' => ['12', 12];
        yield 'negativ' => [-1, 10];
        yield 'Bruch' => [2.5, 10];
        yield 'Text' => ['viele', 10];
    }

    #[DataProvider('rateLimits')]
    public function testRateLimitJeSalesChannel(mixed $value, int $expected): void
    {
        $this->set('rateLimitPerMinute', $value, self::SHOP_A);

        self::assertSame($expected, $this->settings(self::SHOP_A)->rateLimitPerMinute);
    }

    /** @return iterable<string, array{mixed, AddressForm}> */
    public static function addressForms(): iterable
    {
        yield 'du' => ['du', AddressForm::Du];
        yield 'sie' => ['sie', AddressForm::Sie];
        yield 'du mit Leerraum und Großbuchstaben' => [' DU ', AddressForm::Du];
        yield 'unbekannter Wert' => ['ihr', AddressForm::Sie];
        yield 'leer' => ['', AddressForm::Sie];
        yield 'null' => [null, AddressForm::Sie];
        yield 'keine Zeichenkette' => [1, AddressForm::Sie];
    }

    #[DataProvider('addressForms')]
    public function testAnredeWirdGelesenUnbekanntesErgibtSie(mixed $value, AddressForm $expected): void
    {
        $this->set('addressForm', $value, self::SHOP_A);

        self::assertSame($expected, $this->settings(self::SHOP_A)->addressForm);
        self::assertSame($expected, AddressForm::fromConfig($value), 'fromConfig() entscheidet gleich.');
    }

    public function testAnredeGiltJeSalesChannel(): void
    {
        $this->set('addressForm', 'du', self::SHOP_A);
        $this->set('addressForm', 'sie', self::SHOP_B);

        self::assertSame(AddressForm::Du, $this->settings(self::SHOP_A)->addressForm);
        self::assertSame(AddressForm::Sie, $this->settings(self::SHOP_B)->addressForm, 'Die Anrede des einen Sales Channels gilt nicht für den anderen.');
        self::assertSame('du', AddressForm::Du->value, 'Gespeichert wird die Zeichenkette du.');
        self::assertSame('sie', AddressForm::Sie->value, 'Gespeichert wird die Zeichenkette sie.');
    }

    public function testWerteGeltenNurFuerDenEigenenSalesChannel(): void
    {
        $this->set('enabled', true, self::SHOP_A);
        $this->set('llmBaseUrl', 'https://llm.example.com/v1/', self::SHOP_A);
        $this->set('llmModel', ' qwen3-32b ', self::SHOP_A);
        $this->set('temperature', 0.7, self::SHOP_A);
        $this->set('maxSteps', 4, self::SHOP_A);
        $this->set('timeBudgetSeconds', 45, self::SHOP_A);
        $this->set('dailyTokenBudget', 0, self::SHOP_A);
        $this->set('systemPrompt', 'Du bist der Shop-Berater.', self::SHOP_A);
        $this->set('consentRequired', true, self::SHOP_A);
        $this->set('dropDataOnUninstall', true, self::SHOP_A);

        $a = $this->settings(self::SHOP_A);
        self::assertTrue($a->enabled);
        self::assertSame('https://llm.example.com/v1', $a->llmBaseUrl, 'Der Schrägstrich am Ende entfällt.');
        self::assertTrue($a->isConfigured());
        self::assertSame('qwen3-32b', $a->llmModel, 'Das Modell wird ohne Leerzeichen übernommen.');
        self::assertSame(0.7, $a->temperature);
        self::assertSame(4, $a->maxSteps);
        self::assertSame(45, $a->timeBudgetSeconds);
        self::assertSame(0, $a->dailyTokenBudget, '0 ist zulässig (kein Tagesbudget).');
        self::assertSame('Du bist der Shop-Berater.', $a->systemPrompt);
        self::assertTrue($a->consentRequired);
        self::assertTrue($a->dropDataOnUninstall);

        $b = $this->settings(self::SHOP_B);
        self::assertFalse($b->enabled, 'Der Wert des einen Sales Channels gilt nicht für den anderen.');
        self::assertSame('', $b->llmBaseUrl, 'Der Endpunkt des einen Sales Channels gilt nicht für den anderen.');
        self::assertSame(6, $b->maxSteps);
        self::assertSame(200000, $b->dailyTokenBudget);

        $salesChannels = array_unique(array_column($this->config->calls, 1));
        self::assertSame([self::SHOP_A, self::SHOP_B], array_values($salesChannels), 'Jeder Aufruf nennt die Sales-Channel-ID.');
        foreach ($this->config->calls as [$key]) {
            self::assertStringStartsWith(self::PREFIX, $key, 'Gelesen wird unter dem Präfix der Plugin-Konfiguration.');
        }
    }

    public function testZahlenAlsTextUndGrenzwerteSindZulaessig(): void
    {
        $this->set('maxSteps', '10', self::SHOP_A);
        $this->set('temperature', '2', self::SHOP_A);
        $this->set('timeBudgetSeconds', 1, self::SHOP_A);
        $this->set('dailyTokenBudget', '150000', self::SHOP_A);
        $settings = $this->settings(self::SHOP_A);

        self::assertSame(10, $settings->maxSteps);
        self::assertSame(2.0, $settings->temperature);
        self::assertSame(1, $settings->timeBudgetSeconds);
        self::assertSame(150000, $settings->dailyTokenBudget);

        $this->set('maxSteps', 1, self::SHOP_B);
        $this->set('temperature', 0, self::SHOP_B);
        self::assertSame(1, $this->settings(self::SHOP_B)->maxSteps);
        self::assertSame(0.0, $this->settings(self::SHOP_B)->temperature);
    }

    /** @return iterable<string, array{mixed}> */
    public static function unsafeBaseUrls(): iterable
    {
        yield 'http' => ['http://llm.example.com/v1'];
        yield 'http mit lokalem Namen als Subdomain' => ['http://localhost.example.com/v1'];
        yield 'http mit lokaler IP als Teil des Namens' => ['http://127.0.0.1.nip.io/v1'];
        yield 'http mit anderer privater IP' => ['http://192.168.1.10:11434/v1'];
        yield 'ohne Schema' => ['llm.example.com/v1'];
        yield 'lokaler Host ohne Schema' => ['localhost:11434/v1'];
        yield 'nur Schema' => ['https://'];
        yield 'anderes Schema' => ['ftp://llm.example.com'];
        yield 'keine Zeichenkette' => [42];
    }

    #[DataProvider('unsafeBaseUrls')]
    public function testEndpunktOhneHttpsGiltAlsNichtKonfiguriert(mixed $url): void
    {
        $this->set('llmBaseUrl', $url, self::SHOP_A);
        $settings = $this->settings(self::SHOP_A);

        self::assertSame('', $settings->llmBaseUrl, 'Nur https:// (oder http:// für lokale Hosts) ist zulässig, sonst bleibt die URL leer.');
        self::assertFalse($settings->isConfigured());
    }

    /** @return iterable<string, array{string, string}> */
    public static function acceptedBaseUrls(): iterable
    {
        yield 'https' => ['https://llm.example.com/v1/', 'https://llm.example.com/v1'];
        yield 'https mit IP' => ['https://192.168.1.10:8443/v1', 'https://192.168.1.10:8443/v1'];
        yield 'http localhost' => ['http://localhost:11434/v1/', 'http://localhost:11434/v1'];
        yield 'http 127.0.0.1' => ['http://127.0.0.1:8080/v1', 'http://127.0.0.1:8080/v1'];
        yield 'http host.docker.internal' => [' http://host.docker.internal:11434/v1 ', 'http://host.docker.internal:11434/v1'];
        yield 'http ::1' => ['http://[::1]:11434/v1', 'http://[::1]:11434/v1'];
        yield 'http LOCALHOST in Großbuchstaben' => ['HTTP://LOCALHOST/v1', 'HTTP://LOCALHOST/v1'];
    }

    #[DataProvider('acceptedBaseUrls')]
    public function testHttpsImmerUndHttpNurFuerLokaleHostsWirdUebernommen(string $url, string $expected): void
    {
        $this->set('llmBaseUrl', $url, self::SHOP_A);
        $settings = $this->settings(self::SHOP_A);

        self::assertSame($expected, $settings->llmBaseUrl, 'Die URL wird ohne Leerzeichen und Schrägstrich am Ende übernommen.');
        self::assertTrue($settings->isConfigured(), 'Mit dieser URL gilt der Bot als konfiguriert.');
    }

    /** @return iterable<string, array{string, mixed, int|float}> */
    public static function invalidNumbers(): iterable
    {
        yield 'maxSteps 0' => ['maxSteps', 0, 6];
        yield 'maxSteps 11' => ['maxSteps', 11, 6];
        yield 'maxSteps Bruch' => ['maxSteps', 2.5, 6];
        yield 'maxSteps Text' => ['maxSteps', 'viele', 6];
        yield 'temperature 3' => ['temperature', 3, 0.2];
        yield 'temperature negativ' => ['temperature', -0.1, 0.2];
        yield 'temperature Bool' => ['temperature', true, 0.2];
        yield 'timeBudgetSeconds 0' => ['timeBudgetSeconds', 0, 30];
        yield 'dailyTokenBudget negativ' => ['dailyTokenBudget', -5, 200000];
        yield 'dailyTokenBudget Text' => ['dailyTokenBudget', 'unbegrenzt', 200000];
    }

    #[DataProvider('invalidNumbers')]
    public function testUnzulaessigeZahlenFallenAufDenStandard(string $field, mixed $value, int|float $expected): void
    {
        $this->set($field, $value, self::SHOP_A);
        $settings = $this->settings(self::SHOP_A);

        self::assertSame($expected, match ($field) {
            'maxSteps' => $settings->maxSteps,
            'temperature' => $settings->temperature,
            'timeBudgetSeconds' => $settings->timeBudgetSeconds,
            'dailyTokenBudget' => $settings->dailyTokenBudget,
            default => self::fail('Unbekanntes Feld ' . $field),
        }, $field . ' fällt auf den Standard zurück.');
    }

    public function testApiSchluesselWirdUnveraendertUebernommenUndNieAlsTextAusgegeben(): void
    {
        $this->set('llmApiKey', self::API_KEY, self::SHOP_A);
        $settings = $this->settings(self::SHOP_A);

        self::assertSame(self::API_KEY, $settings->llmApiKey(), 'Der Schlüssel wird unverändert übernommen (auch Leerzeichen).');
        self::assertNotInstanceOf(\Stringable::class, $settings, 'Das Objekt hat keine Textdarstellung.');

        $outputs = [
            'print_r' => print_r($settings, true),
            'var_dump' => $this->dump($settings),
            'json_encode' => json_encode($settings, \JSON_THROW_ON_ERROR),
            'Ausnahme' => (string) new \RuntimeException('Fehler', 0, $this->failWith($settings)),
        ];
        try {
            $text = (string) $settings; // @phpstan-ignore cast.string (the cast must fail)
            $outputs['Text'] = $text;
        } catch (\Error $error) {
            $outputs['Text-Umwandlung'] = $error->getMessage();
        }

        foreach ($outputs as $where => $output) {
            self::assertStringNotContainsString('sk-test-Geheim', $output, 'Der Schlüssel erscheint nicht in ' . $where . '.');
        }
        self::assertArrayHasKey('Text-Umwandlung', $outputs, 'Die Umwandlung in Text schlägt fehl.');
    }

    private function set(string $field, mixed $value, string $salesChannelId): void
    {
        $this->config->setValue(self::PREFIX . $field, $value, $salesChannelId);
    }

    private function settings(string $salesChannelId): AiChatSettings
    {
        return (new AiChatSettingsProvider($this->config))->forSalesChannel($salesChannelId);
    }

    private function dump(AiChatSettings $settings): string
    {
        ob_start();
        var_dump($settings);

        return (string) ob_get_clean();
    }

    /** Exception thrown in a frame that has the settings object as argument (stack trace with arguments). */
    private function failWith(AiChatSettings $settings): \LogicException
    {
        try {
            $this->throwWith($settings);
        } catch (\LogicException $exception) {
            return $exception;
        }

        self::fail('Es wurde keine Ausnahme geworfen.');
    }

    private function throwWith(AiChatSettings $settings): never
    {
        throw new \LogicException('Konfiguration unvollständig für ' . $settings->llmModel);
    }
}
