<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Tests\Integration\Workflow;

use MonkeysLegion\Queue\Driver\DatabaseQueue;
use MonkeysLegion\Queue\Driver\RedisQueue;
use MonkeysLegion\Queue\Contracts\JobInterface;
use MonkeysLegion\Queue\Worker\Worker;
use MonkeysLegion\Queue\Tests\Fixtures\SqliteDatabase;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use MonkeysLegion\Queue\Tests\Fixtures\SuccessfulTestJob;
use MonkeysLegion\Queue\Tests\Fixtures\FailingTestJob;
use Redis;
use RedisException;

class WorkflowTest extends TestCase
{
    private const string REDIS_PREFIX = 'workflow_test:';

    private ?Redis $redis = null;

    protected function tearDown(): void
    {
        if ($this->redis !== null) {
            try {
                $this->cleanupRedis($this->redis);
            } finally {
                $this->redis->close();
            }
        }
    }

    public static function driverProvider(): iterable
    {
        yield 'database' => ['database'];
        yield 'redis' => ['redis'];
    }

    private function databaseQueue(): DatabaseQueue
    {
        $manager = SqliteDatabase::inMemory();
        $pdo = $manager->connection()->pdo();

        $pdo->exec("
            CREATE TABLE jobs (
                id VARCHAR(64) PRIMARY KEY,
                queue VARCHAR(64) NOT NULL DEFAULT 'default',
                job VARCHAR(255) NOT NULL,
                payload TEXT NOT NULL,
                attempts INT NOT NULL DEFAULT 0,
                created_at DOUBLE NOT NULL,
                available_at DOUBLE NULL,
                reserved_at DOUBLE NULL,
                failed_at DOUBLE NULL
            );
        ");

        $pdo->exec("
            CREATE TABLE failed_jobs (
                id VARCHAR(64) PRIMARY KEY,
                job VARCHAR(255) NOT NULL,
                payload TEXT NOT NULL,
                original_queue VARCHAR(64) NOT NULL DEFAULT 'default',
                attempts INT NOT NULL DEFAULT 0,
                exception TEXT NULL,
                failed_at DOUBLE NOT NULL,
                created_at DOUBLE NULL
            );
        ");

        return new DatabaseQueue($manager);
    }

    private function redisQueue(): RedisQueue
    {
        if (!extension_loaded('redis')) {
            self::markTestSkipped('Redis extension not loaded');
        }

        $redis = new Redis();
        try {
            if (!$redis->connect('127.0.0.1', 6379) || !$redis->select(15)) {
                self::markTestSkipped('Redis test database not available');
            }
        } catch (RedisException $e) {
            self::markTestSkipped('Redis server not available: ' . $e->getMessage());
        }

        $this->redis = $redis;
        $this->cleanupRedis($redis);

        return new RedisQueue($redis, ['queue_prefix' => self::REDIS_PREFIX]);
    }

    private function cleanupRedis(Redis $redis): void
    {
        $keys = $redis->keys(self::REDIS_PREFIX . '*');
        if (!empty($keys)) {
            $redis->del($keys);
        }
    }

    #[DataProvider('driverProvider')]
    public function testWorkflowSuccessAndFailure(string $driver): void
    {
        $queue = match ($driver) {
            'database' => $this->databaseQueue(),
            'redis' => $this->redisQueue(),
        };

        // Test successful job
        SuccessfulTestJob::$handled = false;

        $queue->push([
            'job' => SuccessfulTestJob::class,
            'payload' => []
        ]);

        $worker = new Worker($queue, sleep: 0, maxTries: 2, memory: 128, timeout: 5);

        $job = $queue->pop();
        $this->assertInstanceOf(JobInterface::class, $job);

        $this->expectOutputRegex('/Processing/');
        $worker->process($job);
        $this->assertTrue(SuccessfulTestJob::$handled);

        // Test failing job
        FailingTestJob::$attempted = false;

        $queue->push([
            'job' => FailingTestJob::class,
            'payload' => []
        ]);

        $failingJob = $queue->pop();
        $this->assertInstanceOf(JobInterface::class, $failingJob);

        try {
            $worker->process($failingJob);
        } catch (\Exception $e) {
            // Expected to fail
        }

        $this->assertTrue(FailingTestJob::$attempted);
    }
}
