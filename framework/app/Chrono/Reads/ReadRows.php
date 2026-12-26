<?php

namespace App\Chrono\Reads;

use App\Auth\LegacyUser;
use Illuminate\Auth\AuthenticationException;
use PDO;

/** Shared row queries using the PDO handle of the current read transaction. */
final class ReadRows
{
    public static function account(PDO $pdo, int $identifier, bool $requireKnownRole = true): LegacyUser
    {
        $row = att_one($pdo, 'SELECT id,username,role,supervisor_id,auth_source FROM users WHERE id=?', [$identifier]);
        if ($row === null || ($requireKnownRole && ! in_array($row['role'], ['user', 'supervisor', 'admin'], true))) {
            throw new AuthenticationException;
        }

        return (new LegacyUser)->newFromBuilder($row, 'chrono');
    }

    public static function all(PDO $pdo, string $sql, array $arguments = []): array
    {
        $statement = $pdo->prepare($sql);
        try {
            $statement->execute($arguments);

            return $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
    }
}
