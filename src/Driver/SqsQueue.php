<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Driver;

use Aws\Exception\AwsException;
use Aws\Sqs\SqsClient;
use MonkeysLegion\Queue\Abstract\AbstractQueue;
use MonkeysLegion\Queue\Contracts\JobInterface;
use MonkeysLegion\Queue\Job\Job;

/**
 * Amazon SQS driver. Needs `aws/aws-sdk-php`.
 *
 * Every queue is one SQS queue named "<prefix>-<name>", and failed jobs go to
 * "<prefix>-<failed queue>". The queues must already exist. A name that ends in
 * ".fifo" is a FIFO queue.
 *
 * SQS can only show a message by receiving it, and every receive counts as an
 * attempt. Waiting jobs can therefore be counted but not listed, searched or
 * moved. Failed jobs can be listed, because their receives do not matter.
 *
 * @phpstan-type JobData array<string, mixed>
 * @phpstan-type SqsMessage array{MessageBody: string, MessageGroupId?: string, MessageDeduplicationId?: string}
 * @phpstan-type Message array{ReceiptHandle: string, Body: string, Attributes?: array<string, string>}
 */
final class SqsQueue extends AbstractQueue
{
    /** SQS cannot delay a message for longer than this. */
    private const int MAX_DELAY = 900;

    /** SQS cannot hide a received message for longer than this. */
    private const int MAX_VISIBILITY = 43_200;

    private const int MAX_BATCH = 10;

    /** Accepted by every SQS endpoint. Larger single messages are sent alone. */
    private const int MAX_BATCH_BYTES = 262_144;

    /** How many waiting messages one pop() looks at before it gives up. */
    private const int MAX_POP_TRIES = 10;

    /** How long failed jobs stay hidden while they are being read. */
    private const int FAILED_VISIBILITY = 60;

    private const int MAX_FAILED_RECEIVES = 100;

    private const string RECEIPT = '_sqs_receipt';

    private readonly string $namePrefix;
    private readonly string $urlPrefix;
    private readonly int $waitTime;

    /** @var array<string, string> */
    private array $urls = [];

    /**
     * @param array<string, mixed> $config Queue settings, plus `url_prefix` and `wait_time`.
     */
    public function __construct(private readonly SqsClient $client, array $config = [])
    {
        foreach (['retry_after', 'visibility_timeout', 'max_attempts'] as $key) {
            if (isset($config[$key]) && is_numeric($config[$key])) {
                $config[$key] = (int) $config[$key];
            }
        }
        parent::__construct($config);

        $prefix = rtrim($this->queuePrefix, ':');
        $this->namePrefix = $prefix === '' ? '' : $prefix . '-';

        $urlPrefix = $config['url_prefix'] ?? '';
        $this->urlPrefix = is_string($urlPrefix) ? rtrim($urlPrefix, '/') : '';

        $waitTime = $config['wait_time'] ?? 1;
        $this->waitTime = max(0, min(20, is_numeric($waitTime) ? (int) $waitTime : 1));
    }

    /** @param JobData $jobData */
    public function push(array $jobData, string $queue = 'default'): void
    {
        $this->send($this->prepare($jobData, $queue), $queue);
    }

    /**
     * SQS delays a message for at most 15 minutes. A longer delay is stored in the
     * job, and the worker sends the job back to the queue until its time has come.
     *
     * @param JobData $jobData
     */
    public function later(int $delayInSeconds, array $jobData, string $queue = 'default'): void
    {
        $delay = max(0, $delayInSeconds);
        if ($delay > 0 && self::isFifo($queue)) {
            throw new \InvalidArgumentException(
                "SQS cannot delay a single job on the FIFO queue '{$queue}'. Set the delay on the queue instead."
            );
        }

        $jobData = $this->prepare($jobData, $queue);
        if ($delay > self::MAX_DELAY) {
            $jobData['available_at'] = microtime(true) + $delay;
        }

        $this->send($jobData, $queue, min($delay, self::MAX_DELAY));
    }

    /**
     * Sends in groups of ten. This is not one transaction: when it throws, jobs that
     * the message does not name are on the queue.
     *
     * @param array<array<string, mixed>> $jobs
     */
    public function bulk(array $jobs, string $queue = 'default'): void
    {
        $entries = [];
        $bytes = 0;
        $failed = [];

        foreach ($jobs as $jobData) {
            $jobData = $this->prepare($jobData, $queue);
            $message = $this->message($jobData, $queue);
            $size = strlen($message['MessageBody']);

            if (
                $entries !== []
                && (count($entries) === self::MAX_BATCH || $bytes + $size > self::MAX_BATCH_BYTES)
            ) {
                $failed = [...$failed, ...$this->sendBatch($entries, $queue)];
                $entries = [];
                $bytes = 0;
            }

            $entries[] = [$this->jobId($jobData), $message];
            $bytes += $size;
        }

        if ($entries !== []) {
            $failed = [...$failed, ...$this->sendBatch($entries, $queue)];
        }

        if ($failed !== []) {
            throw new \RuntimeException('SQS did not accept these jobs: ' . implode(', ', $failed));
        }
    }

    public function pop(string $queue = 'default'): ?JobInterface
    {
        for ($try = 0; $try < self::MAX_POP_TRIES; $try++) {
            $message = $this->receive($queue, 1, $this->visibilityTimeout, $try === 0 ? $this->waitTime : 0)[0] ?? null;
            if ($message === null) {
                return null;
            }

            $data = $this->decodeJobData($message['Body']);
            if ($data === []) {
                // Not one of our jobs. Leave it to the queue's own dead-letter and retention
                // rules: deleting it could lose somebody's message.
                continue;
            }

            $wait = (int) ceil((float) ($data['available_at'] ?? 0) - microtime(true));
            if ($wait > 0) {
                // Send first: a crash in between repeats the job instead of losing it.
                if ($wait <= self::MAX_DELAY) {
                    unset($data['available_at']);
                }
                $this->send($data, $queue, min($wait, self::MAX_DELAY));
                $this->delete($queue, $message['ReceiptHandle']);
                continue;
            }

            // SQS counts the receives, so attempts stay right even if a worker dies.
            $receives = (int) ($message['Attributes']['ApproximateReceiveCount'] ?? 1);
            $data['attempts'] = (int) ($data['attempts'] ?? 0) + max(0, $receives - 1);
            $data['queue'] = $queue;
            $data[self::RECEIPT] = $message['ReceiptHandle'];

            return new Job($data, $this);
        }

        return null;
    }

    public function ack(JobInterface $job): void
    {
        $this->delete($this->queueOf($job), $this->receiptOf($job));
    }

    /** The receive counter of SQS raises the attempts, so the message itself does not change. */
    public function release(JobInterface $job, int $delay = 0): void
    {
        $queue = $this->queueOf($job);

        try {
            $this->client->changeMessageVisibility([
                'QueueUrl' => $this->url($queue),
                'ReceiptHandle' => $this->receiptOf($job),
                'VisibilityTimeout' => max(0, min($delay, self::MAX_VISIBILITY)),
            ]);
        } catch (AwsException $e) {
            if ($this->isError($e, 'MessageNotInflight')) {
                return; // The visibility timeout ended, so the job is already back on the queue.
            }
            throw $this->failure('release a job', $queue, $e);
        }
    }

    public function fail(JobInterface $job, ?\Throwable $error = null): void
    {
        $data = $job->getData();
        unset($data[self::RECEIPT], $data['available_at']);

        $failed = [
            ...$data,
            'id' => $job->getId(),
            'attempts' => $job->attempts(),
            'queue' => $this->queueOf($job),
            'exception' => $error === null ? null : [
                // SQS limits the size of a message, and a trace can be very long.
                'message' => mb_strcut(mb_scrub($error->getMessage(), 'UTF-8'), 0, 4_096, 'UTF-8'),
                'file' => $error->getFile(),
                'line' => $error->getLine(),
                'trace' => mb_strcut(mb_scrub($error->getTraceAsString(), 'UTF-8'), 0, 16_384, 'UTF-8'),
            ],
            'failed_at' => microtime(true),
        ];

        $this->send($failed, $this->failedQueue);
    }

    /** SQS allows this once every 60 seconds per queue. Jobs that are being processed go too. */
    public function clear(string $queue = 'default'): void
    {
        $this->call('clear', $queue, fn() => $this->client->purgeQueue(['QueueUrl' => $this->url($queue)]));
    }

    /**
     * SQS cannot list waiting jobs, so this is always empty. Use count() or getStats().
     *
     * @return array{}
     */
    public function listQueue(string $queue = 'default', int $limit = 100): array
    {
        return [];
    }

    /** SQS gives approximate numbers, which can be a minute behind. */
    public function count(string $queue = 'default'): int
    {
        return $this->counts($queue)['ready'];
    }

    /** @return list<JobData> */
    public function getFailed(int $limit = 100): array
    {
        $jobs = [];
        $this->eachFailed(function (array $data) use (&$jobs, $limit): bool {
            if (count($jobs) < $limit) {
                $jobs[] = $data;
            }
            return false;
        }, function () use (&$jobs, $limit): bool {
            return count($jobs) >= $limit;
        });

        return $jobs;
    }

    public function clearFailed(): void
    {
        $this->clear($this->failedQueue);
    }

    public function countFailed(): int
    {
        return $this->count($this->failedQueue);
    }

    public function purge(): void
    {
        foreach ($this->existingQueues() as $queue) {
            $this->clear($queue);
        }
    }

    public function retryFailed(int $limit = 100): void
    {
        $retried = 0;
        $this->eachFailed(function (array $data) use (&$retried, $limit): bool {
            if ($retried >= $limit || !is_string($data['job'] ?? null)) {
                return false;
            }

            $queue = is_string($data['queue'] ?? null) ? $data['queue'] : $this->defaultQueue;
            unset($data['exception'], $data['failed_at']);
            // A FIFO queue would drop the same job as a duplicate without "retried_at".
            $this->push([
                ...$data,
                'attempts' => 0,
                'created_at' => microtime(true),
                'retried_at' => microtime(true),
            ], $queue);
            $retried++;

            return true;
        }, function () use (&$retried, $limit): bool {
            return $retried >= $limit;
        });
    }

    /** @param string|string[] $jobIds */
    public function removeFailedJobs(string|array $jobIds): void
    {
        $this->removeFailed((array) $jobIds);
    }

    /** SQS cannot show the next job without receiving it. */
    public function peek(string $queue = 'default'): ?JobInterface
    {
        return null;
    }

    public function moveJobToQueue(string $jobId, string $fromQueue, string $toQueue): void
    {
        throw new \LogicException('SQS cannot move a single job to another queue.');
    }

    /** SQS makes delayed jobs ready by itself. */
    public function processDelayedJobs(string $queue = 'default'): int
    {
        return 0;
    }

    /** @return array{ready: int, processing: int, delayed: int, failed: int} */
    public function getStats(string $queue = 'default'): array
    {
        return [...$this->counts($queue), 'failed' => $this->countFailed()];
    }

    /** Finds failed jobs only. SQS cannot search waiting jobs. */
    public function findJob(string $jobId, string $queue = 'default'): ?JobInterface
    {
        /** @var list<JobData> $found */
        $found = [];
        $this->eachFailed(function (array $data) use (&$found, $jobId): bool {
            if ($this->jobId($data) === $jobId) {
                $found[] = $data;
            }
            return false;
        }, function () use (&$found): bool {
            return $found !== [];
        });

        return $found === [] ? null : new Job($found[0], $this);
    }

    /** Deletes failed jobs only. SQS cannot search waiting jobs. */
    public function deleteJob(string $jobId, string $queue = 'default'): bool
    {
        return $this->removeFailed([$jobId]) > 0;
    }

    /** @return list<string> */
    public function getQueues(): array
    {
        try {
            $queues = $this->existingQueues();
        } catch (\RuntimeException) {
            $queues = []; // Listing needs a permission that sending and receiving do not.
        }

        return array_values(array_unique([...$queues, $this->defaultQueue, $this->failedQueue]));
    }

    // ── Messages ───────────────────────────────────────────────

    /**
     * @param  JobData $jobData
     * @return JobData
     */
    private function prepare(array $jobData, string $queue): array
    {
        return [
            ...$jobData,
            'id' => $jobData['id'] ?? uniqid('job_', true),
            'job' => $jobData['job'] ?? null,
            'payload' => $jobData['payload'] ?? [],
            'attempts' => $jobData['attempts'] ?? 0,
            'created_at' => $jobData['created_at'] ?? microtime(true),
            'queue' => $queue,
        ];
    }

    /**
     * @param  JobData $jobData
     * @return SqsMessage
     */
    private function message(array $jobData, string $queue): array
    {
        try {
            $body = json_encode(serialize($jobData), JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(
                "Job {$this->jobId($jobData)} cannot be stored: {$e->getMessage()}",
                0,
                $e
            );
        }

        $message = ['MessageBody' => $body];
        if (self::isFifo($queue)) {
            $group = $jobData['message_group'] ?? null;
            $retriedAt = $jobData['retried_at'] ?? '';
            $message['MessageGroupId'] = is_string($group) && $group !== '' ? $group : 'default';
            $message['MessageDeduplicationId'] = hash(
                'sha256',
                $this->jobId($jobData) . '|' . (is_scalar($retriedAt) ? (string) $retriedAt : '')
            );
        }

        return $message;
    }

    /** @param JobData $jobData */
    private function send(array $jobData, string $queue, int $delay = 0): void
    {
        $message = $this->message($jobData, $queue);
        if ($delay > 0) {
            $message['DelaySeconds'] = $delay;
        }

        $this->call('push a job to', $queue, fn() => $this->client->sendMessage([
            'QueueUrl' => $this->url($queue),
            ...$message,
        ]));
    }

    /**
     * @param  list<array{string, SqsMessage}> $entries Job IDs with their messages.
     * @return list<string> The IDs that SQS refused.
     */
    private function sendBatch(array $entries, string $queue): array
    {
        // Batch entries need their own short IDs: a job ID may have other characters.
        $batch = [];
        foreach ($entries as $index => [, $message]) {
            $batch[] = ['Id' => (string) $index, ...$message];
        }

        $result = $this->call('push jobs to', $queue, fn() => $this->client->sendMessageBatch([
            'QueueUrl' => $this->url($queue),
            'Entries' => $batch,
        ]));

        $failed = [];
        foreach ($result['Failed'] ?? [] as $failure) {
            $failed[] = $entries[(int) $failure['Id']][0] . ' (' . ($failure['Code'] ?? 'unknown error') . ')';
        }

        return $failed;
    }

    /** @return list<Message> */
    private function receive(string $queue, int $max, int $visibility, int $wait): array
    {
        $result = $this->call('read', $queue, fn() => $this->client->receiveMessage([
            'QueueUrl' => $this->url($queue),
            'MaxNumberOfMessages' => $max,
            'VisibilityTimeout' => max(1, min($visibility, self::MAX_VISIBILITY)),
            'WaitTimeSeconds' => $wait,
            'MessageSystemAttributeNames' => ['ApproximateReceiveCount'],
        ]));

        return array_values($result['Messages'] ?? []);
    }

    private function delete(string $queue, string $receipt): void
    {
        $this->call('remove a job from', $queue, fn() => $this->client->deleteMessage([
            'QueueUrl' => $this->url($queue),
            'ReceiptHandle' => $receipt,
        ]));
    }

    // ── Failed jobs ────────────────────────────────────────────

    /**
     * Reads the failed jobs and gives back the ones that stay.
     *
     * @param callable(JobData): bool $remove Called for each job; true deletes it.
     * @param callable(): bool        $done   True when no more jobs are needed.
     */
    private function eachFailed(callable $remove, callable $done): void
    {
        $keep = [];

        try {
            for ($i = 0; $i < self::MAX_FAILED_RECEIVES && !$done(); $i++) {
                // A wait of one second asks all servers of SQS, not only some of them.
                $messages = $this->receive($this->failedQueue, self::MAX_BATCH, self::FAILED_VISIBILITY, 1);
                if ($messages === []) {
                    break;
                }

                // All of them are hidden now, so all of them must be given back if something fails.
                foreach ($messages as $message) {
                    $keep[$message['ReceiptHandle']] = true;
                }
                foreach ($messages as $message) {
                    $data = $this->decodeJobData($message['Body']);
                    if ($data !== [] && $remove($data)) {
                        $this->delete($this->failedQueue, $message['ReceiptHandle']);
                        unset($keep[$message['ReceiptHandle']]);
                    }
                }
            }
        } finally {
            $this->show(array_keys($keep));
        }
    }

    /** @param list<string> $receipts */
    private function show(array $receipts): void
    {
        foreach (array_chunk($receipts, self::MAX_BATCH) as $chunk) {
            $entries = [];
            foreach ($chunk as $index => $receipt) {
                $entries[] = ['Id' => (string) $index, 'ReceiptHandle' => $receipt, 'VisibilityTimeout' => 0];
            }

            try {
                $this->client->changeMessageVisibilityBatch([
                    'QueueUrl' => $this->url($this->failedQueue),
                    'Entries' => $entries,
                ]);
            } catch (AwsException) {
                // They come back by themselves when FAILED_VISIBILITY ends.
            }
        }
    }

    /** @param string[] $jobIds */
    private function removeFailed(array $jobIds): int
    {
        $wanted = array_fill_keys($jobIds, true);
        $removed = 0;
        $this->eachFailed(function (array $data) use (&$wanted, &$removed): bool {
            $id = $this->jobId($data);
            if (!isset($wanted[$id])) {
                return false;
            }
            unset($wanted[$id]);
            $removed++;

            return true;
        }, function () use (&$wanted): bool {
            return $wanted === [];
        });

        return $removed;
    }

    // ── Queues ─────────────────────────────────────────────────

    /** @return array{ready: int, processing: int, delayed: int} */
    private function counts(string $queue): array
    {
        $result = $this->call('read the size of', $queue, fn() => $this->client->getQueueAttributes([
            'QueueUrl' => $this->url($queue),
            'AttributeNames' => [
                'ApproximateNumberOfMessages',
                'ApproximateNumberOfMessagesNotVisible',
                'ApproximateNumberOfMessagesDelayed',
            ],
        ]));
        $numbers = $result['Attributes'] ?? [];

        return [
            'ready' => (int) ($numbers['ApproximateNumberOfMessages'] ?? 0),
            'processing' => (int) ($numbers['ApproximateNumberOfMessagesNotVisible'] ?? 0),
            'delayed' => (int) ($numbers['ApproximateNumberOfMessagesDelayed'] ?? 0),
        ];
    }

    /** @return list<string> Only queues of this application. */
    private function existingQueues(): array
    {
        if ($this->namePrefix === '') {
            // Without a prefix, every queue in the AWS account would look like ours.
            return array_values(array_unique([$this->defaultQueue, $this->failedQueue]));
        }

        $queues = [];
        $token = null;
        do {
            $result = $this->call('list', $this->namePrefix . '*', fn() => $this->client->listQueues([
                'QueueNamePrefix' => $this->namePrefix,
                'MaxResults' => 1000,
                ...($token === null ? [] : ['NextToken' => $token]),
            ]));
            foreach ($result['QueueUrls'] ?? [] as $url) {
                $name = basename((string) $url);
                if (str_starts_with($name, $this->namePrefix)) {
                    $queues[] = substr($name, strlen($this->namePrefix));
                }
            }
            $token = $result['NextToken'] ?? null;
        } while (is_string($token) && $token !== '');

        return $queues;
    }

    private function url(string $queue): string
    {
        if (isset($this->urls[$queue])) {
            return $this->urls[$queue];
        }

        $name = $this->namePrefix . $queue;
        if (strlen($name) > 80 || preg_match('/^[A-Za-z0-9_-]+(\.fifo)?$/D', $name) !== 1) {
            throw new \InvalidArgumentException(
                "'{$name}' is not a valid SQS queue name. Use up to 80 letters, digits, hyphens and underscores."
            );
        }

        if ($this->urlPrefix !== '') {
            return $this->urls[$queue] = $this->urlPrefix . '/' . $name;
        }

        $result = $this->client->getQueueUrl(['QueueName' => $name]);

        return $this->urls[$queue] = (string) $result['QueueUrl'];
    }

    private static function isFifo(string $queue): bool
    {
        return str_ends_with($queue, '.fifo');
    }

    // ── Helpers ────────────────────────────────────────────────

    /** @param JobData $data */
    private function jobId(array $data): string
    {
        $id = $data['id'] ?? '';

        return is_scalar($id) ? (string) $id : '';
    }

    private function queueOf(JobInterface $job): string
    {
        $queue = $job->getData()['queue'] ?? null;

        return is_string($queue) ? $queue : $this->defaultQueue;
    }

    private function receiptOf(JobInterface $job): string
    {
        $receipt = $job->getData()[self::RECEIPT] ?? null;
        if (!is_string($receipt)) {
            throw new \LogicException("Job {$job->getId()} was not taken from SQS.");
        }

        return $receipt;
    }

    /**
     * @template T
     * @param  callable(): T $request
     * @return T
     */
    private function call(string $action, string $queue, callable $request): mixed
    {
        try {
            return $request();
        } catch (AwsException $e) {
            throw $this->failure($action, $queue, $e);
        }
    }

    private function failure(string $action, string $queue, AwsException $e): \RuntimeException
    {
        if ($this->isError($e, 'QueueDoesNotExist') || $this->isError($e, 'NonExistentQueue')) {
            $name = $this->namePrefix . $queue;

            return new \RuntimeException("The SQS queue '{$name}' does not exist. Create it first.", 0, $e);
        }

        $reason = $e->getAwsErrorMessage() ?? $e->getMessage();

        return new \RuntimeException("Could not {$action} the SQS queue '{$queue}': {$reason}", 0, $e);
    }

    /** Older endpoints put "AWS.SimpleQueueService." before the code. */
    private function isError(AwsException $e, string $code): bool
    {
        return str_ends_with((string) $e->getAwsErrorCode(), $code);
    }
}
