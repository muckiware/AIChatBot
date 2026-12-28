<?php declare(strict_types=1);

namespace AiChat\Command;

use AiChat\Service\Index\DocumentRemover;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Removes a document uploaded with ai-chat:document:add (rows, chunks, file) by file hash or title. */
#[AsCommand(name: 'ai-chat:document:remove', description: 'Entfernt ein hochgeladenes Dokument (Datei-Hash oder Titel) aus einem Sales Channel')]
final class DocumentRemoveCommand extends Command
{
    public function __construct(
        private readonly DocumentRemover $remover,
        private readonly SalesChannelOption $salesChannelOption,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('sales-channel-id', InputArgument::REQUIRED, 'Id des Sales Channels (hex)');
        $this->addArgument('document', InputArgument::REQUIRED, 'Datei-Hash (sha256, wie source_key) oder Titel (Dateiname ohne Endung)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $salesChannelId = $this->salesChannelOption->check($input->getArgument('sales-channel-id'));
            $removed = $this->remover->remove($salesChannelId, (string) $input->getArgument('document'));
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        } catch (\Throwable $e) {
            // Unknown failures (e.g. database) may carry statement parameters: only the class is shown.
            $io->error(\sprintf('Entfernen fehlgeschlagen (%s), nichts wurde gelöscht.', $e::class));

            return self::FAILURE;
        }

        foreach ($removed as $document) {
            $io->writeln(\sprintf('- "%s" (Sprache %s, Hash %s)', $document['title'], $document['languageId'], $document['sourceKey']));
        }
        $io->success(\sprintf('%d Dokument(e) mit Abschnitten und Datei entfernt.', \count($removed)));

        return self::SUCCESS;
    }
}
