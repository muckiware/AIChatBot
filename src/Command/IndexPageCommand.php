<?php declare(strict_types=1);

namespace AiChat\Command;

use AiChat\Message\IndexPageMessage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/** Queues exactly one CMS page for indexing in one sales channel. */
#[AsCommand(name: 'ai-chat:index:page', description: 'Plant eine CMS-Seite zur Indexierung ein')]
final class IndexPageCommand extends Command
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
        $this->addArgument('pageId', InputArgument::REQUIRED, 'Id der CMS-Seite (hex)');
        SalesChannelOption::configure($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $salesChannelId = $this->salesChannelOption->resolve($input);
            $pageId = $this->existingPageId((string) $input->getArgument('pageId'));
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $this->messageBus->dispatch(new IndexPageMessage($pageId, $salesChannelId));
        $io->success(\sprintf('Seite %s für Sales Channel %s eingeplant.', $pageId, $salesChannelId));

        return self::SUCCESS;
    }

    private function existingPageId(string $value): string
    {
        $pageId = strtolower(trim($value));
        if (!Uuid::isValid($pageId)) {
            throw new \InvalidArgumentException(\sprintf('Ungültige Seiten-Id: %s', $value));
        }
        $found = $this->cmsPageRepository->searchIds(new Criteria([$pageId]), Context::createDefaultContext())->getTotal();
        if ($found === 0) {
            throw new \InvalidArgumentException(\sprintf('CMS-Seite %s existiert nicht.', $pageId));
        }

        return $pageId;
    }
}
