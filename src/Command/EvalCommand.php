<?php declare(strict_types=1);

namespace AiChat\Command;

use AiChat\Service\Evaluation\EvalEnvironment;
use AiChat\Service\Evaluation\EvalEnvironmentFactory;
use AiChat\Service\Evaluation\EvalMetrics;
use AiChat\Service\Evaluation\EvalQuestion;
use AiChat\Service\Evaluation\EvalReport;
use AiChat\Service\Evaluation\EvalResult;
use AiChat\Service\Evaluation\EvalScorer;
use AiChat\Service\Evaluation\EvalSessionCleaner;
use AiChat\Service\Evaluation\EvalTurnRunner;
use AiChat\Service\Evaluation\ExpectationResolver;
use AiChat\Service\Evaluation\QuestionSet;
use AiChat\Service\Evaluation\TurnObservation;
use AiChat\Store\AiChatRequest;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sends every question of an evaluation set through the agent (EvalTurnRunner, one new session per
 * question), scores the answers (EvalScorer), prints the key figures and writes the protocol as JSON.
 * Exit code 1 when the target value (answered with evidence or correctly refused) is below 90 %.
 * The sessions of the run (client ids "eval-…") are removed from the chat log at the end and on SIGINT
 * or SIGTERM. Questions and answers go to the result file only, never to the PSR log.
 */
#[AsCommand(name: 'ai-chat:eval:run', description: 'Schickt den Fragensatz durch den Agenten und wertet die Antworten aus')]
final class EvalCommand extends Command implements SignalableCommandInterface
{
    public const RETRY_WAIT_SECONDS = 20;

    /** @var list<string> client session ids of this run */
    private array $sessionIds = [];

    public function __construct(
        private readonly EvalTurnRunner $turnRunner,
        private readonly EvalEnvironmentFactory $environmentFactory,
        private readonly ExpectationResolver $expectationResolver,
        private readonly EvalSessionCleaner $sessionCleaner,
        private readonly SalesChannelOption $salesChannelOption,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'Fragensatz (JSON), z. B. tests/Evaluation/questions.json');
        SalesChannelOption::configure($this);
        $this->addOption('lang', null, InputOption::VALUE_REQUIRED, 'de, en oder all', 'all');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nur die ersten n Fragen je Sprache');
        $this->addOption('out', null, InputOption::VALUE_REQUIRED, 'Ergebnisdatei (JSON), Standard .henry/eval-<Zeitstempel>.json im Plugin');
        $this->addOption('pause', null, InputOption::VALUE_REQUIRED, 'Pause zwischen den Fragen in Sekunden', '3');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $run = $this->prepare($input);
        } catch (\InvalidArgumentException|\DomainException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        try {
            $results = $this->runAll($run, $io);
        } finally {
            $removed = $this->cleanUp();
        }
        $io->writeln(\sprintf('%d Sitzung(en) des Laufs aus dem Chat-Log entfernt.', $removed));

        return $this->report($io, $run, $results);
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        return \extension_loaded('pcntl') ? [\SIGINT, \SIGTERM] : [];
    }

    /** Removes the sessions of the run, then the command ends with 128 + signal. */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int
    {
        $this->cleanUp();

        return 128 + $signal;
    }

    /**
     * Options, question set, sales channel, environment; then the selection and its expectations.
     *
     * @throws \InvalidArgumentException|\DomainException for invalid input, nothing selected or expectations unknown in the shop
     */
    private function prepare(InputInterface $input): EvalRun
    {
        $options = EvalOptions::fromInput($input);
        $set = QuestionSet::fromJson(self::read($options->file));
        $salesChannelId = $this->salesChannelOption->resolve($input);
        $environment = $this->environmentFactory->create($salesChannelId);

        $questions = $set->select($options->lang, $options->limit);
        if ($questions === []) {
            throw new \InvalidArgumentException('Keine Fragen für die gewählte Sprache.');
        }
        $missing = $this->expectationResolver->missing($questions, $salesChannelId);
        if ($missing !== []) {
            throw new \InvalidArgumentException('Erwartungen im Shop nicht gefunden: ' . implode(', ', $missing));
        }

        return new EvalRun($options, $set, $questions, $salesChannelId, $environment);
    }

    /** @return list<EvalResult> */
    private function runAll(EvalRun $run, SymfonyStyle $io): array
    {
        $results = [];
        foreach ($run->questions as $index => $question) {
            if ($index > 0 && $run->options->pauseSeconds > 0) {
                usleep((int) ($run->options->pauseSeconds * 1e6));
            }
            $observation = $this->runQuestion($question, $run->environment, $io);
            $result = new EvalResult($question, $observation, EvalScorer::score($question, $observation));
            $results[] = $result;
            $io->writeln(self::progressLine($index + 1, \count($run->questions), $result));
        }

        return $results;
    }

    /** One turn; a failure of the model endpoint (e.g. its limit per minute) is repeated once after a wait. */
    private function runQuestion(EvalQuestion $question, EvalEnvironment $environment, SymfonyStyle $io): TurnObservation
    {
        $observation = $this->turnRunner->run($question, $environment, $this->newSessionId());
        if (!$observation->isProviderUnavailable()) {
            return $observation;
        }

        $io->writeln(\sprintf('  %s: PROVIDER_UNAVAILABLE, neuer Versuch in %d s', $question->key(), self::RETRY_WAIT_SECONDS));
        sleep(self::RETRY_WAIT_SECONDS);

        return $this->turnRunner->run($question, $environment, $this->newSessionId())->withRetry();
    }

    private function newSessionId(): string
    {
        $id = AiChatRequest::EVALUATION_SESSION_PREFIX . Uuid::randomHex();
        $this->sessionIds[] = $id;

        return $id;
    }

    private function cleanUp(): int
    {
        $removed = $this->sessionCleaner->remove($this->sessionIds);
        $this->sessionIds = [];

        return $removed;
    }

    /** @param list<EvalResult> $results */
    private function report(SymfonyStyle $io, EvalRun $run, array $results): int
    {
        $metrics = EvalMetrics::compute($results);
        $path = $run->outputPath();
        self::write($path, EvalReport::json($run->head(), $run->environment->describe(), $metrics, $results));

        $io->table(EvalReport::headers(), EvalReport::rows($metrics));
        $failed = array_filter($results, static fn (EvalResult $r): bool => !$r->verdict->passed);
        if ($failed !== []) {
            $io->table(['Frage', 'Typ', 'Grund'], array_map(static fn (EvalResult $r): array => [$r->question->key(), $r->question->type->value, $r->verdict->reason], array_values($failed)));
        }
        $io->writeln('Ergebnis: ' . $path);

        return EvalMetrics::targetReached($metrics['all']) ? self::SUCCESS : self::FAILURE;
    }

    private static function progressLine(int $position, int $count, EvalResult $result): string
    {
        $observation = $result->observation;

        return \sprintf(
            '[%d/%d] %s %s %s – %d Modellaufruf(e), %.2f s, %s%s',
            $position,
            $count,
            $result->question->key(),
            $result->question->type->value,
            $result->verdict->passed ? 'bestanden' : 'nicht bestanden (' . $result->verdict->reason . ')',
            $observation->modelCalls,
            $observation->totalSeconds,
            $observation->status,
            $observation->retried ? ', wiederholt' : '',
        );
    }

    /** @throws \InvalidArgumentException when the file cannot be read */
    private static function read(string $file): string
    {
        $content = is_file($file) ? file_get_contents($file) : false;
        if ($content === false) {
            throw new \InvalidArgumentException(\sprintf('Fragensatz nicht lesbar: %s', $file));
        }

        return $content;
    }

    private static function write(string $path, string $json): void
    {
        $directory = \dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException(\sprintf('Ordner nicht anlegbar: %s', $directory));
        }
        if (file_put_contents($path, $json) === false) {
            throw new \RuntimeException(\sprintf('Ergebnisdatei nicht schreibbar: %s', $path));
        }
    }
}
