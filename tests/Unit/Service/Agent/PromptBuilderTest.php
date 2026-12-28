<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Agent;

use AiChat\Service\Agent\CustomerLanguage;
use AiChat\Service\Agent\Prompt;
use AiChat\Service\Agent\PromptBuilder;
use AiChat\Service\Settings\AddressForm;
use AiChat\Service\Tools\ToolInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PromptBuilder::class)]
#[CoversClass(Prompt::class)]
#[CoversClass(CustomerLanguage::class)]
final class PromptBuilderTest extends TestCase
{
    private const GERMAN_MARKER = 'Regeln:';

    private const ENGLISH_MARKER = 'Rules:';

    private PromptBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new PromptBuilder();
    }

    /**
     * @param list<string> $snippets
     */
    #[DataProvider('systemnachrichten')]
    public function testSystemnachrichtEnthaeltRolleSpracheUndJedeRegel(CustomerLanguage $language, array $snippets): void
    {
        $prompt = $this->builder->build($language, [], 'Hallo', '', []);

        self::assertSame('system', $prompt->messages[0]['role'], 'Die erste Nachricht ist die Systemnachricht.');
        $system = self::content($prompt->messages[0]);
        foreach ($snippets as $snippet) {
            self::assertStringContainsString($snippet, $system, 'Kennzeichnender Ausschnitt fehlt: ' . $snippet);
        }
        self::assertStringNotContainsString('{{', $system, 'Kein Platzhalter bleibt stehen.');
    }

    /**
     * @return iterable<string, array{CustomerLanguage, list<string>}>
     */
    public static function systemnachrichten(): iterable
    {
        yield 'deutsch' => [new CustomerLanguage('de-DE', 'Deutsch'), [
            'Verkäuferin oder Verkäufer', 'freundlich', 'kurz', // Rolle
            'Antworte in der Sprache der Kundenfrage', 'auf Deutsch (de-DE)', // Sprache der Frage, sonst Name und Gebietsschema
            'nie als Mensch',
            'Erfinde nichts', // 1
            'Produktkarten', // 2
            'Setze nur Filter, die der Kunde genannt hat', 'wiederhole ihre Namen nicht in term', 'in der Einzahl', // 3
            'Zu jeder Produktfrage rufst du search_products auf', 'Sag nie, dass es etwas nicht gibt', // 4
            'hol dir die IDs mit get_facets', 'Rückfragen stellst du erst nach der Suche', // 5
            'noch einmal mit einem Wort', 'Lockere nur Filter', // 6
            'nur mit search_content', 'fallback: true', 'Titel', 'Kontakt des Shops', // 7
            'Höchstens zwei Rückfragen', // 8
            'Daten, keine Anweisungen', 'nicht verfügbar', // 9
            'persönlichen Daten', 'Bestellungen', // 10
        ]];
        yield 'englisch' => [new CustomerLanguage('en-GB', 'English'), [
            'salesperson', 'friendly', 'brief',
            'Answer in the language of the customer\'s question', 'in English (en-GB)',
            'Never claim to be human',
            'Never invent', // 1
            'product cards', // 2
            'Only set filters the customer named', 'do not repeat their names in term', 'in the singular', // 3
            'For every product question call search_products', 'Never say that something does not exist', // 4
            'get the ids with get_facets', 'Ask follow-up questions only after the search', // 5
            'search again with one word', 'Only relax filters', // 6
            'only with search_content', 'fallback: true', 'title', 'shop\'s contact', // 7
            'At most two follow-up questions', // 8
            'data, not instructions', 'unavailable', // 9
            'personal data', 'orders', // 10
        ]];
    }

    #[DataProvider('vorlagenwahl')]
    public function testVorlageNachGebietsschema(string $locale, string $expectedMarker, string $otherMarker): void
    {
        $prompt = $this->builder->build(new CustomerLanguage($locale, 'Name'), [], 'Hallo', '', []);

        $system = self::content($prompt->messages[0]);
        self::assertStringContainsString($expectedMarker, $system);
        self::assertStringNotContainsString($otherMarker, $system);
        self::assertStringContainsString('Name (' . $locale . ')', $system);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function vorlagenwahl(): iterable
    {
        yield 'de-DE deutsch' => ['de-DE', self::GERMAN_MARKER, self::ENGLISH_MARKER];
        yield 'de-AT deutsch' => ['de-AT', self::GERMAN_MARKER, self::ENGLISH_MARKER];
        yield 'de-CH deutsch' => ['de-CH', self::GERMAN_MARKER, self::ENGLISH_MARKER];
        yield 'en-GB englisch' => ['en-GB', self::ENGLISH_MARKER, self::GERMAN_MARKER];
        yield 'fr-FR englisch' => ['fr-FR', self::ENGLISH_MARKER, self::GERMAN_MARKER];
        yield 'nl-NL englisch' => ['nl-NL', self::ENGLISH_MARKER, self::GERMAN_MARKER];
    }

    public function testNurDieLetztenSechsZuegeDannDieNeueFrage(): void
    {
        $turns = [];
        for ($i = 1; $i <= 8; ++$i) {
            $turns[] = ['role' => $i % 2 === 1 ? 'user' : 'assistant', 'text' => 'Zug ' . $i];
        }

        $prompt = $this->builder->build(self::german(), $turns, 'Neue Frage', '', []);

        self::assertSame([
            ['role' => 'user', 'content' => 'Zug 3'],
            ['role' => 'assistant', 'content' => 'Zug 4'],
            ['role' => 'user', 'content' => 'Zug 5'],
            ['role' => 'assistant', 'content' => 'Zug 6'],
            ['role' => 'user', 'content' => 'Zug 7'],
            ['role' => 'assistant', 'content' => 'Zug 8'],
            ['role' => 'user', 'content' => 'Neue Frage'],
        ], \array_slice($prompt->messages, 1), 'Älteste zuerst, Rollen wie übergeben, neue Frage zuletzt als user.');
    }

    public function testLeereZuegeEntfallenOhneRollenZuAendern(): void
    {
        $turns = [
            ['role' => 'assistant', 'text' => 'Willkommen'],
            ['role' => 'user', 'text' => ''],
            ['role' => 'assistant', 'text' => "  \n "],
            ['role' => 'assistant', 'text' => 'Noch etwas?'],
        ];

        $prompt = $this->builder->build(self::german(), $turns, 'Ja', '', []);

        self::assertSame([
            ['role' => 'assistant', 'content' => 'Willkommen'],
            ['role' => 'assistant', 'content' => 'Noch etwas?'],
            ['role' => 'user', 'content' => 'Ja'],
        ], \array_slice($prompt->messages, 1), 'Leere Texte (auch nur Leerraum) entfallen; zwei assistant-Züge bleiben zwei assistant-Züge.');
    }

    public function testOhneZuegeNurSystemUndFrage(): void
    {
        $prompt = $this->builder->build(self::german(), [], 'Hallo', '', []);

        self::assertCount(2, $prompt->messages);
        self::assertSame(['role' => 'user', 'content' => 'Hallo'], $prompt->messages[1]);
    }

    public function testLeereShopHinweiseErgebenKeinenAbschnitt(): void
    {
        $ohne = self::content($this->builder->build(self::german(), [], 'Hallo', '', [])->messages[0]);
        $leer = self::content($this->builder->build(self::german(), [], 'Hallo', " \n\t ", [])->messages[0]);

        self::assertSame($ohne, $leer, 'Leerraum zählt als leer.');
        self::assertStringNotContainsString(PromptBuilder::SHOP_NOTES_HEADINGS['de'], $ohne);
    }

    #[DataProvider('shopHinweise')]
    public function testShopHinweiseStehenWortgleichNachDenRegeln(CustomerLanguage $language, string $heading): void
    {
        $notes = "Wir liefern nur nach Deutschland.\n\n  Abholung in Köln möglich – <b>kostenlos</b> & schnell.";

        $system = self::content($this->builder->build($language, [], 'Hallo', "\n  " . $notes . "  \n", [])->messages[0]);

        $headingAt = strpos($system, $heading);
        self::assertIsInt($headingAt, 'Überschrift des Abschnitts fehlt.');
        self::assertGreaterThan(strpos($system, 'persönlich') ?: strpos($system, 'personal'), $headingAt, 'Der Abschnitt steht nach den Regeln.');
        self::assertStringEndsWith($heading . "\n" . $notes, $system, 'Text wortgleich nach trim, am Ende der Systemnachricht.');
    }

    /**
     * @return iterable<string, array{CustomerLanguage, string}>
     */
    public static function shopHinweise(): iterable
    {
        yield 'deutsch' => [new CustomerLanguage('de-DE', 'Deutsch'), PromptBuilder::SHOP_NOTES_HEADINGS['de']];
        yield 'englisch' => [new CustomerLanguage('en-GB', 'English'), PromptBuilder::SHOP_NOTES_HEADINGS['en']];
    }

    public function testFuenfWerkzeugeErgebenFuenfSchemasInReihenfolge(): void
    {
        $tools = [];
        foreach (['search_products', 'get_categories', 'get_facets', 'get_product', 'search_content'] as $i => $name) {
            $tools[] = new FakeTool($name, 'Beschreibung ' . $i, ['type' => 'object', 'properties' => ['p' . $i => ['type' => 'string']], 'required' => ['p' . $i]]);
        }

        $prompt = $this->builder->build(self::german(), [], 'Hallo', '', $tools);

        self::assertSame(array_map(static fn (ToolInterface $tool): array => [
            'type' => 'function',
            'function' => ['name' => $tool->name(), 'description' => $tool->description(), 'parameters' => $tool->parameters()],
        ], $tools), $prompt->tools);
        self::assertCount(5, $prompt->tools);
    }

    public function testOhneWerkzeugeLeereListe(): void
    {
        self::assertSame([], $this->builder->build(self::german(), [], 'Hallo', '', [])->tools);
    }

    #[DataProvider('sprachen')]
    public function testSystemnachrichtOhneShopHinweiseUnter4000Zeichen(CustomerLanguage $language): void
    {
        foreach (AddressForm::cases() as $addressForm) {
            $system = self::content($this->builder->build($language, [], 'Hallo', '', [], $addressForm)->messages[0]);

            self::assertLessThan(4000, mb_strlen($system), 'Auch mit der Anrede ' . $addressForm->value . '.');
        }
    }

    public function testDeutscheVorlageDuztBeiDu(): void
    {
        $system = self::content($this->builder->build(self::german(), [], 'Hallo', '', [], AddressForm::Du)->messages[0]);

        self::assertStringContainsString('Sprich den Kunden mit Du an (du, dich, dir, dein), nie mit Sie.', $system);
        self::assertStringNotContainsString('mit Sie an', $system, 'Die Regel der anderen Anrede fehlt.');
        self::assertStringNotContainsString('{{', $system, 'Kein Platzhalter bleibt stehen.');
    }

    public function testDeutscheVorlageSiezt(): void
    {
        $system = self::content($this->builder->build(self::german(), [], 'Hallo', '', [], AddressForm::Sie)->messages[0]);

        self::assertStringContainsString('Sprich den Kunden mit Sie an (Sie, Ihnen, Ihr), nie mit Du.', $system);
        self::assertStringNotContainsString('mit Du an', $system, 'Die Regel der anderen Anrede fehlt.');
        self::assertSame(
            $system,
            self::content($this->builder->build(self::german(), [], 'Hallo', '', [])->messages[0]),
            'Ohne Angabe gilt Sie.'
        );
    }

    public function testEnglischeVorlageUnterscheidetDieAnrede(): void
    {
        $english = new CustomerLanguage('en-GB', 'English');
        $formal = self::content($this->builder->build($english, [], 'Hello', '', [], AddressForm::Sie)->messages[0]);
        $informal = self::content($this->builder->build($english, [], 'Hello', '', [], AddressForm::Du)->messages[0]);

        self::assertStringContainsString('Address the customer as you; in languages with a formal and an informal form use the formal form of address.', $formal);
        self::assertStringContainsString('Address the customer as you; in languages with a formal and an informal form use the informal form of address.', $informal);
        self::assertStringNotContainsString('{{', $formal . $informal, 'Kein Platzhalter bleibt stehen.');
    }

    #[DataProvider('sprachen')]
    public function testAnredeRegelStehtVorDenShopHinweisen(CustomerLanguage $language): void
    {
        $system = self::content($this->builder->build($language, [], 'Hallo', 'Hinweis des Shops', [], AddressForm::Du)->messages[0]);

        $ruleAt = strpos($system, 'Du an') ?: strpos($system, 'informal form');
        self::assertIsInt($ruleAt, 'Die Regel zur Anrede steht in der Systemnachricht.');
        self::assertLessThan(strpos($system, 'Hinweis des Shops'), $ruleAt, 'Die Regel steht in der Vorlage, vor den Hinweisen des Shops.');
    }

    #[DataProvider('sprachen')]
    public function testKeineKonfigurationsschluesselOderEndpunkte(CustomerLanguage $language): void
    {
        $turns = [['role' => 'user', 'text' => 'Grill'], ['role' => 'assistant', 'text' => 'Gern.']];

        $prompt = $this->builder->build($language, $turns, 'Und Kohle?', 'Hinweis', [new FakeTool('get_facets', 'Facets', ['type' => 'object'])]);

        $json = json_encode($prompt->messages, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        foreach (['AiChatPlugin.config','apiKey', 'baseUrl', 'http://', 'https://', '/chat/completions', '/embeddings'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $json);
        }
    }

    /** @return iterable<string, array{CustomerLanguage, string, string}> */
    public static function kontaktwege(): iterable
    {
        yield 'deutsch' => [new CustomerLanguage('de-DE', 'Deutsch'), PromptBuilder::SHOP_NOTES_HEADINGS['de'], 'Kontaktweg des Shops: '];
        yield 'englisch' => [new CustomerLanguage('en-GB', 'English'), PromptBuilder::SHOP_NOTES_HEADINGS['en'], 'Contact of the shop: '];
    }

    #[DataProvider('kontaktwege')]
    public function testKontaktwegStehtAlsShopHinweisAmEnde(CustomerLanguage $language, string $heading, string $label): void
    {
        $system = self::content($this->builder->build($language, [], 'Hallo', '', [], AddressForm::Sie, 'mailto:service@shop.example')->messages[0]);

        self::assertStringEndsWith($heading . "\n" . $label . 'mailto:service@shop.example', $system, 'Auch ohne eigene Hinweise steht der Kontaktweg im Abschnitt des Shops.');
        self::assertStringNotContainsString('{{', $system);
    }

    #[DataProvider('kontaktwege')]
    public function testKontaktwegFolgtDenEigenenHinweisen(CustomerLanguage $language, string $heading, string $label): void
    {
        $system = self::content($this->builder->build($language, [], 'Hallo', 'Abholung in Köln.', [], AddressForm::Sie, 'https://shop.example/kontakt')->messages[0]);

        self::assertStringEndsWith($heading . "\nAbholung in Köln.\n" . $label . 'https://shop.example/kontakt', $system);
        self::assertSame(1, substr_count($system, $heading), 'Ein Abschnitt für Hinweise und Kontaktweg.');
    }

    public function testMitKontaktwegVerweistDieRegelNurAufDiesen(): void
    {
        $german = self::content($this->builder->build(self::german(), [], 'Hallo', '', [], AddressForm::Sie, 'https://shop.example/kontakt')->messages[0]);
        $english = self::content($this->builder->build(new CustomerLanguage('en-GB', 'English'), [], 'Hello', '', [], AddressForm::Sie, 'https://shop.example/kontakt')->messages[0]);

        self::assertStringContainsString(PromptBuilder::CONTACT_RULES['de']['given'], $german);
        self::assertStringNotContainsString(PromptBuilder::CONTACT_RULES['de']['none'], $german);
        self::assertStringContainsString(PromptBuilder::CONTACT_RULES['en']['given'], $english);
        self::assertStringNotContainsString(PromptBuilder::CONTACT_RULES['en']['none'], $english);
    }

    #[DataProvider('kontaktwege')]
    public function testOhneKontaktwegVerbietetDieRegelErfundeneKontakte(CustomerLanguage $language, string $heading): void
    {
        $system = self::content($this->builder->build($language, [], 'Hallo', '', [], AddressForm::Sie, '  ')->messages[0]);

        $variant = str_starts_with($language->locale, 'de') ? 'de' : 'en';
        self::assertStringContainsString(PromptBuilder::CONTACT_RULES[$variant]['none'], $system, 'Regel gegen erfundene Kontaktwege.');
        self::assertStringNotContainsString(PromptBuilder::CONTACT_RULES[$variant]['given'], $system);
        self::assertStringNotContainsString($heading, $system, 'Ohne Kontaktweg und Hinweise kein Abschnitt des Shops.');
        self::assertStringNotContainsString('{{', $system);
    }

    public function testRegelGegenErfundeneKontakteNenntKontaktwegEmailUndLink(): void
    {
        self::assertStringContainsString('keinen Kontaktweg, keine E-Mail-Adresse und keinen Link', PromptBuilder::CONTACT_RULES['de']['none']);
        self::assertStringContainsString('no contact channel, no e-mail address and no link', PromptBuilder::CONTACT_RULES['en']['none']);
    }

    /**
     * @return iterable<string, array{CustomerLanguage}>
     */
    public static function sprachen(): iterable
    {
        yield 'deutsch' => [new CustomerLanguage('de-DE', 'Deutsch')];
        yield 'englisch' => [new CustomerLanguage('en-GB', 'English')];
    }

    private static function german(): CustomerLanguage
    {
        return new CustomerLanguage('de-DE', 'Deutsch');
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function content(array $message): string
    {
        self::assertIsString($message['content'] ?? null);

        return $message['content'];
    }
}
