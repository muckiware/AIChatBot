<?php declare(strict_types=1);

namespace AiChat\Command;

use AiChat\Message\IndexPageMessage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/** Queues every CMS page (no layout type filter) for indexing in one sales channel. */
#[AsCommand(name: 'ai-chat:index:rebuild', description: 'Plant alle CMS-Seiten eines Sales Channels zur Indexierung ein')]
final class IndexRebuildCommand extends Command
{
    public function __construct(
        private readonly EntityRepository $cmsPageRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly SalesChannelOption $salesChannelOption,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        SalesChannelOption::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $salesChannelId = $this->salesChannelOption->resolve($input);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $pageIds = $this->cmsPageRepository->searchIds(new Criteria(), Context::createDefaultContext())->getIds();
        $queued = 0;
        foreach (array_filter($pageIds, '\is_string') as $pageId) {
            $this->messageBus->dispatch(new IndexPageMessage($pageId, $salesChannelId));
            ++$queued;
        }

        $io->success(\sprintf('%d Seiten für Sales Channel %s eingeplant.', $queued, $salesChannelId));

        return self::SUCCESS;
    }
}
