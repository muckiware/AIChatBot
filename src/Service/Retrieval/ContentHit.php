<?php declare(strict_types=1);

namespace AiChat\Service\Retrieval;

/**
 * One passage found by the content search: document title, link to the source ('' for uploads), section
 * heading and plain text, language of the document (hex id and locale code, e.g. en-GB), score and
 * whether it comes from a fallback language.
 */
final readonly class ContentHit
{
    public function __construct(
        public string $title,
        public string $url,
        public string $heading,
        public string $text,
        public string $languageId,
        public string $language,
        public float $score,
        public bool $fallback,
    ) {
    }

    /**
     * @return array{title: string, url: string, heading: string, text: string, languageId: string, language: string, score: float, fallback: bool}
     */
    public function toArray(int $scorePrecision = 2): array
    {
        return [
            'title' => $this->title,
            'url' => $this->url,
            'heading' => $this->heading,
            'text' => $this->text,
            'languageId' => $this->languageId,
            'language' => $this->language,
            'score' => round($this->score, $scorePrecision),
            'fallback' => $this->fallback,
        ];
    }
}
