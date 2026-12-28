<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Resources;

use AiChat\Service\Settings\AddressForm;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Task 5.5: Die Einstellung addressForm steht in der Karte „Verhalten“ als Auswahl mit genau den Werten
 * sie und du, Standard sie, beschriftet in Englisch und Deutsch.
 */
#[CoversNothing]
final class PluginConfigTest extends TestCase
{
    private const CONFIG = __DIR__ . '/../../../src/Resources/config/config.xml';

    public function testAnredeIstEineAuswahlMitSieUndDuStandardSie(): void
    {
        $field = $this->field('addressForm');

        self::assertSame('single-select', (string) $field['type'], 'Das Feld ist eine Einzelauswahl.');
        self::assertSame('Behaviour', $this->text($field, 'parent::card/title[not(@lang)]'), 'Das Feld steht in der Karte Verhalten.');
        self::assertSame('sie', $this->text($field, 'defaultValue'), 'Standard ist sie.');

        $ids = array_map(static fn (\SimpleXMLElement $id): string => (string) $id, $field->xpath('options/option/id') ?: []);
        self::assertSame(['sie', 'du'], $ids, 'Auswahlwerte sind genau sie und du.');
        self::assertSame(array_map(static fn (AddressForm $form): string => $form->value, AddressForm::cases()), $ids, 'Die Werte entsprechen dem Enum.');

        foreach (['sie' => ['Sie', 'Sie'], 'du' => ['Du', 'Du']] as $id => [$english, $german]) {
            self::assertSame($english, $this->text($field, "options/option[id='{$id}']/name[not(@lang)]"));
            self::assertSame($german, $this->text($field, "options/option[id='{$id}']/name[@lang='de-DE']"));
        }
        foreach (['label', 'helpText'] as $element) {
            self::assertNotSame('', $this->text($field, $element . '[not(@lang)]'), $element . ' auf Englisch.');
            self::assertNotSame('', $this->text($field, $element . "[@lang='de-DE']"), $element . ' auf Deutsch.');
        }
    }

    public function testKontaktwegIstEinOptionalesTextfeldImVerhalten(): void
    {
        $field = $this->field('contactUrl');

        // Not "url": the admin url field forces an http(s):// prefix and would break mailto: addresses.
        self::assertSame('text', (string) $field['type'], 'Das Feld ist ein Textfeld, damit mailto: möglich ist.');
        self::assertSame('Behaviour', $this->text($field, 'parent::card/title[not(@lang)]'), 'Das Feld steht in der Karte Verhalten.');
        self::assertSame([], $field->xpath('defaultValue') ?: [], 'Ohne Standardwert (leer).');
        self::assertSame([], $field->xpath('required') ?: [], 'Das Feld ist optional.');
        self::assertStringContainsString('mailto:', $this->text($field, "helpText[@lang='de-DE']"), 'Der Hilfetext nennt die Form mailto:.');
        self::assertStringContainsString('mailto:', $this->text($field, 'helpText[not(@lang)]'));
        self::assertNotSame('', $this->text($field, 'label[not(@lang)]'));
        self::assertNotSame('', $this->text($field, "label[@lang='de-DE']"));
    }

    public function testRateLimitJeSalesChannelIstEineGanzeZahlImBetrieb(): void
    {
        $field = $this->field('rateLimitPerMinute');

        self::assertSame('int', (string) $field['type'], 'Das Feld ist eine ganze Zahl.');
        self::assertSame('Operation', $this->text($field, 'parent::card/title[not(@lang)]'), 'Das Feld steht in der Karte Betrieb.');
        self::assertSame('10', $this->text($field, 'defaultValue'), 'Standard 10.');
        self::assertSame('0', $this->text($field, 'min'), '0 ist zulässig (aus).');
        self::assertStringContainsString('0', $this->text($field, "helpText[@lang='de-DE']"), 'Der Hilfetext nennt 0 = aus.');
        self::assertNotSame('', $this->text($field, 'helpText[not(@lang)]'));
    }

    private function field(string $name): \SimpleXMLElement
    {
        $config = simplexml_load_file(self::CONFIG);
        self::assertInstanceOf(\SimpleXMLElement::class, $config);
        $fields = $config->xpath("card/input-field[name='{$name}']");
        self::assertIsArray($fields);
        self::assertCount(1, $fields, 'Das Feld ' . $name . ' steht genau einmal in config.xml.');

        return $fields[0];
    }

    private function text(\SimpleXMLElement $field, string $path): string
    {
        $nodes = $field->xpath($path);
        self::assertIsArray($nodes);
        self::assertCount(1, $nodes, 'Element ' . $path . ' fehlt.');

        return trim((string) $nodes[0]);
    }
}
