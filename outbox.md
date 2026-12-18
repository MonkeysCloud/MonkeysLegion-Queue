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

Run a poller or scheduled task using a dedicated, autocommit outbox connection. In MonkeysLegion, you can put these explicit bindings in your app's `config/app.php` and inject `QueueOutboxRelay` into your command or scheduled task. Nothing is registered or run automatically.

```php
use App\Job\ApplyOutboxMessage;
use App\Queue\ConfirmedJobDispatcher;
use MonkeysLegion\Queue\Contracts\DurableJobDispatcherInterface;
use MonkeysLegion\Queue\Outbox\OutboxMessage;
use MonkeysLegion\Queue\Outbox\PdoOutbox;
use MonkeysLegion\Queue\Outbox\QueueOutboxRelay;
use Psr\Container\ContainerInterface;

return [
    // App-provided adapter and dedicated relay PDO service.
    DurableJobDispatcherInterface::class => fn (ContainerInterface $c) => $c->get(ConfirmedJobDispatcher::class),
    QueueOutboxRelay::class => fn (ContainerInterface $c) => new QueueOutboxRelay(
        new PdoOutbox($c->get('outbox.relay_pdo'), leaseSeconds: 60),
        $c->get(DurableJobDispatcherInterface::class),
        static fn (OutboxMessage $message) => new ApplyOutboxMessage($message->id, $message->topic, $message->payload),
        queue: 'outbox',
    ),
];
```

Your task calls `$relay->relayOne()`; configure a worker to listen to the same queue (`outbox` in this example). `ApplyOutboxMessage` is an application job implementing `DispatchableJobInterface`. Use scalar constructor arguments with matching properties, e.g. `public string $messageId`, `public string $topic`, and `public string $body`. Use `body`, not `payload`, for the last property: the Queue serializer treats `payload` as a wrapper key. Keep `messageId` separate from the transport's job ID. Map to a trusted job class in application code, never to a class name supplied by outbox data. The relay rejects `ShouldSync` jobs before dispatch.

**Implement the durability contract for your transport.** The application-provided `ConfirmedJobDispatcher` must implement `DurableJobDispatcherInterface::dispatchDurably()`. Return only after the job is durably enqueued, including any required commit or broker persistence confirmation. Throw on rejection, failure, or unknown outcome. A normal return from the standard `QueueDispatcherInterface::dispatch()` is not sufficient by itself: a Null driver discards work, a database insert may still be in an uncommitted transaction, and a Redis push can succeed without durable persistence. No built-in driver or dispatcher is automatically opted into this contract. If your adapter uses the standard dispatcher internally, it must independently ensure confirmed durability for that dispatch. Do not use the relay's PDO for enqueueing, defer the commit until later, or swallow errors.

For non-Queue transports, `PdoOutbox::relayOne($publish)` is still available; its callback has the same durable-return/throw requirement. Keep outbox storage access-controlled; the outbox does not sign or encrypt its data.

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

## Verify the published release locally

Run the block below with Bash from a checkout containing `tests/Live/Outbox/PostgresRedisOutboxTest.php`. It requires PHP 8.4+ with `pdo_pgsql`, `redis` (phpredis), PHPUnit's PHP extensions, Composer, and a **local** Docker engine. Use only disposable services: PostgreSQL trust authentication is enabled here solely for the new container, and both ports are randomly assigned and bound to loopback. No application connections or credentials are needed. The block removes the two containers and their volumes on exit.

```bash
(
    set -euo pipefail
    checkout="$PWD"
    release=$(mktemp -d)
    pg= redis=
    cleanup() {
        if [ -n "$redis" ]; then docker rm -fv "$redis" >/dev/null; fi
        if [ -n "$pg" ]; then docker rm -fv "$pg" >/dev/null; fi
        rm -rf "$release"
    }
    trap cleanup EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM

    # Install Queue from public Composer dist, not the checkout or a path override.
    cd "$release"
    printf '%s\n' '{"require":{"monkeyscloud/monkeyslegion-queue":"2.1.0"},"require-dev":{"phpunit/phpunit":"^12.2"}}' > composer.json
    env -u COMPOSER_AUTH COMPOSER_HOME="$release/.composer" GIT_TERMINAL_PROMPT=0 \
        composer update --prefer-dist --no-interaction --no-progress
    composer show monkeyscloud/monkeyslegion-queue

    pg=$(docker run -d -p 127.0.0.1::5432 -e POSTGRES_HOST_AUTH_METHOD=trust postgres:16-alpine)
    redis=$(docker run -d -p 127.0.0.1::6379 redis:7.4-alpine \
        redis-server --appendonly yes --appendfsync everysec)
    for ((i = 0; i < 60; i++)); do
        if docker exec "$pg" pg_isready -h 127.0.0.1 -U postgres >/dev/null &&
           [ "$(docker exec "$redis" redis-cli ping)" = PONG ]; then
            break
        fi
        sleep 1
    done
    if [ "$i" = 60 ]; then
        docker logs "$pg"
        docker logs "$redis"
        exit 1
    fi
    pg_port=$(docker port "$pg" 5432/tcp)
    redis_port=$(docker port "$redis" 6379/tcp)
    docker exec "$pg" psql -U postgres -Atc 'SHOW server_version'
    docker exec "$redis" redis-server --version

    QUEUE_OUTBOX_PG_DSN="pgsql:host=127.0.0.1;port=${pg_port##*:};dbname=postgres;user=postgres" \
    QUEUE_OUTBOX_REDIS_HOST=127.0.0.1 QUEUE_OUTBOX_REDIS_PORT="${redis_port##*:}" \
        php vendor/bin/phpunit --no-configuration --bootstrap "$release/vendor/autoload.php" \
            "$checkout/tests/Live/Outbox/PostgresRedisOutboxTest.php"
)
```

Only the test code and job fixture come from the checkout; the PHP implementation and `migration/outbox.sql` come from the installed package. To test unreleased checkout code instead, install that checkout's development dependencies and use its own `vendor/bin/phpunit` and `vendor/autoload.php` with the same test file and endpoint variables. The live test is separate from the default PHPUnit suites so they don't need these services.

The test observes PostgreSQL from separate connections, verifies that uncommitted and rolled-back messages never reach Redis, and simulates losing the first publish confirmation *after* a real Redis enqueue and fsync. The row remains unpublished until its lease expires. The retry enqueues another delivery and acknowledges the outbox only after confirmation. Both deliveries have the same logical ID but different transport IDs, and the consumer commits one receipt and one effect before acknowledging both jobs.

The test's dispatcher adds `WAITAOF 1 0 3000` on the same connection as the Redis push and requires `[1, 0]`, confirming local AOF persistence on Redis 7.2+. It is a test adapter, not built into Queue; the result demonstrates local fsync, not replication, failover, crash recovery, or worker supervision. Production still needs its own durable dispatcher, migrations, supervised relay and workers, monitoring, and retention policy. A successful test is not a deployment rehearsal.
