<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Outbox;

use Closure;
use InvalidArgumentException;
use LogicException;
use PDO;
use RuntimeException;

final readonly class PdoOutbox
{
    private PdoStore $store;
    /** @var Closure(): int */
    private Closure $clock;

    /** @param (Closure(): int)|null $clock Unix time in seconds */
    public function __construct(PDO $pdo, private int $leaseSeconds = 60, ?Closure $clock = null)
    {
        if ($leaseSeconds < 1) {
            throw new InvalidArgumentException('Outbox lease must be positive.');
        }
        $this->store = new PdoStore($pdo);
        $this->clock = $clock ?? time(...);
    }

    /**
     * Append on the same connection and in the same transaction as the business write.
     * Returns false only for an identical previously recorded message; IDs cannot be repurposed.
     */
    public function record(OutboxMessage $message): bool
    {
        if (!$this->store->pdo->inTransaction()) {
            throw new LogicException('Recording an outbox message requires an active business transaction.');
        }

        $insert = $this->store->execute(
            'INSERT INTO queue_outbox (id, topic, payload) VALUES (:id, :topic, :payload) ON CONFLICT (id) DO NOTHING',
            ['id' => $message->id, 'topic' => $message->topic, 'payload' => $message->payload],
        );
        if ($insert->rowCount() === 1) {
            return true;
        }

        $existing = $this->store->execute(
            'SELECT topic, payload FROM queue_outbox WHERE id = :id',
            ['id' => $message->id],
        )->fetch(PDO::FETCH_ASSOC);
        if (
            !is_array($existing)
            || $existing['topic'] !== $message->topic
            || $existing['payload'] !== $message->payload
        ) {
            throw new RuntimeException('Outbox message ID is already in use with different content or is not visible.');
        }
        return false;
    }

    /**
     * Try one committed message. A normal publisher return means durable acceptance by the transport.
     * False means no work was acquired. Exceptions surface to the caller; an unacknowledged lease expires.
     * Publication is at least once with retries, not exactly once.
     *
     * @param Closure(OutboxMessage): void $publish
     */
    public function relayOne(Closure $publish): bool
    {
        $this->store->requireAutocommit();
        $now = ($this->clock)();
        $query = $this->store->execute(
            'SELECT id FROM queue_outbox WHERE published_at IS NULL AND available_at <= :now
             ORDER BY available_at, id LIMIT 1',
            ['now' => $now],
        );
        $id = $query->fetchColumn();
        $query->closeCursor();
        if ($id === false) {
            return false;
        }
        if (!is_string($id)) {
            throw new RuntimeException('Invalid stored outbox message ID.');
        }

        $token = bin2hex(random_bytes(16));
        $now = ($this->clock)();
        $claim = $this->store->execute(
            'UPDATE queue_outbox SET lease_token = :token, available_at = :expires
             WHERE id = :id AND published_at IS NULL AND available_at <= :now',
            ['token' => $token, 'expires' => $now + $this->leaseSeconds, 'id' => $id, 'now' => $now],
        );
        $claimed = $claim->rowCount() === 1;
        $claim->closeCursor();
        if (!$claimed) {
            return false;
        }

        // Read the payload under the claim, not from the earlier candidate snapshot.
        $query = $this->store->execute(
            'SELECT topic, payload FROM queue_outbox WHERE id = :id AND lease_token = :token',
            ['id' => $id, 'token' => $token],
        );
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        if (!is_array($row) || !is_string($row['topic'] ?? null) || !is_string($row['payload'] ?? null)) {
            throw new RuntimeException('Outbox message is invalid or the lease was lost before publication.');
        }
        $publish(new OutboxMessage($id, $row['topic'], $row['payload']));
        $this->store->requireAutocommit();
        $ack = $this->store->execute(
            'UPDATE queue_outbox SET published_at = :now, lease_token = NULL
             WHERE id = :id AND published_at IS NULL AND lease_token = :token',
            ['now' => ($this->clock)(), 'id' => $id, 'token' => $token],
        );
        if ($ack->rowCount() !== 1) {
            throw new RuntimeException('Outbox lease was lost after publication; the message may be delivered again.');
        }
        return true;
    }
}
