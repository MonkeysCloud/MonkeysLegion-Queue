<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Contracts;

/**
 * Opt-in contract for dispatchers that can confirm durable queue acceptance.
 * Ordinary QueueDispatcherInterface implementations do not imply this guarantee.
 */
interface DurableJobDispatcherInterface
{
    /**
     * Enqueue an asynchronous job on the named queue. Return normally only when
     * the transport confirms durable acceptance, including any required commit.
     * Throw on rejection, failure, or unknown outcome. Do not execute the job
     * inline, buffer it for later dispatch, or silently drop it.
     *
     * Callers may retry after an unknown outcome. Implementations need not deduplicate.
     */
    public function dispatchDurably(DispatchableJobInterface $job, string $queue): void;
}
