<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Outbox;

use Closure;
use InvalidArgumentException;
use MonkeysLegion\Queue\Contracts\DispatchableJobInterface;
use MonkeysLegion\Queue\Contracts\DurableJobDispatcherInterface;
use MonkeysLegion\Queue\Contracts\ShouldSync;

final readonly class QueueOutboxRelay
{
    /**
     * @param Closure(OutboxMessage): DispatchableJobInterface $jobFactory Trusted mapping that
     *        includes the original message ID in the job's arguments for consumer deduplication.
     */
    public function __construct(
        private PdoOutbox $outbox,
        private DurableJobDispatcherInterface $dispatcher,
        private Closure $jobFactory,
        private string $queue = 'default',
    ) {
        if (trim($queue) === '') {
            throw new InvalidArgumentException('The outbox relay requires a queue name.');
        }
    }

    /**
     * Try one committed message. True means durable acceptance followed by an outbox acknowledgment.
     * False means no claim was acquired. Failures propagate and the unacknowledged row can be retried.
     */
    public function relayOne(): bool
    {
        return $this->outbox->relayOne(function (OutboxMessage $message): void {
            $job = ($this->jobFactory)($message);
            if ($job instanceof ShouldSync) {
                throw new InvalidArgumentException('An outbox relay cannot dispatch a synchronous job.');
            }

            $this->dispatcher->dispatchDurably($job, $this->queue);
        });
    }
}
