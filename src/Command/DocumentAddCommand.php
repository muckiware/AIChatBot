<?php declare(strict_types=1);

namespace AiChat\Command;

use AiChat\Service\Index\DocumentIngestor;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Indexes an uploaded Markdown or text document for one sales channel and language. */
#[AsCommand(name: 'ai-chat:document:add', description: 'Indexiert ein Dokument (.md, .txt) für einen Sales Channel')]
final class DocumentAddCommand extends Command
{
    public function __construct(
        private readonly DocumentIngestor $ingestor,
        private readonly SalesChannelOption $salesChannelOption,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('path', InputArgument::REQUIRED, 'Pfad zur Datei (.md oder .txt, UTF-8)');
        SalesChannelOption::configure($this);
        $this->addOption('language', null, InputOption::VALUE_REQUIRED, 'Id der Sprache (hex)', Defaults::LANGUAGE_SYSTEM);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $salesChannelId = $this->salesChannelOption->resolve($input);
            $document = $this->ingestor->ingest((string) $input->getArgument('path'), $salesChannelId, self::languageId($input));
        } catch (\InvalidArgumentException|\DomainException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        } catch (\Throwable $e) {
            // Unknown failures (e.g. database) may carry statement parameters: only the class is shown.
            $io->error(\sprintf('Speichern fehlgeschlagen (%s), nichts wurde übernommen.', $e::class));

            return self::FAILURE;
        }

        $io->success(\sprintf(
            'Dokument "%s" indexiert: %d Abschnitte, Datei unter %s.',
            $document->title,
            $document->chunkCount,
            $document->storagePath
        ));

        return self::SUCCESS;
    }

    private static function languageId(InputInterface $input): string
    {
        $value = $input->getOption('language');
        $languageId = \is_string($value) ? strtolower(trim($value)) : '';
        if (!Uuid::isValid($languageId)) {
            throw new \InvalidArgumentException('Ungültige Sprach-Id für --language.');
        }

        return $languageId;
    }
}
