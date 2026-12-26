<?php

namespace App\LegacyDatabase;

use PDO;
use RuntimeException;

/** Call after the profile's structural check, which also accepts absent lazy tables. */
final class FreshLoginBudgetTable
{
    public static function requireEmpty(PDO $target): void
    {
        $statement = $target->query("SELECT type FROM main.sqlite_schema WHERE name='login_attempts'");
        if ($statement === false) {
            throw new RuntimeException('The physical canonical fresh login-budget table is required.');
        }
        try {
            if ($statement->fetchColumn() !== 'table' || $statement->fetchColumn() !== false) {
                throw new RuntimeException('The physical canonical fresh login-budget table is required.');
            }
        } finally {
            if (! $statement->closeCursor()) {
                throw new RuntimeException('Fresh login-budget presence cursor was not closed.');
            }
        }

        $statement = $target->query('SELECT 1 FROM main.login_attempts LIMIT 1');
        if ($statement === false) {
            throw new RuntimeException('A fresh login-budget table must be empty.');
        }
        try {
            if ($statement->fetchColumn() !== false) {
                throw new RuntimeException('A fresh login-budget table must be empty.');
            }
        } finally {
            if (! $statement->closeCursor()) {
                throw new RuntimeException('Fresh login-budget emptiness cursor was not closed.');
            }
        }
    }
}
