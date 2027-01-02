<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Tests\Fixtures;

use MonkeysLegion\Queue\Contracts\DispatchableJobInterface;

final class SqsTestJob implements DispatchableJobInterface
{
    public static ?string $handled = null;

    public function __construct(public readonly string $value)
    {
    }

    public function handle(): void
    {
        self::$handled = $this->value;
    }
}
