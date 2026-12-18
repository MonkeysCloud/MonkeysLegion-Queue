<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Outbox;

use Closure;
use PDO;
use RuntimeException;
use Throwable;

final readonly class IdempotentHandler
{
    private PdoStore $store;

    public function __construct(PDO $pdo)
    {
        $this->store = new PdoStore($pdo);
    }

    /**
     * Commit the receipt and the handler's database effects atomically. False means already applied.
     * The callback may only write through the provided PDO; it must not manage the transaction or
     * perform external side effects. The caller must propagate failures to the transport for retry.
     *
     * @param Closure(PDO): void $effect
     */
    public function run(string $consumer, string $messageId, Closure $effect): bool
    {
        OutboxMessage::assertKey($consumer);
        OutboxMessage::assertKey($messageId);
        $this->store->requireAutocommit();
        $pdo = $this->store->pdo;
        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('Could not start idempotent handler transaction.');
        }

        try {
            $insert = $this->store->execute(
                'INSERT INTO queue_outbox_consumed (consumer, message_id) VALUES (:consumer, :id)
                 ON CONFLICT (consumer, message_id) DO NOTHING',
                ['consumer' => $consumer, 'id' => $messageId],
            );
            $applied = $insert->rowCount() === 1;
            $insert->closeCursor();
            if ($applied) {
                $effect($pdo);
            }
            if (!$pdo->commit()) {
                throw new RuntimeException('Could not commit idempotent handler transaction.');
            }
            return $applied;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }
}
