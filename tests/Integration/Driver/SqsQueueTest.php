<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Tests\Integration\Driver;

use Aws\Sqs\SqsClient;
use MonkeysLegion\Queue\Dispatcher\QueueDispatcher;
use MonkeysLegion\Queue\Driver\SqsQueue;
use MonkeysLegion\Queue\Factory\QueueFactory;
use MonkeysLegion\Queue\Tests\Fixtures\FailingTestJob;
use MonkeysLegion\Queue\Tests\Fixtures\SqsTestJob;
use MonkeysLegion\Queue\Worker\Worker;
use PHPUnit\Framework\TestCase;

/**
 * Uses a real server that speaks the SQS protocol (ElasticMQ):
 * docker run --rm -p 127.0.0.1:9324:9324 softwaremill/elasticmq-native
 */
final class SqsQueueTest extends TestCase
{
    private SqsClient $client;
    private SqsQueue $queue;
    private string $prefix;

    protected function setUp(): void
    {
        $endpoint = getenv('QUEUE_SQS_ENDPOINT') ?: 'http://127.0.0.1:9324';
        $socket = @fsockopen(
            (string) parse_url($endpoint, PHP_URL_HOST),
            (int) parse_url($endpoint, PHP_URL_PORT),
            $code,
            $message,
            1
        );
        if ($socket === false) {
            self::markTestSkipped('No SQS server on ' . $endpoint);
        }
        fclose($socket);

        $this->prefix = 't' . bin2hex(random_bytes(6));
        $this->client = new SqsClient([
            'region' => 'us-east-1',
            'endpoint' => $endpoint,
            'credentials' => ['key' => 'x', 'secret' => 'x'],
        ]);
        foreach (['default', 'emails', 'failed'] as $name) {
            $this->client->createQueue(['QueueName' => "{$this->prefix}-{$name}"]);
        }

        $queue = (new QueueFactory([
            'default' => 'sqs',
            'settings' => ['queue_prefix' => $this->prefix, 'visibility_timeout' => '30'],
            'stores' => ['sqs' => [
                'endpoint' => $endpoint,
                'key' => 'x',
                'secret' => 'x',
                'token' => 'null',
                'wait_time' => '0',
            ]],
        ]))->make();
        self::assertInstanceOf(SqsQueue::class, $queue);
        $this->queue = $queue;
    }

    protected function tearDown(): void
    {
        if (!isset($this->client)) {
            return;
        }
        foreach ($this->client->listQueues(['QueueNamePrefix' => $this->prefix . '-'])['QueueUrls'] ?? [] as $url) {
            $this->client->deleteQueue(['QueueUrl' => $url]);
        }
    }

    public function testAJobGoesInAndOut(): void
    {
        (new QueueDispatcher($this->queue))->dispatch(new SqsTestJob('ñ'), 'emails');
        self::assertSame(1, $this->queue->count('emails'));
        self::assertNull($this->queue->pop('default'));

        $job = $this->queue->pop('emails');
        self::assertNotNull($job);
        self::assertSame(0, $job->attempts());
        self::assertSame(
            ['ready' => 0, 'processing' => 1, 'delayed' => 0, 'failed' => 0],
            $this->queue->getStats('emails')
        );
        self::assertNull($this->queue->pop('emails'));

        $job->handle();
        self::assertSame('ñ', SqsTestJob::$handled);
        $this->queue->ack($job);
        self::assertSame(0, $this->queue->getStats('emails')['processing']);
    }

    public function testAReleasedJobComesBackWithOneMoreAttempt(): void
    {
        $this->queue->push(['id' => 'job_1', 'job' => 'App\\Job', 'payload' => ['a' => 1]]);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $job = $this->queue->pop();
            self::assertNotNull($job);
            self::assertSame('job_1', $job->getId());
            self::assertSame($attempt, $job->attempts());
            self::assertSame(['a' => 1], $job->getData()['payload']);
            $this->queue->release($job);
        }
    }

    public function testADelayedJobWaits(): void
    {
        $this->queue->later(2, ['job' => 'App\\Job']);
        self::assertNull($this->queue->pop());
        self::assertSame(1, $this->queue->getStats()['delayed']);

        sleep(3);
        self::assertNotNull($this->queue->pop());
    }

    public function testBulkSendsEveryJob(): void
    {
        $this->queue->bulk(array_map(
            static fn(int $i): array => ['id' => "job.{$i}", 'job' => 'App\\Job'],
            range(1, 23)
        ));

        $seen = [];
        while (($job = $this->queue->pop()) !== null) {
            $seen[] = $job->getId();
            $this->queue->ack($job);
        }
        self::assertCount(23, array_unique($seen));
    }

    public function testFailedJobsCanBeReadRetriedAndRemoved(): void
    {
        foreach (['job_aaaaaaaa', 'job_bbbbbbbb', 'job_cccccccc'] as $id) {
            $this->queue->push(['id' => $id, 'job' => FailingTestJob::class], 'emails');
        }
        $worker = new Worker($this->queue, maxTries: 1);
        ob_start();
        while (($job = $this->queue->pop('emails')) !== null) {
            $worker->process($job);
        }
        ob_end_clean();

        self::assertSame(3, $this->queue->countFailed());
        // Reading gives the jobs back, so a second read sees the same.
        self::assertCount(3, $this->queue->getFailed());
        self::assertCount(2, $this->queue->getFailed(2));
        self::assertCount(3, $this->queue->getFailed());

        $found = $this->queue->findJob('job_bbbbbbbb');
        self::assertNotNull($found);
        self::assertArrayHasKey('message', $found->getData()['exception']);

        $this->queue->removeFailedJobs(['job_aaaaaaaa', 'missing']);
        self::assertTrue($this->queue->deleteJob('job_bbbbbbbb'));
        self::assertFalse($this->queue->deleteJob('job_bbbbbbbb'));
        self::assertSame(1, $this->queue->countFailed());

        $this->queue->retryFailed();
        self::assertSame(0, $this->queue->countFailed());
        $job = $this->queue->pop('emails');
        self::assertNotNull($job);
        self::assertSame('job_cccccccc', $job->getId());
        self::assertSame(0, $job->attempts());
        self::assertArrayNotHasKey('exception', $job->getData());
    }

    public function testQueuesAreListedAndCleared(): void
    {
        $this->client->createQueue(['QueueName' => $this->prefix . 'other-app']);
        self::assertEqualsCanonicalizing(['default', 'emails', 'failed'], $this->queue->getQueues());

        $this->queue->push(['job' => 'App\\Job'], 'emails');
        $this->queue->push(['job' => 'App\\Job']);
        $this->queue->clear('emails');
        self::assertSame(0, $this->queue->count('emails'));
        self::assertSame(1, $this->queue->count());

        $this->queue->purge();
        self::assertSame(0, $this->queue->count());
        $this->client->deleteQueue([
            'QueueUrl' => $this->client->getQueueUrl(['QueueName' => $this->prefix . 'other-app'])['QueueUrl'],
        ]);
    }

    public function testAFifoQueueKeepsTheOrder(): void
    {
        $this->client->createQueue([
            'QueueName' => "{$this->prefix}-orders.fifo",
            'Attributes' => ['FifoQueue' => 'true'],
        ]);
        foreach (['job_1', 'job_2', 'job_2', 'job_3'] as $id) {
            $this->queue->push(['id' => $id, 'job' => 'App\\Job'], 'orders.fifo');
        }

        $seen = [];
        while (($job = $this->queue->pop('orders.fifo')) !== null) {
            $seen[] = $job->getId();
            $this->queue->ack($job);
        }
        self::assertSame(['job_1', 'job_2', 'job_3'], $seen);
    }

    public function testAMissingQueueIsNamed(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("The SQS queue '{$this->prefix}-nope' does not exist");
        $this->queue->push(['job' => 'App\\Job'], 'nope');
    }
}
