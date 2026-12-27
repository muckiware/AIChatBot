<?php declare(strict_types=1);

namespace AiChat\Tests\Integration\ScheduledTask;

use AiChat\ScheduledTask\RetentionTask;
use AiChat\ScheduledTask\RetentionTaskHandler;
use AiChat\Service\Logging\RetentionCleaner;
use AiChat\Service\Logging\RetentionCleanerInterface;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Registry\TaskRegistry;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * Task 4.5: the daily retention task runs the cleaner and is rescheduled afterwards, like the
 * index refresh task.
 */
#[CoversClass(RetentionTask::class)]
#[CoversClass(RetentionTaskHandler::class)]
final class RetentionTaskHandlerTest extends TestCase
{
    use KernelTestBehaviour;

    /** 6.7 only: executes the handler and persists the schedule (6.6 does it inside the handler). */
    private const EXECUTOR = 'Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskExecutor';

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
    }

    public function testTaskIstMitNameUndTaeglichemIntervallRegistriert(): void
    {
        self::assertSame('aichat.retention', RetentionTask::getTaskName());
        self::assertSame(86400, RetentionTask::getDefaultInterval(), 'Die Aufgabe läuft täglich.');

        $this->registerTasks();

        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM scheduled_task WHERE name = ?',
            [RetentionTask::getTaskName()]
        ), 'Die Aufgabe muss in scheduled_task eingetragen sein.');
        self::assertInstanceOf(
            RetentionTaskHandler::class,
            self::getContainer()->get(RetentionTaskHandler::class),
            'Der Handler muss im Container registriert sein.'
        );
        self::assertInstanceOf(
            RetentionCleaner::class,
            self::getContainer()->get(RetentionCleanerInterface::class),
            'Der Handler bekommt den Bereiniger über das Interface.'
        );
    }

    public function testRunRuftDenBereinigerAuf(): void
    {
        $cleaner = new RecordingRetentionCleaner();

        $this->handler($cleaner)->run();

        self::assertSame(1, $cleaner->runs, 'Ein Lauf der Aufgabe ruft den Bereiniger genau einmal auf.');
    }

    public function testGeplanteAufgabeLaeuftUndWirdNeuEingeplant(): void
    {
        $this->registerTasks();
        $taskId = (string) $this->connection->fetchOne(
            'SELECT LOWER(HEX(id)) FROM scheduled_task WHERE name = ?',
            [RetentionTask::getTaskName()]
        );
        $this->repository()->update([['id' => $taskId, 'status' => 'queued']], Context::createDefaultContext());
        $cleaner = new RecordingRetentionCleaner();
        $task = new RetentionTask();
        $task->setTaskId($taskId);

        ($this->handler($cleaner))($task);

        self::assertSame(1, $cleaner->runs, 'Die geplante Aufgabe ruft den Bereiniger auf.');
        $row = $this->connection->fetchAssociative(
            'SELECT status, last_execution_time FROM scheduled_task WHERE id = UNHEX(?)',
            [$taskId]
        );
        self::assertIsArray($row);
        self::assertSame('scheduled', $row['status'], 'Nach dem Lauf ist die Aufgabe wieder eingeplant.');
        self::assertNotNull($row['last_execution_time'], 'Der Zeitpunkt des Laufs wird gespeichert.');
    }

    private function handler(RetentionCleanerInterface $cleaner): RetentionTaskHandler
    {
        $handler = new RetentionTaskHandler($this->repository(), new NullLogger(), $cleaner);
        $container = self::getContainer();
        if (method_exists($handler, 'setScheduledTaskExecutor') && $container->has(self::EXECUTOR)) {
            $handler->setScheduledTaskExecutor($container->get(self::EXECUTOR));
        }

        return $handler;
    }

    private function registerTasks(): void
    {
        $registry = self::getContainer()->get(TaskRegistry::class);
        self::assertInstanceOf(TaskRegistry::class, $registry);
        $registry->registerTasks();
    }

    private function repository(): EntityRepository
    {
        $repository = self::getContainer()->get('scheduled_task.repository');
        self::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
