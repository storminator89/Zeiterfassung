<?php

namespace App\LegacyDatabase;

use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Connectors\SQLiteConnector;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\SQLiteConnection;
use PDO;

/** Only the anonymous comparison databases use this factory. */
final class ReferenceDatabase
{
    public static function create(): PDO
    {
        $pdo = (new SQLiteConnector)->connect(['database' => ':memory:', 'busy_timeout' => 5000]);
        MemoryOnly::connection($pdo);

        return $pdo;
    }

    /** The empty migration ledger is part of every canonical schema. */
    public static function createLedger(PDO $pdo): void
    {
        MemoryOnly::connection($pdo);
        $name = 'chrono_schema_reference';
        $connection = new SQLiteConnection($pdo, ':memory:', '', ['name' => $name]);
        $resolver = new ConnectionResolver([$name => $connection]);
        $repository = new DatabaseMigrationRepository($resolver, V2Preflight::LEDGER);
        $repository->setSource($name);
        $repository->createRepository();
    }
}
