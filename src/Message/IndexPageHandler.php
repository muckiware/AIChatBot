<?php declare(strict_types=1);

namespace AiChat\Message;

use AiChat\Service\Index\PageIndexer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class IndexPageHandler
{
    public function __construct(private PageIndexer $indexer)
    {
    }

    public function __invoke(IndexPageMessage $message): void
    {
        $this->indexer->index($message->pageId, $message->salesChannelId);
    }
}
