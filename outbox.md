# Transactional outbox

The outbox is opt-in and standalone. It does not change `QueueDispatcher`, install tables, or start a relay automatically. It requires PDO with `ERRMODE_EXCEPTION` and SQLite 3.24+ (normal isolation, no dirty reads) or PostgreSQL. Apply [`migration/outbox.sql`](migration/outbox.sql) on the producer database. The consumer needs the `queue_outbox_consumed` table on the database where it writes its effects; that can be a different database.

## 1. Record with the business write

```php
use MonkeysLegion\Queue\Outbox\OutboxMessage;
use MonkeysLegion\Queue\Outbox\PdoOutbox;

$outbox = new PdoOutbox($pdo);
$pdo->beginTransaction();
try {
    $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute(['paid', $orderId]);
    $outbox->record(new OutboxMessage(
        "orders:{$orderId}:paid",
        'order.paid',
        json_encode(['orderId' => $orderId], JSON_THROW_ON_ERROR),
    ));
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $e;
}
```

Use the same PDO connection and transaction for both writes. `record()` rejects calls outside a transaction. Use a producer-stable, globally unique ID for each **logical message**, including a tenant/source namespace where needed. The example assumes one paid event per order. IDs and topics are case-sensitive ASCII tokens up to 191 bytes (letters or digits first, then letters, digits, `_ . : / -`). Payloads are opaque UTF-8 text without NUL bytes. Reusing an ID with exactly the same topic and payload bytes returns `false`; different content throws. This deduplicates message recording only, not the preceding business write. Independently make business transaction retries safe. On database contention or serialization errors, retry the whole business transaction as appropriate.

## 2. Relay committed messages

Run a poller or a scheduled task using a dedicated, autocommit outbox connection. For a Queue transport, a relay can dispatch a known async job to a persistent driver:

```php
$relay = new PdoOutbox($relayPdo, leaseSeconds: 60);
$didPublish = $relay->relayOne(static function (OutboxMessage $message) use ($dispatcher): void {
    $dispatcher->dispatch(new ApplyOutboxMessage($message->id, $message->topic, $message->payload));
});
```

`ApplyOutboxMessage` is application code: use a trusted, fixed job class with those scalar constructor arguments, **not** a class name loaded from outbox data. Do not use `ShouldSync` or a Null driver here. The callback must return normally **only after the transport has accepted the message durably**; throw on failure or an uncertain outcome. Your transport configuration and adapter must provide that guarantee; a successful push to a non-durable Redis instance is not sufficient. Never return an error code or swallow an exception. If the adapter uses transactions, it must finish them before returning. Do not use the relay's PDO inside the callback. Keep outbox storage access-controlled; the outbox does not sign or encrypt its data.

The relay atomically claims one row with an expiring lease, publishes outside the database transaction, and acknowledges only its own lease. `false` means no work was acquired (including a lost claim race), not necessarily an empty outbox. Log and monitor relay failures, then keep polling with backoff. A failure or crash leaves the row retryable after the lease expires; there is no automatic dead-letter policy or strict delivery order. Choose a lease longer than your publisher timeout and keep relay clocks synchronized. A crash after publishing but before acknowledging, a lost transport response, or lease expiry during publication can cause duplicates. **This is at-least-once publication with retries and a durable transport, not exactly-once delivery.**

## 3. Make database effects idempotent

Inside the application's queued job or message consumer, use the original outbox ID from the message, **not** a transport job ID:

```php
use MonkeysLegion\Queue\Outbox\IdempotentHandler;

$handler = new IdempotentHandler($consumerPdo);
$handler->run('billing.apply-payment', $messageId, static function (PDO $db) use ($orderId): void {
    $db->prepare('UPDATE order_stats SET payment_count = payment_count + 1 WHERE order_id = ?')
        ->execute([$orderId]);
});
```

The unique `(consumer, message_id)` receipt and the effect commit together. A replay returns `false` without executing the callback; a failed effect rolls back the receipt so retry can apply it. Different logical consumers use distinct, stable names. Only acknowledge the incoming delivery after `run()` has succeeded (including a `false` duplicate result). Propagate errors, including lock or serialization failures, so the transport can retry.

The helper owns the transaction and rejects ambient transactions. The callback must use **only the provided PDO for transactional writes**, must not commit, roll back, alter transaction settings, or swallow a database failure. This protects committed effects in that database only. It cannot make emails, network calls, another database, or other external effects atomic: use an external provider's idempotency key or record another outbox message in the same transaction instead.

Retain published rows for as long as producers can retry the same ID, and consumer receipts for as long as deliveries can be replayed. There is no automatic cleanup. Deleting either record ends its deduplication window; never delete pending or leased rows as part of retention cleanup.
