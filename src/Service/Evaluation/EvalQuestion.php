<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

/** One question of the evaluation set (tests/Evaluation/questions.json). */
final readonly class EvalQuestion
{
    /**
     * @param 'de'|'en'    $lang
     * @param list<string> $expect product numbers (product), page titles (content), empty (unanswerable)
     */
    public function __construct(
        public string $id,
        public string $lang,
        public EvalQuestionType $type,
        public string $q,
        public array $expect,
    ) {
    }

    /** Id and language, e.g. "p01/de": the translations of a question share the id. */
    public function key(): string
    {
        return $this->id . '/' . $this->lang;
    }
}
