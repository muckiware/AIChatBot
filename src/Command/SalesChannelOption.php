<?php declare(strict_types=1);

namespace AiChat\Command;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/** The mandatory --sales-channel option of the ai-chat commands: hex id of an existing sales channel. */
final readonly class SalesChannelOption
{
    public const NAME = 'sales-channel';

    public function __construct(private Connection $connection)
    {
    }

    public static function configure(Command $command): void
    {
        $command->addOption(self::NAME, null, InputOption::VALUE_REQUIRED, 'Id des Sales Channels (hex, Pflicht)');
    }

    /**
     * @throws \InvalidArgumentException when the option is missing, not a hex id or the sales channel does not exist
     *
     * @return string sales channel id (lower-case hex)
     */
    public function resolve(InputInterface $input): string
    {
        $value = $input->getOption(self::NAME);
        if (!\is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('Die Option --sales-channel=<id> ist Pflicht.');
        }

        return $this->check($value);
    }

    /**
     * The same check for a sales channel id given as argument (e.g. ai-chat:document:remove).
     *
     * @throws \InvalidArgumentException when the value is not a hex id or the sales channel does not exist
     *
     * @return string sales channel id (lower-case hex)
     */
    public function check(mixed $value): string
    {
        if (!\is_string($value)) {
            throw new \InvalidArgumentException('Die Id des Sales Channels fehlt.');
        }
        $salesChannelId = strtolower(trim($value));
        if (!Uuid::isValid($salesChannelId)) {
            throw new \InvalidArgumentException(\sprintf('Ungültige Sales-Channel-Id: %s', $value));
        }
        $exists = $this->connection->fetchOne('SELECT 1 FROM sales_channel WHERE id = ?', [Uuid::fromHexToBytes($salesChannelId)]);
        if ($exists === false) {
            throw new \InvalidArgumentException(\sprintf('Sales Channel %s existiert nicht.', $salesChannelId));
        }

        return $salesChannelId;
    }
}
