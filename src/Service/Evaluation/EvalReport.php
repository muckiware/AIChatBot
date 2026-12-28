<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

/**
 * Result of an evaluation run: the JSON document of the result file (head, settings, key figures,
 * protocol per question) and the rows of the terminal table (one row per key figure). The table never
 * shows questions or answers; the file does (it stays local, e.g. under .henry/).
 */
final class EvalReport
{
    private const COLUMNS = ['all', 'type:product', 'type:content', 'type:unanswerable', 'lang:de', 'lang:en'];

    private const ROWS = [
        'questions' => ['Fragen', 'count'],
        'passed' => ['bestanden', 'count'],
        'targetRate' => ['Zielwert (belegt oder korrekt verneint)', 'rate'],
        'productHitRate' => ['Produkt-Treffer', 'rate'],
        'contentHitRate' => ['Inhalts-Treffer', 'rate'],
        'refusalRate' => ['korrekt verneint', 'rate'],
        'firstTextMean' => ['erster Text Ø (s)', 'seconds'],
        'firstTextMax' => ['erster Text max (s)', 'seconds'],
        'totalMean' => ['Gesamtdauer Ø (s)', 'seconds'],
        'totalMax' => ['Gesamtdauer max (s)', 'seconds'],
        'modelCallsMean' => ['Modellaufrufe Ø', 'seconds'],
    ];

    /** @return list<string> */
    public static function headers(): array
    {
        return ['Kennzahl', 'Gesamt', 'product', 'content', 'unanswerable', 'de', 'en'];
    }

    /**
     * @param array<string, array<string, int|float|null>> $metrics
     *
     * @return list<list<string>>
     */
    public static function rows(array $metrics): array
    {
        $rows = [];
        foreach (self::ROWS as $key => [$label, $format]) {
            $row = [$label];
            foreach (self::COLUMNS as $column) {
                $row[] = self::format($metrics[$column][$key] ?? null, $format);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, mixed>                          $head     shop, model, sales channel, options, times
     * @param array<string, int|float|string>               $settings
     * @param array<string, array<string, int|float|null>> $metrics
     * @param list<EvalResult>                              $results
     */
    public static function json(array $head, array $settings, array $metrics, array $results): string
    {
        $document = $head + [
            'settings' => $settings,
            'metrics' => $metrics,
            'targetReached' => EvalMetrics::targetReached($metrics['all'] ?? []),
            'results' => array_map(static fn (EvalResult $result): array => $result->toArray(), $results),
        ];

        return json_encode($document, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR) . "\n";
    }

    private static function format(int|float|null $value, string $format): string
    {
        return match (true) {
            $value === null => '–',
            $format === 'rate' => number_format($value * 100, 1, ',', '') . ' %',
            $format === 'seconds' => number_format((float) $value, 2, ',', ''),
            default => (string) $value,
        };
    }
}
