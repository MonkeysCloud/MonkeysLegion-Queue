<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Tests\Integration\Outbox;

use LogicException;
use MonkeysLegion\Queue\Outbox\IdempotentHandler;
use MonkeysLegion\Queue\Outbox\OutboxMessage;
use MonkeysLegion\Queue\Outbox\PdoOutbox;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OutboxTest extends TestCase
{
    private ?string $database = null;
    private PDO $producer;
    private PDO $other;
    private PdoOutbox $outbox;
    private PdoOutbox $relay;
    private int $now = 100;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite is required.');
        }

        $path = tempnam(sys_get_temp_dir(), 'queue-outbox-');
        $schema = file_get_contents(__DIR__ . '/../../../migration/outbox.sql');
        self::assertIsString($path);
        $this->database = $path;
        self::assertIsString($schema);
        $this->producer = new PDO('sqlite:' . $path);
        $this->other = new PDO('sqlite:' . $path);
        $this->other->exec('PRAGMA busy_timeout = 0');
        $this->producer->exec($schema);
        $this->producer->exec('CREATE TABLE effects (id INTEGER PRIMARY KEY)');
        $this->outbox = new PdoOutbox($this->producer);
        $this->relay = new PdoOutbox($this->other, 10, fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        unset($this->outbox, $this->relay, $this->producer, $this->other);
        if ($this->database !== null) {
            unlink($this->database);
        }
    }

    public function testRecordRequiresBusinessTransaction(): void
    {
        $this->expectException(LogicException::class);
        $this->outbox->record($this->message());
    }

    public function testRelayRejectsAnAmbientTransaction(): void
    {
        $this->other->beginTransaction();
        try {
            $this->expectException(LogicException::class);
            $this->relay->relayOne(self::unexpectedCallback(...));
        } finally {
            self::assertTrue($this->other->inTransaction());
            $this->other->rollBack();
        }
    }

    public function testOnlyCommittedBusinessWritesAreRelayed(): void
    {
        $message = $this->message();
        $this->producer->beginTransaction();
        $this->producer->exec('INSERT INTO effects VALUES (1)');
        self::assertTrue($this->outbox->record($message));
        self::assertFalse($this->relay->relayOne(self::unexpectedCallback(...)));
        $this->producer->rollBack();
        self::assertFalse($this->relay->relayOne(self::unexpectedCallback(...)));
        self::assertSame(0, $this->effectCount());

        $this->producer->beginTransaction();
        $this->producer->exec('INSERT INTO effects VALUES (1)');
        self::assertTrue($this->outbox->record($message));
        $this->producer->commit();
        self::assertTrue($this->relay->relayOne(function (OutboxMessage $published) use ($message): void {
            self::assertEquals($message, $published);
            self::assertSame(1, $this->effectCount());
            self::assertFalse($this->other->inTransaction());
        }));
        self::assertFalse($this->relay->relayOne(self::unexpectedCallback(...)));
    }

    public function testProducerCanRepeatButNotRepurposeAnAcknowledgedMessageId(): void
    {
        $message = $this->message();
        $this->record($message);
        self::assertTrue($this->relay->relayOne(static function (OutboxMessage $message): void {
        }));

        $this->producer->beginTransaction();
        self::assertFalse($this->outbox->record($message));
        try {
            $this->expectExceptionMessage('Outbox message ID is already in use');
            $this->outbox->record(new OutboxMessage($message->id, $message->topic, '{"order":2}'));
        } finally {
            $this->producer->rollBack();
            self::assertFalse($this->relay->relayOne(self::unexpectedCallback(...)));
        }
    }

    public function testUncertainPublicationRetriesWithSameIdentityAndConsumerSkipsReplay(): void
    {
        $message = $this->message();
        $this->record($message);
        $handler = new IdempotentHandler($this->producer);
        $error = new RuntimeException('Transport confirmation lost');
        try {
            $this->relay->relayOne(static function (OutboxMessage $first) use ($message, $handler, $error): void {
                self::assertEquals($message, $first);
                self::assertTrue($handler->run('billing', $first->id, static function (PDO $pdo): void {
                    $pdo->exec('INSERT INTO effects VALUES (1)');
                }));
                throw $error;
            });
            self::fail('Expected the publisher failure to propagate.');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        $this->now = 109;
        self::assertFalse($this->relay->relayOne(self::unexpectedCallback(...)));
        $this->now = 110;
        self::assertTrue($this->relay->relayOne(static function (OutboxMessage $retry) use ($message, $handler): void {
            self::assertEquals($message, $retry);
            self::assertFalse($handler->run('billing', $retry->id, self::unexpectedCallback(...)));
        }));
        self::assertSame(1, $this->effectCount());
        self::assertFalse($this->relay->relayOne(self::unexpectedCallback(...)));
    }

    public function testExpiredOwnerCannotAcknowledgeAnotherRelaysClaim(): void
    {
        $this->record($this->message());
        $competitor = new PdoOutbox($this->producer, 10, fn (): int => $this->now);
        $secondFailure = new RuntimeException('Second relay crashed after claiming');
        try {
            $this->relay->relayOne(function (OutboxMessage $message) use ($competitor, $secondFailure): void {
                self::assertFalse($competitor->relayOne(self::unexpectedCallback(...)));
                $this->now = 110;
                try {
                    $competitor->relayOne(static function (OutboxMessage $retry) use ($message, $secondFailure): void {
                        self::assertEquals($message, $retry);
                        throw $secondFailure;
                    });
                    self::fail('Expected the competitor to acquire the expired lease.');
                } catch (RuntimeException $caught) {
                    self::assertSame($secondFailure, $caught);
                }
            });
            self::fail('Expired owner incorrectly acknowledged the new claim.');
        } catch (RuntimeException $caught) {
            self::assertStringContainsString('lease was lost', $caught->getMessage());
        }
        $this->now = 120;
        self::assertTrue($competitor->relayOne(static function (OutboxMessage $retry): void {
        }));
        self::assertFalse($this->relay->relayOne(self::unexpectedCallback(...)));
    }

    public function testFailedEffectRollsBackAndDifferentConsumersHaveIndependentReceipts(): void
    {
        $handler = new IdempotentHandler($this->producer);
        $replayer = new IdempotentHandler($this->other);
        try {
            $handler->run('billing', 'event-1', static function (PDO $pdo): void {
                $pdo->exec('INSERT INTO effects VALUES (1)');
                $pdo->exec('INSERT INTO effects VALUES (1)');
            });
            self::fail('The effect constraint error must propagate, not look like a duplicate receipt.');
        } catch (PDOException) {
            self::assertSame(0, $this->effectCount());
        }
        self::assertTrue($replayer->run('billing', 'event-1', static function (PDO $pdo): void {
            $pdo->exec('INSERT INTO effects VALUES (1)');
        }));
        self::assertFalse($handler->run('billing', 'event-1', self::unexpectedCallback(...)));
        self::assertTrue($handler->run('analytics', 'event-1', static function (PDO $pdo): void {
            $pdo->exec('INSERT INTO effects VALUES (2)');
        }));
        self::assertSame(2, $this->effectCount());
    }

    public function testFailedCommitDoesNotLeaveAReceipt(): void
    {
        $this->producer->exec('PRAGMA foreign_keys = ON');
        $this->producer->exec(
            'CREATE TABLE dependent_effects (
                effect_id INTEGER REFERENCES effects(id) DEFERRABLE INITIALLY DEFERRED
            )',
        );
        $handler = new IdempotentHandler($this->producer);
        $effect = static function (PDO $pdo): void {
            $pdo->exec('INSERT INTO dependent_effects VALUES (1)');
        };
        try {
            $handler->run('billing', 'event-1', $effect);
            self::fail('The deferred constraint should fail at commit.');
        } catch (PDOException $error) {
            self::assertStringContainsString('FOREIGN KEY', $error->getMessage());
        }
        self::assertFalse($this->producer->inTransaction());
        $this->producer->exec('INSERT INTO effects VALUES (1)');
        self::assertTrue($handler->run('billing', 'event-1', $effect));
        self::assertFalse($handler->run('billing', 'event-1', self::unexpectedCallback(...)));
    }

    public function testConcurrentHandlerCannotRunEffectBeforeReceiptCommits(): void
    {
        $handler = new IdempotentHandler($this->producer);
        $competitor = new IdempotentHandler($this->other);
        self::assertTrue($handler->run('billing', 'event-1', static function (PDO $pdo) use ($competitor): void {
            try {
                $competitor->run('billing', 'event-1', self::unexpectedCallback(...));
                self::fail('Expected the concurrent SQLite write to report lock contention.');
            } catch (PDOException $error) {
                self::assertStringContainsString('locked', $error->getMessage());
            }
            $pdo->exec('INSERT INTO effects VALUES (1)');
        }));
        self::assertFalse($competitor->run('billing', 'event-1', self::unexpectedCallback(...)));
        self::assertSame(1, $this->effectCount());
    }

    public function testHandlerRejectsAnAmbientTransaction(): void
    {
        $this->producer->beginTransaction();
        try {
            $this->expectException(LogicException::class);
            (new IdempotentHandler($this->producer))->run('billing', 'event-1', self::unexpectedCallback(...));
        } finally {
            self::assertTrue($this->producer->inTransaction());
            $this->producer->rollBack();
        }
    }

    private function message(): OutboxMessage
    {
        return new OutboxMessage('orders:1:paid', 'order.paid', '{"order":1}');
    }

    private function record(OutboxMessage $message): void
    {
        $this->producer->beginTransaction();
        self::assertTrue($this->outbox->record($message));
        $this->producer->commit();
    }

    private function effectCount(): int
    {
        $query = $this->other->query('SELECT COUNT(*) FROM effects');
        self::assertNotFalse($query);
        $count = $query->fetchColumn();
        self::assertIsInt($count);
        return $count;
    }

    private static function unexpectedCallback(): never
    {
        self::fail('The callback must not run.');
    }
}
