<?php declare(strict_types=1);

namespace AiChat\Service\Index;

/** Identifies one ai_chat_document: sales channel, language and source (ids hex). */
final readonly class DocumentScope
{
    public const SOURCE_CMS_PAGE = 'cms_page';
    public const SOURCE_UPLOAD = 'upload';

    public function __construct(
        public string $salesChannelId,
        public string $languageId,
        public string $sourceKey,
        public string $sourceType = self::SOURCE_CMS_PAGE,
    ) {
    }
}
