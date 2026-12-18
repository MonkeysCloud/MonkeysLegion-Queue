<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Outbox;

use InvalidArgumentException;
use LogicException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/** @internal */
final readonly class PdoStore
{
    public function __construct(public PDO $pdo)
    {
        if (!in_array($pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['sqlite', 'pgsql'], true)) {
            throw new InvalidArgumentException('The outbox supports SQLite and PostgreSQL PDO connections.');
        }
        if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new InvalidArgumentException('The outbox requires PDO::ERRMODE_EXCEPTION.');
        }
    }

    public function requireAutocommit(): void
    {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('The outbox relay and idempotent handler require their own transaction boundary.');
        }
    }

    /** @param array<string, int|string> $parameters */
    public function execute(string $sql, array $parameters): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw new RuntimeException('Could not prepare outbox statement.');
        }
        foreach ($parameters as $name => $value) {
            if (!$statement->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR)) {
                throw new RuntimeException('Could not bind outbox statement parameters.');
            }
        }
        try {
            if (!$statement->execute()) {
                throw new RuntimeException('Could not execute outbox statement.');
            }
        } catch (Throwable $error) {
            // Release a failed SQLite statement before attempting transaction cleanup.
            $statement->closeCursor();
            throw $error;
        }
        return $statement;
    }
}
