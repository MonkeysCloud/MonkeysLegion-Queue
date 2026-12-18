<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Outbox;

use InvalidArgumentException;

final readonly class OutboxMessage
{
    public function __construct(
        public string $id,
        public string $topic,
        public string $payload,
    ) {
        self::assertKey($id);
        self::assertKey($topic);
        if (str_contains($payload, "\0") || preg_match('//u', $payload) !== 1) {
            throw new InvalidArgumentException('Outbox payload must be valid UTF-8 text without NUL bytes.');
        }
    }

    /** @internal */
    public static function assertKey(string $key): void
    {
        if (preg_match('~\A[A-Za-z0-9][A-Za-z0-9_.:/-]{0,190}\z~', $key) !== 1) {
            throw new InvalidArgumentException('Invalid outbox ID, topic, or consumer name.');
        }
    }
}
