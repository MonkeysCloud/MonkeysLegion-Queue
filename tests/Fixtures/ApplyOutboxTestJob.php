<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Tests\Fixtures;

use MonkeysLegion\Queue\Contracts\DispatchableJobInterface;

final readonly class ApplyOutboxTestJob implements DispatchableJobInterface
{
    public function __construct(public string $messageId, public string $topic, public string $body)
    {
    }

    public function handle(): void
    {
    }
}
