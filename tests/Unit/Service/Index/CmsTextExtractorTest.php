<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Index;

use AiChat\Service\Index\CmsTextExtractor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsBlock\CmsBlockEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSection\CmsSectionEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotCollection;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\CmsPageEntity;
use Shopware\Core\Framework\Uuid\Uuid;

#[CoversClass(CmsTextExtractor::class)]
final class CmsTextExtractorTest extends TestCase
{
    public function testExtractsStaticTextSplitsAtHeadingsAndSkipsOtherSlots(): void
    {
        $text = new CmsSlotEntity();
        $text->setUniqueIdentifier(Uuid::randomHex());
        $text->setSlot('content');
        $text->setType('text');
        $text->setConfig(['content' => [
            'value' => '<p>Intro&nbsp;text</p><h2>Versand</h2><p>Wir liefern&nbsp;in 3 Tagen.</p>',
            'source' => 'static',
        ]]);

        $listing = new CmsSlotEntity();
        $listing->setUniqueIdentifier(Uuid::randomHex());
        $listing->setSlot('content');
        $listing->setType('product-listing');

        $mapped = new CmsSlotEntity();
        $mapped->setUniqueIdentifier(Uuid::randomHex());
        $mapped->setSlot('content');
        $mapped->setType('text');
        $mapped->setConfig(['content' => ['value' => 'category.description', 'source' => 'mapped']]);

        $block = new CmsBlockEntity();
        $block->setUniqueIdentifier(Uuid::randomHex());
        $block->setPosition(1);
        $block->setSlots(new CmsSlotCollection([$text, $listing, $mapped]));

        $section = new CmsSectionEntity();
        $section->setUniqueIdentifier(Uuid::randomHex());
        $section->setPosition(1);
        $section->setBlocks(new CmsBlockCollection([$block]));

        $page = new CmsPageEntity();
        $page->setUniqueIdentifier(Uuid::randomHex());
        $page->setSections(new CmsSectionCollection([$section]));

        $sections = (new CmsTextExtractor())->extract($page);

        self::assertCount(2, $sections);
        self::assertSame('', $sections[0]->heading);
        self::assertSame('Intro text', $sections[0]->text);
        self::assertSame('Versand', $sections[1]->heading);
        self::assertSame('Wir liefern in 3 Tagen.', $sections[1]->text);
        self::assertSame('text', $sections[1]->slotType);
    }

    public function testReturnsNothingForPagesWithoutStaticText(): void
    {
        $image = new CmsSlotEntity();
        $image->setUniqueIdentifier(Uuid::randomHex());
        $image->setSlot('content');
        $image->setType('image');

        $block = new CmsBlockEntity();
        $block->setUniqueIdentifier(Uuid::randomHex());
        $block->setPosition(1);
        $block->setSlots(new CmsSlotCollection([$image]));

        $section = new CmsSectionEntity();
        $section->setUniqueIdentifier(Uuid::randomHex());
        $section->setPosition(1);
        $section->setBlocks(new CmsBlockCollection([$block]));

        $page = new CmsPageEntity();
        $page->setUniqueIdentifier(Uuid::randomHex());
        $page->setSections(new CmsSectionCollection([$section]));

        self::assertSame([], (new CmsTextExtractor())->extract($page));
        self::assertSame([], (new CmsTextExtractor())->extract(new CmsPageEntity()));
    }
}
