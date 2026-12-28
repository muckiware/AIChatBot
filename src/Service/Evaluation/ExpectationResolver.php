<?php declare(strict_types=1);

namespace AiChat\Service\Evaluation;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Resolves the expectations of a question set in the shop before a run: product numbers must belong to
 * products (live version), page titles to indexed documents of the sales channel. Returns what is missing,
 * so a run does not start with expectations that can never be met.
 */
final readonly class ExpectationResolver
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param list<EvalQuestion> $questions
     *
     * @return list<string> missing expectations, e.g. "product E2E-X" or "page Versand"
     */
    public function missing(array $questions, string $salesChannelId): array
    {
        $numbers = $this->expectations($questions, EvalQuestionType::Product);
        $titles = $this->expectations($questions, EvalQuestionType::Content);

        $knownNumbers = $numbers === [] ? [] : $this->connection->fetchFirstColumn(
            'SELECT product_number FROM product WHERE product_number IN (:numbers) AND version_id = :version',
            ['numbers' => $numbers, 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['numbers' => ArrayParameterType::STRING]
        );
        $knownTitles = $titles === [] ? [] : $this->connection->fetchFirstColumn(
            'SELECT title FROM ai_chat_document WHERE title IN (:titles) AND sales_channel_id = :salesChannelId AND status = \'indexed\'',
            ['titles' => $titles, 'salesChannelId' => Uuid::fromHexToBytes($salesChannelId)],
            ['titles' => ArrayParameterType::STRING]
        );

        return [
            ...array_map(static fn (string $n): string => 'product ' . $n, array_values(array_diff($numbers, $knownNumbers))),
            ...array_map(static fn (string $t): string => 'page ' . $t, array_values(array_diff($titles, $knownTitles))),
        ];
    }

    /**
     * @param list<EvalQuestion> $questions
     *
     * @return list<string>
     */
    private function expectations(array $questions, EvalQuestionType $type): array
    {
        $values = [];
        foreach ($questions as $question) {
            if ($question->type === $type) {
                array_push($values, ...$question->expect);
            }
        }

        return array_values(array_unique($values));
    }
}
