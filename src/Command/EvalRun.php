<?php declare(strict_types=1);

namespace AiChat\Command;

use AiChat\Service\Evaluation\EvalEnvironment;
use AiChat\Service\Evaluation\EvalQuestion;
use AiChat\Service\Evaluation\QuestionSet;

/** One run of ai-chat:eval:run after all checks: options, question set, selected questions and environment. */
final readonly class EvalRun
{
    /**
     * @param list<EvalQuestion> $questions selected and resolved questions, never empty
     */
    public function __construct(
        public EvalOptions $options,
        public QuestionSet $set,
        public array $questions,
        public string $salesChannelId,
        public EvalEnvironment $environment,
        public \DateTimeImmutable $startedAt = new \DateTimeImmutable(),
    ) {
    }

    /** @return array<string, mixed> head of the result file */
    public function head(): array
    {
        return [
            'shop' => $this->set->shop,
            'model' => $this->environment->settings->llmModel,
            'salesChannelId' => $this->salesChannelId,
            'startedAt' => $this->startedAt->format(\DATE_ATOM),
            'finishedAt' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'options' => ['file' => $this->options->file, 'lang' => $this->options->lang, 'limit' => $this->options->limit, 'pause' => $this->options->pauseSeconds],
        ];
    }

    /** --out, or .henry/eval-<start>.json in the plugin directory */
    public function outputPath(): string
    {
        return $this->options->out ?? \dirname(__DIR__, 2) . '/.henry/eval-' . $this->startedAt->format('Ymd-His') . '.json';
    }
}
