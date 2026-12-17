<?php declare(strict_types=1);

namespace AiChat\Tests\Unit\Service\Index;

use AiChat\Service\Index\Chunk;
use AiChat\Service\Index\Chunker;
use AiChat\Service\Index\ExtractedSection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Chunker::class)]
final class ChunkerTest extends TestCase
{
    public function testShortParagraphStaysOneChunkWithHeadingAsMetadata(): void
    {
        $section = new ExtractedSection('Versand', 'Wir liefern in 3 Tagen.', 'text', 1, 1);

        $chunks = (new Chunker())->chunk($section);

        self::assertCount(1, $chunks);
        self::assertInstanceOf(Chunk::class, $chunks[0]);
        self::assertSame('Wir liefern in 3 Tagen.', $chunks[0]->content);
        self::assertSame('Versand', $chunks[0]->heading);
        self::assertSame(0, $chunks[0]->position);
        self::assertSame(6, $chunks[0]->tokenEstimate);
    }

    public function testLongTextIsSplitAtParagraphsWithOverlapWithinLimit(): void
    {
        $paragraph = str_repeat('abcde ', 200); // 1.200 Zeichen
        $section = new ExtractedSection('FAQ', implode("\n\n", [$paragraph, $paragraph, $paragraph]), 'text', 1, 1);

        $chunks = (new Chunker())->chunk($section);

        self::assertCount(2, $chunks);
        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(Chunker::MAX_CHARS, \strlen($chunk->content));
            self::assertSame('FAQ', $chunk->heading);
            self::assertStringNotContainsString('FAQ', $chunk->content);
        }
        self::assertSame(0, $chunks[0]->position);
        self::assertSame(1, $chunks[1]->position);
        self::assertStringStartsWith(substr($chunks[0]->content, -Chunker::OVERLAP_CHARS, 10), $chunks[1]->content);
    }

    public function testVeryLongParagraphIsCutIntoBoundedPieces(): void
    {
        $section = new ExtractedSection('', str_repeat('x', 6000), 'text', 1, 1);

        $chunks = (new Chunker())->chunk($section);

        self::assertCount(3, $chunks);
        foreach ($chunks as $chunk) {
            self::assertLessThanOrEqual(Chunker::MAX_CHARS, \strlen($chunk->content));
            self::assertGreaterThan(0, $chunk->tokenEstimate);
        }
    }
}
