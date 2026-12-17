<?php declare(strict_types=1);

namespace AiChat\Subscriber;

use AiChat\Message\IndexPageMessage;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues one IndexPageMessage per (affected CMS page, active sales channel) when CMS
 * pages, sections, blocks or slots are written in the live version.
 */
final readonly class CmsWrittenSubscriber implements EventSubscriberInterface
{
    /** Entity name => path from cms_page to the entity id (slot → block → section → page). */
    private const PATHS = [
        'cms_section' => 'sections.id',
        'cms_block' => 'sections.blocks.id',
        'cms_slot' => 'sections.blocks.slots.id',
    ];

    public function __construct(
        private EntityRepository $cmsPageRepository,
        private EntityRepository $salesChannelRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [EntityWrittenContainerEvent::class => 'onEntityWritten'];
    }

    public function onEntityWritten(EntityWrittenContainerEvent $event): void
    {
        if ($event->getContext()->getVersionId() !== Defaults::LIVE_VERSION) {
            return;
        }

        $context = Context::createDefaultContext();
        $pageIds = $this->affectedPageIds($event, $context);
        if ($pageIds === []) {
            return;
        }

        $activeChannels = (new Criteria())->addFilter(new EqualsFilter('active', true));
        // 6.6 types getIds() as list<string>|list<array<string, string>> (mapping tables); sales_channel ids are strings.
        $salesChannelIds = array_unique(array_filter(
            $this->salesChannelRepository->searchIds($activeChannels, $context)->getIds(),
            \is_string(...),
        ));
        foreach ($pageIds as $pageId) {
            foreach ($salesChannelIds as $salesChannelId) {
                $this->messageBus->dispatch(new IndexPageMessage($pageId, $salesChannelId));
            }
        }
    }

    /** @return list<string> unique page ids (hex) */
    private function affectedPageIds(EntityWrittenContainerEvent $event, Context $context): array
    {
        // Pages are taken as written (also deletions, so the indexer removes orphans).
        $pageIds = self::ids($event->getPrimaryKeys('cms_page'));

        $filters = [];
        foreach (self::PATHS as $entity => $path) {
            $ids = self::ids($event->getPrimaryKeys($entity));
            if ($ids !== []) {
                $filters[] = new EqualsAnyFilter($path, $ids);
            }
        }
        if ($filters !== []) {
            $criteria = (new Criteria())->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, $filters));
            array_push($pageIds, ...self::ids($this->cmsPageRepository->searchIds($criteria, $context)->getIds()));
        }

        return array_values(array_unique($pageIds));
    }

    /**
     * @param array<mixed> $primaryKeys
     *
     * @return list<string>
     */
    private static function ids(array $primaryKeys): array
    {
        $ids = [];
        foreach ($primaryKeys as $key) {
            $id = \is_array($key) ? ($key['id'] ?? null) : $key;
            if (\is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
