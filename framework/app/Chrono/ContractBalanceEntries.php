<?php

namespace App\Chrono;

use App\Accounts\AccountLifecycleAuthority;
use AttendanceError;
use InvalidArgumentException;
use PDO;

final class ContractBalanceEntries
{
    public static function writeLocked(PDO $db, AccountLifecycleAuthority $authority, array $input): void
    {
        ContractAccountTerms::requireAdministrator($db, $authority);
        $keys = ['user_id', 'revision', 'effective_on', 'delta', 'reason', 'command_id'];
        if (count($input) !== count($keys) || array_diff($keys, array_keys($input)) !== []) {
            throw new InvalidArgumentException;
        }
        $user = ContractAccountTerms::identifier($input['user_id']);
        $revision = ContractAccountTerms::identifier($input['revision']);
        $effectiveOn = ContractPreviewInput::date($input['effective_on'])->format('Y-m-d');
        $minutes = ContractPreviewInput::minutes($input['delta']);
        [$reason, $command] = ContractAccountTerms::auditInput($input['reason'], $input['command_id']);
        if ($minutes === 0) {
            throw new InvalidArgumentException;
        }
        $entry = ['user_id' => $user, 'terms_revision' => $revision, 'effective_on' => $effectiveOn,
            'delta_minutes' => $minutes, 'reason' => $reason, 'actor_id' => $authority->id];
        $prior = \att_one($db, 'SELECT user_id,terms_revision,effective_on,delta_minutes,reason,actor_id
            FROM contract_balance_entries WHERE command_id=?', [$command]);
        if ($prior === $entry) {
            return;
        }
        $terms = ContractAccountTerms::current($db, $user);
        if ($prior !== null || $terms === null || $revision !== $terms['revision']) {
            throw new AttendanceError('Die Vertragsdaten haben sich geändert. Bitte neu laden.', 409);
        }
        if ($effectiveOn < $terms['opening_on'] || ($terms['employed_through'] !== null && $effectiveOn > $terms['employed_through'])) {
            throw new InvalidArgumentException;
        }
        \att_exec($db, 'INSERT INTO contract_balance_entries(user_id,terms_revision,effective_on,delta_minutes,reason,actor_id,occurred_at,command_id)
            VALUES(?,?,?,?,?,?,?,?)', [...array_values($entry), time(), $command]);
    }

    public static function assertTermsBounds(PDO $db, int $user, string $openingOn, ?string $through): void
    {
        $outside = \att_one($db, 'SELECT effective_on FROM contract_balance_entries
            WHERE user_id=? AND (effective_on<? OR effective_on>?)
            GROUP BY effective_on HAVING SUM(delta_minutes)<>0 LIMIT 1', [$user, $openingOn, $through ?? '9999-12-31']);
        if ($outside !== null) {
            throw new AttendanceError('Außerhalb des neuen Zeitraums liegen Saldokorrekturen.', 422);
        }
    }

    public static function byDay(PDO $db, int $user, string $from, string $through): array
    {
        $statement = $db->prepare('SELECT effective_on,SUM(delta_minutes) FROM contract_balance_entries
            WHERE user_id=? AND effective_on BETWEEN ? AND ? GROUP BY effective_on');
        $statement->execute([$user, $from, $through]);
        try {
            return $statement->fetchAll(PDO::FETCH_KEY_PAIR);
        } finally {
            $statement->closeCursor();
        }
    }

    public static function history(PDO $db, int $user, int $page): array
    {
        $statement = $db->prepare('SELECT effective_on,delta_minutes,reason,actor_id,occurred_at
            FROM contract_balance_entries WHERE user_id=? ORDER BY id DESC LIMIT 21 OFFSET ?');
        $statement->execute([$user, ($page - 1) * 20]);
        try {
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        return ['entries' => array_slice($rows, 0, 20), 'more' => count($rows) > 20];
    }
}
