<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

/**
 * Evaluation set read from JSON: head with "shop" (which shop content the questions fit) and "model"
 * (filled in the result of a run), and "questions", each with id, lang (de|en), type, q and expect.
 * Error messages name the position and the field, never the question text.
 */
final readonly class QuestionSet
{
    public const LANGUAGES = ['de', 'en'];

    /**
     * @param list<EvalQuestion> $questions
     */
    private function __construct(
        public string $shop,
        public string $model,
        public array $questions,
    ) {
    }

    /** @throws \InvalidArgumentException when the JSON or a question is invalid */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Fragensatz ist kein gültiges JSON: ' . $e->getMessage());
        }
        if (!\is_array($data) || !\is_array($data['questions'] ?? null) || !array_is_list($data['questions'])) {
            throw new \InvalidArgumentException('Fragensatz braucht eine Liste "questions".');
        }

        $questions = [];
        foreach ($data['questions'] as $index => $raw) {
            $question = self::question($index + 1, $raw);
            if (isset($questions[$question->key()])) {
                throw new \InvalidArgumentException(\sprintf('Frage %d: %s ist doppelt.', $index + 1, $question->key()));
            }
            $questions[$question->key()] = $question;
        }

        return new self(self::text($data['shop'] ?? ''), self::text($data['model'] ?? ''), array_values($questions));
    }

    /**
     * Questions of one language ("de", "en") or of all, in file order; $limit keeps the first n per language.
     *
     * @return list<EvalQuestion>
     */
    public function select(string $lang, ?int $limit): array
    {
        $taken = [];
        $selected = [];
        foreach ($this->questions as $question) {
            if ($lang !== 'all' && $question->lang !== $lang) {
                continue;
            }
            $taken[$question->lang] = ($taken[$question->lang] ?? 0) + 1;
            if ($limit === null || $taken[$question->lang] <= $limit) {
                $selected[] = $question;
            }
        }

        return $selected;
    }

    private static function question(int $position, mixed $raw): EvalQuestion
    {
        $raw = \is_array($raw) ? $raw : [];
        $fail = static fn (string $field): \InvalidArgumentException => new \InvalidArgumentException(\sprintf('Frage %d: %s fehlt oder ist ungültig.', $position, $field));

        $id = self::text($raw['id'] ?? '');
        $lang = $raw['lang'] ?? null;
        $type = EvalQuestionType::tryFrom(\is_string($raw['type'] ?? null) ? $raw['type'] : '');
        $q = self::text($raw['q'] ?? '');
        if ($id === '') {
            throw $fail('id');
        }
        if (!\in_array($lang, self::LANGUAGES, true)) {
            throw $fail('lang');
        }
        if ($type === null) {
            throw $fail('type');
        }
        if ($q === '') {
            throw $fail('q');
        }
        $expect = $type === EvalQuestionType::Unanswerable ? [] : self::expectations($raw['expect'] ?? null);
        if ($type !== EvalQuestionType::Unanswerable && $expect === []) {
            throw $fail('expect');
        }

        return new EvalQuestion($id, $lang, $type, $q, $expect);
    }

    /** @return list<string> */
    private static function expectations(mixed $value): array
    {
        $values = \is_array($value) ? $value : [$value];
        $expect = [];
        foreach ($values as $item) {
            if (\is_string($item) && trim($item) !== '') {
                $expect[] = trim($item);
            }
        }

        return $expect;
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? trim($value) : '';
    }
}
