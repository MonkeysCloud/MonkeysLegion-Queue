<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Tests\Live\Outbox;

use MonkeysLegion\Queue\Contracts\DispatchableJobInterface;
use MonkeysLegion\Queue\Contracts\DurableJobDispatcherInterface;
use MonkeysLegion\Queue\Dispatcher\QueueDispatcher;
use MonkeysLegion\Queue\Driver\RedisQueue;
use MonkeysLegion\Queue\Job\Job;
use MonkeysLegion\Queue\Outbox\IdempotentHandler;
use MonkeysLegion\Queue\Outbox\OutboxMessage;
use MonkeysLegion\Queue\Outbox\PdoOutbox;
use MonkeysLegion\Queue\Outbox\QueueOutboxRelay;
use MonkeysLegion\Queue\Tests\Fixtures\ApplyOutboxTestJob;
use PDO;
use PHPUnit\Framework\TestCase;
use Redis;
use ReflectionClass;
use RuntimeException;

final class PostgresRedisOutboxTest extends TestCase
{
    public function testCommitConfirmationLeaseRetryAndDuplicateDelivery(): void
    {
        require_once __DIR__ . '/../../Fixtures/ApplyOutboxTestJob.php';
        $dsn = self::setting('QUEUE_OUTBOX_PG_DSN');
        self::assertStringStartsWith('pgsql:', $dsn);
        $redis = new Redis();
        self::assertTrue($redis->connect(
            self::setting('QUEUE_OUTBOX_REDIS_HOST'),
            (int) self::setting('QUEUE_OUTBOX_REDIS_PORT'),
            3.0,
            read_timeout: 5.0,
        ));
        self::assertSame(['appendonly' => 'yes'], $redis->config('GET', 'appendonly'));

        $producer = new PDO($dsn);
        $relayDb = new PDO($dsn);
        $consumer = new PDO($dsn);
        $scope = 'queue_c1_' . bin2hex(random_bytes(8));
        $queueKey = $scope . ':outbox';
        $producer->exec("CREATE SCHEMA {$scope}");
        try {
            foreach ([$producer, $relayDb, $consumer] as $pdo) {
                // Exclude public: a missing test table should never resolve to an existing application table.
                $pdo->exec("SET search_path TO {$scope}");
            }
            $source = (new ReflectionClass(PdoOutbox::class))->getFileName();
            self::assertIsString($source);
            $migration = file_get_contents(dirname($source, 3) . '/migration/outbox.sql');
            self::assertIsString($migration);
            $producer->exec($migration);
            $producer->exec('CREATE TABLE orders (id INT PRIMARY KEY)');
            $consumer->exec('CREATE TABLE effects (message_id TEXT NOT NULL)');

            $this->exercise($producer, $relayDb, $consumer, $redis, $scope, $queueKey);
        } finally {
            if ($producer->inTransaction()) {
                $producer->rollBack();
            }
            $producer->exec("DROP SCHEMA {$scope} CASCADE");
        }
    }

    private function exercise(
        PDO $producer,
        PDO $relayDb,
        PDO $consumer,
        Redis $redis,
        string $scope,
        string $queueKey,
    ): void {
        $queue = new RedisQueue($redis, ['queue_prefix' => $scope]);
        try {
            $now = 100;
            $expectedFailure = new RuntimeException('Simulated lost confirmation after Redis AOF fsync');
            $transport = $this->createMock(DurableJobDispatcherInterface::class);
            $dispatcher = new QueueDispatcher($queue);
            $attempt = 0;
            $transport->expects(self::exactly(2))->method('dispatchDurably')->willReturnCallback(
                static function (
                    DispatchableJobInterface $job,
                    string $name,
                ) use (
                    $dispatcher,
                    $redis,
                    $consumer,
                    $expectedFailure,
                    &$attempt,
                ): void {
                    self::assertSame('outbox', $name);
                    $dispatcher->dispatch($job, $name);
                    // Same connection as LPUSH. WAIT alone would not confirm persistence.
                    self::assertSame([1, 0], $redis->rawCommand('WAITAOF', '1', '0', '3000'));
                    self::assertNull(self::scalar($consumer, 'SELECT published_at FROM queue_outbox'));
                    if (++$attempt === 1) {
                        throw $expectedFailure;
                    }
                },
            );
            $clock = static function () use (&$now): int {
                return $now;
            };
            $relay = new QueueOutboxRelay(
                new PdoOutbox($relayDb, 10, $clock),
                $transport,
                static fn (OutboxMessage $msg) => new ApplyOutboxTestJob($msg->id, $msg->topic, $msg->payload),
                queue: 'outbox',
            );
            $outbox = new PdoOutbox($producer);
            $message = new OutboxMessage('orders:1:paid', 'order.paid', '{"id":1}');

            $producer->beginTransaction();
            $producer->exec('INSERT INTO orders VALUES (1)');
            self::assertTrue($outbox->record($message));
            self::assertFalse($relay->relayOne());
            self::assertSame(0, $redis->lLen($queueKey));
            $producer->rollBack();
            self::assertSame(0, (int) self::scalar($consumer, 'SELECT COUNT(*) FROM orders'));
            self::assertSame(0, (int) self::scalar($consumer, 'SELECT COUNT(*) FROM queue_outbox'));
            self::assertFalse($relay->relayOne());

            $producer->beginTransaction();
            $producer->exec('INSERT INTO orders VALUES (1)');
            self::assertTrue($outbox->record($message));
            $producer->commit();
            self::assertSame(1, (int) self::scalar($consumer, 'SELECT COUNT(*) FROM orders'));

            try {
                $relay->relayOne();
                self::fail('The ambiguous transport outcome must propagate.');
            } catch (RuntimeException $caught) {
                self::assertSame($expectedFailure, $caught);
            }
            self::assertNull(self::scalar($consumer, 'SELECT published_at FROM queue_outbox'));
            self::assertSame(1, $redis->lLen($queueKey));
            $now = 109;
            self::assertFalse($relay->relayOne());
            $now = 110;
            self::assertTrue($relay->relayOne());
            self::assertSame(110, (int) self::scalar($consumer, 'SELECT published_at FROM queue_outbox'));
            self::assertNull(self::scalar($consumer, 'SELECT lease_token FROM queue_outbox'));
            self::assertFalse($relay->relayOne());
            self::assertSame(2, $redis->lLen($queueKey));

            $handler = new IdempotentHandler($consumer);
            $ids = [];
            foreach ([true, false] as $shouldApply) {
                $job = $queue->pop('outbox');
                self::assertInstanceOf(Job::class, $job);
                $ids[] = $job->getId();
                self::assertSame(ApplyOutboxTestJob::class, $job->getData()['job']);
                $payload = $job->getData()['payload'];
                self::assertSame([
                    'messageId' => $message->id, 'topic' => $message->topic, 'body' => $message->payload,
                ], $payload);
                self::assertSame($shouldApply, $handler->run('billing', $payload['messageId'], static function (
                    PDO $db,
                ) use ($message): void {
                    $db->prepare('INSERT INTO effects VALUES (?)')->execute([$message->id]);
                }));
                $queue->ack($job);
            }
            self::assertNotSame($ids[0], $ids[1]);
            self::assertSame(1, (int) self::scalar($producer, 'SELECT COUNT(*) FROM queue_outbox_consumed'));
            self::assertSame($message->id, self::scalar($producer, 'SELECT message_id FROM effects'));
            self::assertSame(1, (int) self::scalar($producer, 'SELECT COUNT(*) FROM effects'));
            self::assertNull($queue->pop('outbox'));
            self::assertSame(0, $redis->lLen($queueKey . ':processing'));
        } finally {
            $redis->del($queueKey, $queueKey . ':processing');
        }
    }

    private static function setting(string $name): string
    {
        $value = getenv($name);
        self::assertIsString($value, "Set {$name} for the disposable services; see outbox.md.");
        self::assertNotSame('', $value);
        return $value;
    }

    private static function scalar(PDO $pdo, string $sql): mixed
    {
        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);
        return $stmt->fetchColumn();
    }
}
