<?php declare(strict_types=1);

namespace AiChat\Service\Retrieval;

/** Cosine similarity of two equally long vectors. */
final class Cosine
{
    /**
     * @param list<float> $a
     * @param list<float> $b
     *
     * @throws \InvalidArgumentException when the vectors differ in length
     */
    public static function similarity(array $a, array $b): float
    {
        $count = \count($a);
        if ($count !== \count($b)) {
            throw new \InvalidArgumentException(\sprintf('Vector lengths differ: %d vs. %d.', $count, \count($b)));
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        for ($i = 0; $i < $count; ++$i) {
            $dot += $a[$i] * $b[$i];
            $normA += $a[$i] * $a[$i];
            $normB += $b[$i] * $b[$i];
        }

        if ($normA === 0.0 || $normB === 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }
}
