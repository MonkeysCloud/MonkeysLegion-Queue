<?php

declare(strict_types=1);

namespace MonkeysLegion\Queue\Tests\Fixtures;

use MonkeysLegion\Database\Connection\ConnectionManager;
use PDO;

final class SqliteDatabase
{
    public static function inMemory(): ConnectionManager
    {
        return ConnectionManager::fromArray([
            'test' => [
                'driver' => 'sqlite',
                'memory' => true,
                'options' => [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ],
            ],
        ]);
    }
}
