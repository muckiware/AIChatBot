<?php declare(strict_types=1);

namespace AiChat\Command;

use Symfony\Component\Console\Input\InputInterface;

/** Checked options of ai-chat:eval:run (everything but --sales-channel, see SalesChannelOption). */
final readonly class EvalOptions
{
    public const LANGUAGES = ['de', 'en', 'all'];

    private function __construct(
        public string $file,
        public string $lang,
        public ?int $limit,
        public ?string $out,
        public float $pauseSeconds,
    ) {
    }

    /** @throws \InvalidArgumentException for an invalid option */
    public static function fromInput(InputInterface $input): self
    {
        $lang = $input->getOption('lang');
        if (!\in_array($lang, self::LANGUAGES, true)) {
            throw new \InvalidArgumentException('--lang muss de, en oder all sein.');
        }
        $limit = $input->getOption('limit');
        if ($limit !== null && (!\is_string($limit) || !ctype_digit($limit) || (int) $limit < 1)) {
            throw new \InvalidArgumentException('--limit muss eine ganze Zahl ab 1 sein.');
        }
        $pause = $input->getOption('pause');
        if (!is_numeric($pause) || (float) $pause < 0) {
            throw new \InvalidArgumentException('--pause muss eine Zahl ab 0 sein.');
        }
        $out = $input->getOption('out');

        return new self(
            (string) $input->getArgument('file'),
            $lang,
            $limit === null ? null : (int) $limit,
            \is_string($out) && trim($out) !== '' ? trim($out) : null,
            (float) $pause,
        );
    }
}
