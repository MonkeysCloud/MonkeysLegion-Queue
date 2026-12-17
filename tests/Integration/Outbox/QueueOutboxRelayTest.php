<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Tests\Integration\Outbox;

use InvalidArgumentException;
use MonkeysLegion\Database\Connection\ConnectionManager;
use MonkeysLegion\Queue\Contracts\DispatchableJobInterface;
use MonkeysLegion\Queue\Contracts\DurableJobDispatcherInterface;
use MonkeysLegion\Queue\Contracts\ShouldSync;
use MonkeysLegion\Queue\Dispatcher\QueueDispatcher;
use MonkeysLegion\Queue\Driver\DatabaseQueue;
use MonkeysLegion\Queue\Outbox\IdempotentHandler;
use MonkeysLegion\Queue\Outbox\OutboxMessage;
use MonkeysLegion\Queue\Outbox\PdoOutbox;
use MonkeysLegion\Queue\Outbox\QueueOutboxRelay;
use MonkeysLegion\Queue\Tests\Fixtures\ApplyOutboxTestJob;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class QueueOutboxRelayTest extends TestCase
{
    private ?string $database = null;
    private PDO $producer;
    private PDO $queuePdo;
    private PdoOutbox $outbox;
    private PdoOutbox $relayStore;
    private DatabaseQueue $queue;
    private QueueDispatcher $dispatcher;
    private int $now = 100;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite is required.');
        }

        $path = tempnam(sys_get_temp_dir(), 'queue-relay-');
        self::assertIsString($path);
        $this->database = $path;
        $this->producer = new PDO('sqlite:' . $path);
        $schema = file_get_contents(__DIR__ . '/../../../migration/outbox.sql');
        self::assertIsString($schema);
        $this->producer->exec($schema);
        $schema = file_get_contents(__DIR__ . '/../../../migration/queue_jobs.sql');
        self::assertIsString($schema);
        $this->producer->exec(strtr($schema, [
            '{JSON_TYPE}' => 'TEXT', '{FLOAT_TYPE}' => 'REAL', '{IF_NOT_EXISTS}' => 'IF NOT EXISTS',
        ]));
        $this->producer->exec('CREATE TABLE effects (message_id TEXT NOT NULL)');
        $this->outbox = new PdoOutbox($this->producer);
        $this->relayStore = new PdoOutbox(new PDO('sqlite:' . $path), 10, fn (): int => $this->now);

        $manager = ConnectionManager::fromArray(['queue' => ['driver' => 'sqlite', 'file' => $path]]);
        $this->queuePdo = $manager->write()->pdo();
        $this->queue = new DatabaseQueue($manager, ['allowed_job_classes' => [ApplyOutboxTestJob::class]]);
        $this->dispatcher = new QueueDispatcher($this->queue);
    }

    protected function tearDown(): void
    {
        unset($this->dispatcher, $this->queue, $this->outbox, $this->relayStore, $this->producer, $this->queuePdo);
        if ($this->database !== null) {
            unlink($this->database);
        }
    }

    public function testOnlyCommittedMessagesAreEnqueuedAndAcknowledgedAfterQueueCommit(): void
    {
        $message = $this->message();
        $dispatch = $this->createMock(DurableJobDispatcherInterface::class);
        $dispatch->expects(self::once())->method('dispatchDurably')->willReturnCallback(
            function (DispatchableJobInterface $job, string $queue): void {
                self::assertSame('outbox', $queue);
                $this->queuePdo->beginTransaction();
                $this->dispatcher->dispatch($job, $queue);
                self::assertSame(0, $this->readScalar('SELECT COUNT(*) FROM jobs'));
                self::assertNull($this->readScalar('SELECT published_at FROM queue_outbox'));
                self::assertTrue($this->queuePdo->commit());
                self::assertSame(1, $this->readScalar('SELECT COUNT(*) FROM jobs'));
                self::assertNull($this->readScalar('SELECT published_at FROM queue_outbox'));
            },
        );
        $relay = $this->relay($dispatch);

        $this->producer->beginTransaction();
        self::assertTrue($this->outbox->record($message));
        self::assertFalse($relay->relayOne());
        $this->producer->rollBack();
        self::assertFalse($relay->relayOne());
        $this->record($message);

        self::assertTrue($relay->relayOne());
        self::assertSame(100, $this->readScalar('SELECT published_at FROM queue_outbox'));
        self::assertFalse($relay->relayOne());
        self::assertNull($this->queue->pop());
        $queued = $this->queue->pop('outbox');
        self::assertNotNull($queued);
        self::assertNotSame($message->id, $queued->getId());
        self::assertSame(ApplyOutboxTestJob::class, $queued->getData()['job']);
        self::assertSame([
            'messageId' => $message->id, 'topic' => $message->topic, 'body' => $message->payload,
        ], $queued->getData()['payload']);
        $queued->handle();
    }

    public function testRejectedDispatchRemainsPendingUntilLeaseExpires(): void
    {
        $this->record($this->message());
        $failure = new RuntimeException('Queue rejected the job');
        $dispatch = $this->createMock(DurableJobDispatcherInterface::class);
        $dispatch->expects(self::exactly(2))->method('dispatchDurably')->willReturnCallback(
            function (DispatchableJobInterface $job, string $queue) use ($failure): void {
                if ($this->now === 100) {
                    throw $failure;
                }
                $this->dispatcher->dispatch($job, $queue);
            },
        );
        $relay = $this->relay($dispatch);
        $this->assertDispatchFailed($relay, $failure);
        self::assertSame(0, $this->readScalar('SELECT COUNT(*) FROM jobs'));
        $this->now = 109;
        self::assertFalse($relay->relayOne());
        $this->now = 110;
        self::assertTrue($relay->relayOne());
        self::assertSame(110, $this->readScalar('SELECT published_at FROM queue_outbox'));
    }

    public function testUnknownOutcomeCanEnqueueDuplicatesWithTheSameLogicalId(): void
    {
        $message = $this->message();
        $this->record($message);
        $failure = new RuntimeException('Queue confirmation lost after commit');
        $dispatch = $this->createMock(DurableJobDispatcherInterface::class);
        $dispatch->expects(self::exactly(2))->method('dispatchDurably')->willReturnCallback(
            function (DispatchableJobInterface $job, string $queue) use ($failure): void {
                $this->dispatcher->dispatch($job, $queue);
                if ($this->now === 100) {
                    throw $failure;
                }
            },
        );
        $relay = $this->relay($dispatch);
        $this->assertDispatchFailed($relay, $failure);
        self::assertSame(1, $this->readScalar('SELECT COUNT(*) FROM jobs'));
        $this->now = 110;
        self::assertTrue($relay->relayOne());

        $first = $this->queue->pop('outbox');
        $second = $this->queue->pop('outbox');
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($first->getId(), $second->getId());
        self::assertSame($first->getData()['payload'], $second->getData()['payload']);
        $handler = new IdempotentHandler($this->producer);
        $effect = static function (PDO $pdo) use ($message): void {
            $stmt = $pdo->prepare('INSERT INTO effects VALUES (?)');
            $stmt->execute([$message->id]);
        };
        foreach ([$first, $second] as $index => $job) {
            $id = $job->getData()['payload']['messageId'];
            self::assertSame($message->id, $id);
            self::assertSame($index === 0, $handler->run('billing', $id, $effect));
            $this->queue->ack($job);
        }
        self::assertSame(1, $this->readScalar('SELECT COUNT(*) FROM effects'));
        self::assertFalse($relay->relayOne());
    }

    public function testSynchronousJobIsRejectedWithoutDispatchOrAcknowledgment(): void
    {
        $this->record($this->message());
        $dispatch = $this->createMock(DurableJobDispatcherInterface::class);
        $dispatch->expects(self::never())->method('dispatchDurably');
        $job = new class implements DispatchableJobInterface, ShouldSync {
            public function handle(): void
            {
                TestCase::fail('Relay must not run jobs inline.');
            }
        };
        $relay = new QueueOutboxRelay($this->relayStore, $dispatch, static fn (OutboxMessage $message) => $job);
        try {
            $this->expectException(InvalidArgumentException::class);
            $relay->relayOne();
        } finally {
            self::assertNull($this->readScalar('SELECT published_at FROM queue_outbox'));
        }
    }

    private function message(): OutboxMessage
    {
        return new OutboxMessage('orders:1:paid', 'order.paid', '{"order":1}');
    }

    private function record(OutboxMessage $message): void
    {
        $this->producer->beginTransaction();
        self::assertTrue($this->outbox->record($message));
        $this->producer->commit();
    }

    private function relay(DurableJobDispatcherInterface $dispatch): QueueOutboxRelay
    {
        return new QueueOutboxRelay(
            $this->relayStore,
            $dispatch,
            static fn (OutboxMessage $msg) => new ApplyOutboxTestJob($msg->id, $msg->topic, $msg->payload),
            queue: 'outbox',
        );
    }

    private function assertDispatchFailed(QueueOutboxRelay $relay, RuntimeException $expected): void
    {
        try {
            $relay->relayOne();
            self::fail('Dispatch failure must propagate.');
        } catch (RuntimeException $error) {
            self::assertSame($expected, $error);
        }
        self::assertNull($this->readScalar('SELECT published_at FROM queue_outbox'));
    }

    private function readScalar(string $sql): mixed
    {
        $query = $this->producer->query($sql);
        self::assertNotFalse($query);
        return $query->fetchColumn();
    }
}
