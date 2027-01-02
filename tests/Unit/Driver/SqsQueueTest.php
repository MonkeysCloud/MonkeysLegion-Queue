<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Tests\Unit\Driver;

use Aws\Command;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\Sqs\SqsClient;
use MonkeysLegion\DI\Container;
use MonkeysLegion\Queue\Batch\BatchRepository;
use MonkeysLegion\Queue\Driver\SqsQueue;
use MonkeysLegion\Queue\Events\QueueEventDispatcher;
use MonkeysLegion\Queue\Job\Job;
use MonkeysLegion\Queue\RateLimiter\RateLimiterInterface;
use MonkeysLegion\Queue\Tests\Fixtures\FailingTestJob;
use MonkeysLegion\Queue\Tests\Fixtures\SuccessfulTestJob;
use MonkeysLegion\Queue\Worker\Worker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the driver sends to SQS. tests/Integration/Driver/SqsQueueTest.php uses a real server. */
final class SqsQueueTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>}> */
    private array $calls = [];

    public function testAJobIsSentToThePrefixedQueue(): void
    {
        $this->queue()->push(['id' => 'job_1', 'job' => 'App\\Job', 'payload' => ['ñ' => "a\0b"]], 'emails');

        self::assertSame('SendMessage', $this->calls[0][0]);
        self::assertSame('https://sqs.test/1/ml_queue-emails', $this->calls[0][1]['QueueUrl']);
        self::assertArrayNotHasKey('DelaySeconds', $this->calls[0][1]);
        self::assertArrayNotHasKey('MessageGroupId', $this->calls[0][1]);
        // SQS refuses most control characters, so the body must be plain ASCII.
        self::assertMatchesRegularExpression('/^[\x20-\x7e]+$/', $this->body(0));
        self::assertSame(['ñ' => "a\0b"], $this->job(0)['payload']);
    }

    public function testBinaryTextThatJsonCannotHoldGivesAClearError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Job job_1 cannot be stored');
        $this->queue()->push(['id' => 'job_1', 'job' => 'App\\Job', 'payload' => ["\xff"]]);
    }

    public function testADelayUpTo15MinutesIsLeftToSqs(): void
    {
        $this->queue()->later(900, ['job' => 'App\\Job']);

        self::assertSame(900, $this->calls[0][1]['DelaySeconds']);
        self::assertArrayNotHasKey('available_at', $this->job(0));
    }

    public function testALongerDelayIsSentAgainUntilItIsDue(): void
    {
        $this->queue()->later(1_000, ['id' => 'job_1', 'job' => 'App\\Job']);
        self::assertSame(900, $this->calls[0][1]['DelaySeconds']);
        $availableAt = $this->job(0)['available_at'];
        self::assertEqualsWithDelta(microtime(true) + 1_000, $availableAt, 5);

        // 900 seconds later there are 100 left.
        $message = $this->received(['id' => 'job_1', 'job' => 'App\\Job', 'available_at' => microtime(true) + 100]);
        $this->calls = [];
        self::assertNull($this->queue($message, new Result([]), new Result([]), new Result([]))->pop());

        self::assertSame(
            ['ReceiveMessage', 'SendMessage', 'DeleteMessage', 'ReceiveMessage'],
            array_column($this->calls, 0)
        );
        self::assertEqualsWithDelta(100, $this->calls[1][1]['DelaySeconds'], 1);
        self::assertArrayNotHasKey('available_at', $this->job(1));
        self::assertSame('receipt-1', $this->calls[2][1]['ReceiptHandle']);
    }

    public function testAFifoQueueGetsAGroupAndRejectsADelay(): void
    {
        $queue = $this->queue();
        $queue->push(['id' => 'job_1', 'job' => 'App\\Job', 'message_group' => 'customer-7'], 'orders.fifo');
        $queue->push(['id' => 'job_1', 'job' => 'App\\Job'], 'orders.fifo');
        $queue->push(['id' => 'job_1', 'job' => 'App\\Job', 'retried_at' => 5.0], 'orders.fifo');

        self::assertSame('customer-7', $this->calls[0][1]['MessageGroupId']);
        self::assertSame('default', $this->calls[1][1]['MessageGroupId']);
        // The same job twice is a duplicate; a retry by hand is not.
        self::assertSame(
            $this->calls[0][1]['MessageDeduplicationId'],
            $this->calls[1][1]['MessageDeduplicationId']
        );
        self::assertNotSame(
            $this->calls[1][1]['MessageDeduplicationId'],
            $this->calls[2][1]['MessageDeduplicationId']
        );

        $this->expectException(\InvalidArgumentException::class);
        $queue->later(5, ['job' => 'App\\Job'], 'orders.fifo');
    }

    public function testBulkSplitsByCountAndBySize(): void
    {
        $jobs = array_fill(0, 12, ['id' => 'same', 'job' => 'App\\Job']);
        $jobs[] = ['job' => 'App\\Job', 'payload' => [str_repeat('x', 200_000)]];
        $jobs[] = ['job' => 'App\\Job', 'payload' => [str_repeat('x', 200_000)]];
        $this->queue()->bulk($jobs);

        self::assertSame(
            [10, 3, 1],
            array_map(static fn(array $call): int => count($call[1]['Entries']), $this->calls)
        );
    }

    public function testBulkNamesTheJobsThatSqsRefused(): void
    {
        $queue = $this->queue(new Result(['Failed' => [['Id' => '1', 'Code' => 'InternalError']]]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SQS did not accept these jobs: job_b (InternalError)');
        $queue->bulk([['id' => 'job_a', 'job' => 'J'], ['id' => 'job_b', 'job' => 'J']]);
    }

    public function testReceivesCountAsAttempts(): void
    {
        $queue = $this->queue($this->received(['id' => 'job_1', 'job' => 'App\\Job', 'attempts' => 1], 3));
        $job = $queue->pop('emails');

        self::assertNotNull($job);
        self::assertSame(3, $job->attempts());
        self::assertSame('emails', $job->getData()['queue']);
        self::assertSame(300, $this->calls[0][1]['VisibilityTimeout']);

        $queue->release($job, 50_000);
        self::assertSame('ChangeMessageVisibility', $this->calls[1][0]);
        self::assertSame(43_200, $this->calls[1][1]['VisibilityTimeout']);

        $queue->ack($job);
        self::assertSame('DeleteMessage', $this->calls[2][0]);
    }

    public function testAForeignMessageIsNotDeleted(): void
    {
        $foreign = new Result(['Messages' => [['ReceiptHandle' => 'x', 'Body' => 'hello']]]);

        self::assertNull($this->queue($foreign, new Result([]))->pop());
        self::assertSame(['ReceiveMessage', 'ReceiveMessage'], array_column($this->calls, 0));
    }

    #[DataProvider('expiredCodes')]
    public function testReleasingAJobThatIsAlreadyBackIsFine(string $code): void
    {
        $queue = $this->queue(
            $this->received(['id' => 'job_1', 'job' => 'App\\Job']),
            new AwsException('gone', new Command('x'), ['code' => $code])
        );
        $job = $queue->pop();
        self::assertNotNull($job);
        $queue->release($job);
        self::assertCount(2, $this->calls);
    }

    /** @return iterable<array{string}> */
    public static function expiredCodes(): iterable
    {
        yield ['MessageNotInflight'];
        yield ['AWS.SimpleQueueService.MessageNotInflight'];
    }

    public function testAMissingQueueIsNamed(): void
    {
        $queue = $this->queue(new AwsException('x', new Command('x'), ['code' => 'QueueDoesNotExist']));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("The SQS queue 'ml_queue-emails' does not exist.");
        $queue->push(['job' => 'App\\Job'], 'emails');
    }

    #[DataProvider('badNames')]
    public function testAnInvalidNameIsRejected(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->queue()->push(['job' => 'App\\Job'], $name);
    }

    /** @return iterable<array{string}> */
    public static function badNames(): iterable
    {
        yield ['a/b'];
        yield ['../other'];
        yield ["a\n"];
        yield [str_repeat('a', 80)];
    }

    public function testAFailedJobKeepsItsDataAndAShortError(): void
    {
        $queue = $this->queue($this->received(['id' => 'job_1', 'job' => 'App\\Job', 'batch_id' => 'b1']));
        $job = $queue->pop('emails');
        self::assertNotNull($job);
        $queue->fail($job, new \RuntimeException(str_repeat('é', 400_000) . "\xff"));

        self::assertSame('https://sqs.test/1/ml_queue-failed', $this->calls[1][1]['QueueUrl']);
        self::assertLessThan(100_000, strlen($this->body(1)));
        $failed = $this->job(1);
        self::assertSame('emails', $failed['queue']);
        self::assertSame('b1', $failed['batch_id']);
        self::assertArrayNotHasKey('_sqs_receipt', $failed);
    }

    /** If the failed queue cannot be reached, the job must not disappear. */
    public function testTheWorkerStoresTheFailureBeforeItDeletesTheJob(): void
    {
        $queue = $this->queue($this->received(['id' => 'job_12345678', 'job' => FailingTestJob::class]));
        $job = $queue->pop();
        self::assertNotNull($job);

        $container = new Container();
        foreach ([BatchRepository::class, QueueEventDispatcher::class, RateLimiterInterface::class] as $optional) {
            $container->set($optional, static fn(): mixed => null);
        }
        Container::setInstance($container);

        ob_start();
        new Worker($queue, maxTries: 1)->process($job);
        ob_end_clean();

        self::assertSame(['ReceiveMessage', 'SendMessage', 'DeleteMessage'], array_column($this->calls, 0));
    }

    public function testAChainContinuesOnSqs(): void
    {
        $queue = $this->queue($this->received([
            'id' => 'job_12345678',
            'job' => SuccessfulTestJob::class,
            'chain' => [['job' => 'App\\Next', 'payload' => []]],
            'chain_queue' => 'files',
        ]));
        $job = $queue->pop();
        self::assertNotNull($job);
        $job->handle();

        self::assertSame('https://sqs.test/1/ml_queue-files', $this->calls[1][1]['QueueUrl']);
        self::assertSame('App\\Next', $this->job(1)['job']);
    }

    /** Without a prefix, a purge must not touch other queues of the AWS account. */
    public function testPurgeWithoutAPrefixOnlyClearsItsOwnQueues(): void
    {
        $this->queueWith(['queue_prefix' => ''])->purge();

        self::assertSame(['PurgeQueue', 'PurgeQueue'], array_column($this->calls, 0));
        self::assertSame(
            ['https://sqs.test/1/default', 'https://sqs.test/1/failed'],
            array_map(static fn(array $call): mixed => $call[1]['QueueUrl'], $this->calls)
        );
    }

    public function testWaitingJobsCannotBeMoved(): void
    {
        $this->expectException(\LogicException::class);
        $this->queue()->moveJobToQueue('job_1', 'a', 'b');
    }

    public function testAJobFromElsewhereCannotBeAcknowledged(): void
    {
        $queue = $this->queue();
        $this->expectException(\LogicException::class);
        $queue->ack(new Job(['id' => 'job_1'], $queue));
    }

    // ── Helpers ────────────────────────────────────────────────

    /** @param Result<string, mixed>|AwsException ...$answers The rest are empty answers. */
    private function queue(Result|AwsException ...$answers): SqsQueue
    {
        return $this->queueWith([], ...$answers);
    }

    /**
     * @param array<string, mixed>               $config
     * @param Result<string, mixed>|AwsException ...$answers
     */
    private function queueWith(array $config, Result|AwsException ...$answers): SqsQueue
    {
        $mock = new MockHandler([...array_values($answers), ...array_fill(0, 10, new Result([]))]);
        $client = new SqsClient([
            'region' => 'us-east-1',
            'credentials' => ['key' => 'k', 'secret' => 's'],
            'handler' => function (CommandInterface $command, mixed $request) use ($mock): mixed {
                $this->calls[] = [$command->getName(), $command->toArray()];
                return $mock($command, $request);
            },
        ]);

        return new SqsQueue($client, ['url_prefix' => 'https://sqs.test/1/', 'wait_time' => '0', ...$config]);
    }

    /**
     * @param  array<string, mixed> $job
     * @return Result<string, mixed>
     */
    private function received(array $job, int $receives = 1): Result
    {
        return new Result(['Messages' => [[
            'ReceiptHandle' => 'receipt-1',
            'Body' => json_encode(serialize($job)),
            'Attributes' => ['ApproximateReceiveCount' => (string) $receives],
        ]]]);
    }

    private function body(int $call): string
    {
        $body = $this->calls[$call][1]['MessageBody'] ?? null;
        self::assertIsString($body);

        return $body;
    }

    /** @return array<string, mixed> */
    private function job(int $call): array
    {
        $text = json_decode($this->body($call));
        self::assertIsString($text);
        $job = unserialize($text);
        self::assertIsArray($job);

        return $job;
    }
}
