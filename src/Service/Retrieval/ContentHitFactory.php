<?php declare(strict_types=1);

namespace AiChat\Service\Retrieval;

use AiChat\Service\Index\DocumentScope;
use AiChat\Service\Tools\CmsPageLinkBuilder;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Turns vector store hits into content hits: link built from the source (CMS page id via
 * CmsPageLinkBuilder, '' for uploads), locale code of the document language.
 */
final class ContentHitFactory
{
    public function __construct(
        private readonly CmsPageLinkBuilder $pageLinks,
        private readonly LanguageLocaleLoader $locales,
    ) {
    }

    /**
     * @param list<VectorHit> $hits
     *
     * @return list<ContentHit> in the given order
     */
    public function create(array $hits, bool $fallback, SalesChannelContext $context): array
    {
        if ($hits === []) {
            return [];
        }

        $links = $this->pageLinks->build(self::pageIds($hits), $context);
        $codes = $this->locales->codes(
            array_values(array_unique(array_map(static fn (VectorHit $hit): string => $hit->languageId, $hits))),
            $context->getContext()
        );

        return array_map(static fn (VectorHit $hit): ContentHit => new ContentHit(
            $hit->title,
            $hit->sourceType === DocumentScope::SOURCE_CMS_PAGE ? ($links[$hit->sourceKey] ?? '') : '',
            $hit->heading,
            $hit->content,
            $hit->languageId,
            $codes[$hit->languageId] ?? '',
            $hit->score,
            $fallback,
        ), $hits);
    }

    /**
     * @param list<VectorHit> $hits
     *
     * @return list<string>
     */
    private static function pageIds(array $hits): array
    {
        $ids = [];
        foreach ($hits as $hit) {
            if ($hit->sourceType === DocumentScope::SOURCE_CMS_PAGE && Uuid::isValid($hit->sourceKey)) {
                $ids[$hit->sourceKey] = $hit->sourceKey;
            }
        }

        return array_values($ids);
    }
}
