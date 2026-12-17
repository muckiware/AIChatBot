<?php declare(strict_types=1);

namespace AiChat\Message;

use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

/** Re-index one CMS page for one sales channel (all of its languages). Ids are hex. */
final readonly class IndexPageMessage implements AsyncMessageInterface
{
    public function __construct(
        public string $pageId,
        public string $salesChannelId,
    ) {
    }
}
