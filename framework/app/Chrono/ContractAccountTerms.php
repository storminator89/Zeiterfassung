<?php

namespace App\Chrono;

use App\Accounts\AccountLifecycleAuthority;
use AttendanceError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use InvalidArgumentException;
use LogicException;
use PDO;

final class ContractAccountTerms
{
    private const SELECT_TERMS = 'SELECT revision,employed_from,employed_through,opening_on,opening_minutes,reason,actor_id,occurred_at
        FROM contract_account_terms WHERE user_id=? ORDER BY revision DESC';

    public static function current(PDO $db, int $user): ?array
    {
        self::requireSnapshot($db);
        return \att_one($db, self::SELECT_TERMS.' LIMIT 1', [$user]);
    }

    public static function history(PDO $db, int $user, int $page): array
    {
        self::requireSnapshot($db);
        $statement = $db->prepare(self::SELECT_TERMS.' LIMIT 21 OFFSET ?');
        $statement->execute([$user, ($page - 1) * 20]);
        try {
            $entries = $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        return ['entries' => array_slice($entries, 0, 20), 'more' => count($entries) > 20];
    }

    public static function requireAdministrator(PDO $db, AccountLifecycleAuthority $authority): void
    {
        self::requireSnapshot($db);
        $actor = \att_one($db, 'SELECT id,role,auth_source,password,account_status,auth_generation FROM users WHERE id=?', [$authority->id]);
        if ($actor === null || !$authority->matches($actor)) {
            throw new AuthenticationException;
        }
        if ($authority->role !== 'admin') {
            throw new AuthorizationException;
        }
    }

    public static function writeLocked(PDO $db, AccountLifecycleAuthority $authority, array $input, bool $hasBalanceEntries = false): void
    {
        self::requireAdministrator($db, $authority);
        $keys = ['user_id', 'revision', 'employed_from', 'employed_through', 'opening_on', 'opening', 'reason', 'command_id'];
        if (count($input) !== count($keys) || array_diff($keys, array_keys($input)) !== []) {
            throw new InvalidArgumentException;
        }

        $user = self::identifier($input['user_id']);
        $expected = self::identifier($input['revision'], allowZero: true);
        $openingOn = ContractPreviewInput::date($input['opening_on'])->format('Y-m-d');
        $parsed = ContractPreviewInput::from([
            'month' => substr($openingOn, 0, 7), 'opening' => $input['opening'],
            'employed_from' => $input['employed_from'], 'employed_through' => $input['employed_through'],
        ]);
        $from = $parsed->employedFrom->format('Y-m-d');
        $through = $parsed->employedThrough?->format('Y-m-d');
        [$reason, $command] = self::auditInput($input['reason'], $input['command_id']);
        if ($expected === PHP_INT_MAX || $openingOn < $from || ($through !== null && $openingOn > $through)) {
            throw new InvalidArgumentException;
        }
        if (\att_one($db, 'SELECT id FROM users WHERE id=?', [$user]) === null) {
            throw new AttendanceError('Konto nicht verfügbar.', 404);
        }
        $revision = [
            'user_id' => $user, 'revision' => $expected + 1, 'employed_from' => $from, 'employed_through' => $through,
            'opening_on' => $openingOn, 'opening_minutes' => $parsed->openingMinutes, 'reason' => $reason, 'actor_id' => $authority->id,
        ];
        $replay = \att_one($db, 'SELECT user_id,revision,employed_from,employed_through,opening_on,opening_minutes,reason,actor_id
            FROM contract_account_terms WHERE command_id=?', [$command]);
        if ($replay === $revision) {
            return;
        }
        $current = self::current($db, $user);
        if ($replay !== null || $expected !== ($current['revision'] ?? 0)) {
            throw new AttendanceError('Der Stand hat sich geändert. Bitte neu laden.', 409);
        }
        if ($hasBalanceEntries) {
            ContractBalanceEntries::assertTermsBounds($db, $user, $openingOn, $through);
        }
        \att_exec($db, 'INSERT INTO contract_account_terms(user_id,revision,employed_from,employed_through,opening_on,opening_minutes,reason,actor_id,occurred_at,command_id)
            VALUES(?,?,?,?,?,?,?,?,?,?)', [...array_values($revision), time(), $command]);
    }

    public static function auditInput(mixed $reason, mixed $command): array
    {
        $reason = is_string($reason) ? trim($reason) : '';
        if (strlen($reason) < 5 || strlen($reason) > 1000 || preg_match('//u', $reason) !== 1
            || preg_match('/[\x00-\x1F\x7F]/u', $reason) === 1
            || !is_string($command) || preg_match('/\A[0-9a-f]{32}\z/', $command) !== 1) {
            throw new InvalidArgumentException;
        }
        return [$reason, $command];
    }

    public static function identifier(mixed $value, bool $allowZero = false): int
    {
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) !== 1
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $allowZero ? 0 : 1]]) === false) {
            throw new InvalidArgumentException;
        }
        return (int) $value;
    }

    private static function requireSnapshot(PDO $db): void
    {
        if (!$db->inTransaction()) {
            throw new LogicException('An admitted contract account transaction is required.');
        }
    }
}
