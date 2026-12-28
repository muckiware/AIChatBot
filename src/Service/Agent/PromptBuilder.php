<?php declare(strict_types=1);

namespace AiChat\Service\Agent;

use AiChat\Service\Settings\AddressForm;
use AiChat\Service\Tools\ToolInterface;

/**
 * Builds the messages of one model call: system message (role and rules from a template in
 * Resources/prompts, German for locales starting with "de", English otherwise, with the rule on the
 * form of address of the sales channel; optional shop notes),
 * the last turns and the new customer question. Pure logic; nothing of the input is logged.
 */
final class PromptBuilder
{
    public const MAX_TURNS = 6;

    public const ANSWER_LANGUAGE_PLACEHOLDER = '{{answer_language}}';

    public const ADDRESS_FORM_PLACEHOLDER = '{{address_form}}';

    /** @var array{de: array{sie: string, du: string}, en: array{sie: string, du: string}} rule on the form of address per template */
    public const ADDRESS_FORM_RULES = [
        'de' => [
            'sie' => 'Sprich den Kunden mit Sie an (Sie, Ihnen, Ihr), nie mit Du.',
            'du' => 'Sprich den Kunden mit Du an (du, dich, dir, dein), nie mit Sie.',
        ],
        'en' => [
            'sie' => 'Address the customer as you; in languages with a formal and an informal form use the formal form of address.',
            'du' => 'Address the customer as you; in languages with a formal and an informal form use the informal form of address.',
        ],
    ];

    /** @var array{de: string, en: string} heading of the shop notes section per template */
    public const SHOP_NOTES_HEADINGS = ['de' => '## Hinweise des Shops', 'en' => '## Notes from the shop'];

    private const TEMPLATE_FILES = ['de' => 'system.de-DE.txt', 'en' => 'system.en-GB.txt'];

    /** @var array<string, string> */
    private array $templates = [];

    public function __construct(
        private readonly string $templateDirectory = __DIR__ . '/../../Resources/prompts',
    ) {
    }

    /**
     * @param list<array{role: 'user'|'assistant', text: string}> $turns oldest first
     * @param list<ToolInterface>                                 $tools
     */
    public function build(
        CustomerLanguage $language,
        array $turns,
        string $message,
        string $shopNotes,
        array $tools,
        AddressForm $addressForm = AddressForm::Sie,
    ): Prompt {
        $messages = [['role' => 'system', 'content' => $this->systemMessage($language, $shopNotes, $addressForm)]];
        foreach ($this->lastTurns($turns) as $turn) {
            $messages[] = ['role' => $turn['role'], 'content' => $turn['text']];
        }
        $messages[] = ['role' => 'user', 'content' => $message];

        return new Prompt($messages, $this->toolSchemas($tools));
    }

    private function systemMessage(CustomerLanguage $language, string $shopNotes, AddressForm $addressForm): string
    {
        $variant = self::variant($language->locale);
        $system = strtr($this->template($variant), [
            self::ANSWER_LANGUAGE_PLACEHOLDER => \sprintf('%s (%s)', $language->name, $language->locale),
            self::ADDRESS_FORM_PLACEHOLDER => self::ADDRESS_FORM_RULES[$variant][$addressForm->value],
        ]);

        $notes = trim($shopNotes);
        if ($notes === '') {
            return $system;
        }

        return $system . "\n\n" . self::SHOP_NOTES_HEADINGS[$variant] . "\n" . $notes;
    }

    /** @return 'de'|'en' */
    private static function variant(string $locale): string
    {
        return str_starts_with(strtolower($locale), 'de') ? 'de' : 'en';
    }

    /** @param 'de'|'en' $variant */
    private function template(string $variant): string
    {
        if (isset($this->templates[$variant])) {
            return $this->templates[$variant];
        }

        $path = $this->templateDirectory . '/' . self::TEMPLATE_FILES[$variant];
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new \RuntimeException('Prompt template missing: ' . self::TEMPLATE_FILES[$variant]);
        }

        return $this->templates[$variant] = trim($content);
    }

    /**
     * Turns with empty text (after trim) are left out first, then the last MAX_TURNS are kept.
     *
     * @param list<array{role: 'user'|'assistant', text: string}> $turns
     *
     * @return list<array{role: 'user'|'assistant', text: string}>
     */
    private function lastTurns(array $turns): array
    {
        $filled = array_values(array_filter($turns, static fn (array $turn): bool => trim($turn['text']) !== ''));

        return \array_slice($filled, -self::MAX_TURNS);
    }

    /**
     * @param list<ToolInterface> $tools
     *
     * @return list<array<string, mixed>>
     */
    private function toolSchemas(array $tools): array
    {
        return array_map(static fn (ToolInterface $tool): array => [
            'type' => 'function',
            'function' => ['name' => $tool->name(), 'description' => $tool->description(), 'parameters' => $tool->parameters()],
        ], $tools);
    }
}
