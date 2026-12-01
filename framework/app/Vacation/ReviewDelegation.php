<?php

namespace App\Vacation;

use App\Accounts\AccountLifecycleAuthority;
use AttendanceError;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PDO;

/** A bounded department-wide vacation-review assignment, independent of other approval scopes. */
final class ReviewDelegation
{
    public static function tables(): array
    {
        return [
            ['name' => 'vacation_review_delegations', 'presence' => 'required', 'primary_key' => ['id']],
            ['name' => 'vacation_review_revocations', 'presence' => 'required', 'primary_key' => ['delegation_id']],
        ];
    }

    public static function createStatements(): array
    {
        return [
            <<<'SQL'
CREATE TABLE vacation_review_delegations (
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 department_id INTEGER NOT NULL CHECK(department_id>0),
 department_label TEXT NOT NULL,
 reviewer_id INTEGER NOT NULL REFERENCES users(id) CHECK(reviewer_id>0),
 reviewer_generation INTEGER NOT NULL CHECK(reviewer_generation>0),
 created_by INTEGER NOT NULL REFERENCES users(id) CHECK(created_by>0),
 creator_generation INTEGER NOT NULL CHECK(creator_generation>0),
 start_date TEXT NOT NULL CHECK(length(start_date)=10 AND date(start_date,'+0 days') IS start_date),
 end_date TEXT NOT NULL CHECK(length(end_date)=10 AND date(end_date,'+0 days') IS end_date AND end_date>=start_date AND julianday(end_date)-julianday(start_date)<366),
 reason TEXT NOT NULL CHECK(length(CAST(reason AS BLOB)) BETWEEN 1 AND 1000 AND instr(reason,char(0))=0),
 created_at INTEGER NOT NULL CHECK(created_at>0)
) STRICT
SQL,
            <<<'SQL'
CREATE TABLE vacation_review_revocations (
 delegation_id INTEGER PRIMARY KEY REFERENCES vacation_review_delegations(id),
 revoked_by INTEGER NOT NULL REFERENCES users(id) CHECK(revoked_by>0),
 reason TEXT NOT NULL CHECK(length(CAST(reason AS BLOB)) BETWEEN 1 AND 1000 AND instr(reason,char(0))=0),
 revoked_at INTEGER NOT NULL CHECK(revoked_at>0)
) STRICT
SQL,
            'CREATE INDEX vacation_review_delegations_team_window ON vacation_review_delegations(department_id,start_date,end_date)',
            'CREATE INDEX vacation_review_delegations_reviewer_window ON vacation_review_delegations(reviewer_id,start_date,end_date)',
            <<<'SQL'
CREATE TRIGGER vacation_review_revocations_link BEFORE INSERT ON vacation_review_revocations
WHEN NOT EXISTS(SELECT 1 FROM vacation_review_delegations d WHERE d.id=NEW.delegation_id AND d.created_at<=NEW.revoked_at)
BEGIN SELECT RAISE(ABORT,'Vacation delegation required'); END
SQL,
            "CREATE TRIGGER vacation_review_delegations_immutable_update BEFORE UPDATE ON vacation_review_delegations BEGIN SELECT RAISE(ABORT,'Retain vacation delegation'); END",
            "CREATE TRIGGER vacation_review_delegations_immutable_delete BEFORE DELETE ON vacation_review_delegations BEGIN SELECT RAISE(ABORT,'Retain vacation delegation'); END",
            "CREATE TRIGGER vacation_review_revocations_immutable_update BEFORE UPDATE ON vacation_review_revocations BEGIN SELECT RAISE(ABORT,'Retain vacation delegation revocation'); END",
            "CREATE TRIGGER vacation_review_revocations_immutable_delete BEFORE DELETE ON vacation_review_revocations BEGIN SELECT RAISE(ABORT,'Retain vacation delegation revocation'); END",
        ];
    }

    /** WHERE fragment for the current requester row, with the fixed alias `u`. */
    public static function reviewPredicate(int $reviewerId): array
    {
        $today = self::today();
        $sql = <<<'SQL'
(u.id<>? AND u.account_status='active' AND EXISTS (
 SELECT 1 FROM vacation_review_delegations d
 JOIN departments team ON team.id=d.department_id
 JOIN users reviewer ON reviewer.id=d.reviewer_id
 JOIN users creator ON creator.id=d.created_by
 LEFT JOIN vacation_review_revocations removed ON removed.delegation_id=d.id
 WHERE d.department_id=u.department_id AND d.reviewer_id=?
 AND d.start_date<=? AND d.end_date>=? AND removed.delegation_id IS NULL
 AND reviewer.account_status='active' AND reviewer.role IN ('supervisor','admin')
 AND reviewer.auth_generation=d.reviewer_generation
 AND creator.account_status='active' AND creator.role='admin'
 AND creator.auth_generation=d.creator_generation
))
SQL;
        return [$sql, [$reviewerId, $reviewerId, $today, $today]];
    }

    public static function canReviewLocked(PDO $db, int $reviewerId, int $ownerId): bool
    {
        if (!$db->inTransaction()) { throw new LogicException('An admitted vacation-review snapshot is required.'); }
        if ($reviewerId === $ownerId || !self::hasPlanningSchema($db)) { return false; }
        [$predicate, $bindings] = self::reviewPredicate($reviewerId);
        return \att_one($db, 'SELECT u.id FROM users u WHERE u.id=? AND '.$predicate, [$ownerId, ...$bindings]) !== null;
    }

    public static function today(): string
    {
        return (new DateTimeImmutable('today', new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
    }

    /** Admin-only read of the active candidates and recorded assignment history. */
    public static function administrationLocked(PDO $db, AccountLifecycleAuthority $authority, int $page): array
    {
        self::assertAdministrator($db, $authority);
        if ($page < 1 || $page > 1000000) { throw new InvalidArgumentException('Ungültige Seite.'); }
        $today = self::today();
        $teams = $db->query('SELECT id,name FROM departments ORDER BY name,id')->fetchAll(PDO::FETCH_ASSOC);
        $reviewers = $db->query("SELECT id,username FROM users WHERE account_status='active' AND role IN ('supervisor','admin') ORDER BY username,id")
            ->fetchAll(PDO::FETCH_ASSOC);
        $total = (int)$db->query('SELECT COUNT(*) FROM vacation_review_delegations')->fetchColumn();
        $pages = max(1, (int)ceil($total / 25));
        $page = min($page, $pages);
        $statement = $db->prepare(<<<'SQL'
SELECT d.id,d.start_date,d.end_date,d.reason,d.created_at,d.created_by,d.reviewer_id,
       COALESCE(team.name,d.department_label) AS team,reviewer.username AS reviewer,
       creator.username AS creator,removed.revoked_at,removed.reason AS revocation_reason,
       removed.revoked_by,revoker.username AS revoker,
       CASE
         WHEN removed.delegation_id IS NOT NULL THEN 'revoked'
         WHEN d.end_date<? THEN 'expired'
         WHEN team.id IS NULL OR reviewer.account_status IS NOT 'active'
           OR COALESCE(reviewer.role,'') NOT IN ('admin','supervisor')
           OR reviewer.auth_generation IS NOT d.reviewer_generation
           OR creator.account_status IS NOT 'active' OR creator.role IS NOT 'admin'
           OR creator.auth_generation IS NOT d.creator_generation THEN 'inactive'
         WHEN d.start_date>? THEN 'scheduled'
         ELSE 'active'
       END AS state
FROM vacation_review_delegations d
LEFT JOIN departments team ON team.id=d.department_id
LEFT JOIN users reviewer ON reviewer.id=d.reviewer_id
LEFT JOIN users creator ON creator.id=d.created_by
LEFT JOIN vacation_review_revocations removed ON removed.delegation_id=d.id
LEFT JOIN users revoker ON revoker.id=removed.revoked_by
ORDER BY d.id DESC LIMIT 25 OFFSET CAST(? AS INTEGER)
SQL);
        try {
            $statement->execute([$today, $today, ($page - 1) * 25]);
            $history = $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally { $statement->closeCursor(); }
        return compact('today', 'teams', 'reviewers', 'history', 'page', 'pages');
    }

    /** Receive the authenticated actor and write under the same admitted writer lock as vacation decisions. */
    public static function applyLocked(PDO $db, AccountLifecycleAuthority $authority, array $input): array
    {
        self::assertAdministrator($db, $authority);
        $action = $input['action'] ?? null;
        $keys = match ($action) {
            'assign' => ['action', 'department_id', 'reviewer_id', 'start_date', 'end_date', 'reason'],
            'revoke' => ['action', 'delegation_id', 'reason'],
            default => throw new InvalidArgumentException('Ungültige Aktion für Urlaubsvertretung.'),
        };
        if (count($input) !== count($keys) || array_diff($keys, array_keys($input)) !== []) {
            throw new InvalidArgumentException('Nur die vollständigen Felder der gewählten Aktion senden.');
        }
        $reason = $input['reason'];
        if (!is_string($reason) || $reason === '' || trim($reason) !== $reason || strlen($reason) > 1000
            || preg_match('//u', $reason) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $reason) !== 0) {
            throw new InvalidArgumentException('Eine kurze gültige Begründung ist erforderlich.');
        }
        $now = time();
        if ($action === 'revoke') {
            return self::revokeLocked($db, $authority, VacationCommand::positiveInteger($input['delegation_id']), $reason, $now);
        }

        $departmentId = VacationCommand::positiveInteger($input['department_id']);
        $reviewerId = VacationCommand::positiveInteger($input['reviewer_id']);
        $start = $input['start_date'];
        $end = $input['end_date'];
        if (!is_string($start) || !is_string($end)) { throw new InvalidArgumentException('Zeitraum der Vertretung prüfen.'); }
        VacationCommand::range($start, $end);
        if ($start < self::today()) { throw new InvalidArgumentException('Die Vertretung beginnt frühestens heute.'); }
        $team = \att_one($db, 'SELECT id,name FROM departments WHERE id=?', [$departmentId]);
        $reviewer = \att_one($db, "SELECT id,auth_generation FROM users WHERE id=? AND account_status='active' AND role IN ('supervisor','admin')", [$reviewerId]);
        if ($team === null || $reviewer === null) { throw new AttendanceError('Team und aktive Freigabeperson prüfen.', 409); }

        $conflict = \att_one($db, <<<'SQL'
SELECT d.id FROM vacation_review_delegations d
JOIN users reviewer ON reviewer.id=d.reviewer_id
JOIN users creator ON creator.id=d.created_by
LEFT JOIN vacation_review_revocations removed ON removed.delegation_id=d.id
WHERE d.department_id=? AND d.start_date<=? AND d.end_date>=?
AND removed.delegation_id IS NULL
AND reviewer.account_status='active' AND reviewer.role IN ('supervisor','admin') AND reviewer.auth_generation=d.reviewer_generation
AND creator.account_status='active' AND creator.role='admin' AND creator.auth_generation=d.creator_generation
LIMIT 1
SQL, [$departmentId, $end, $start]);
        if ($conflict !== null) { throw new AttendanceError('Für dieses Team überschneidet sich der Zeitraum mit einer bestehenden Vertretung.', 409); }

        \att_exec($db, <<<'SQL'
INSERT INTO vacation_review_delegations(department_id,department_label,reviewer_id,reviewer_generation,created_by,creator_generation,start_date,end_date,reason,created_at)
VALUES(?,?,?,?,?,?,?,?,?,?)
SQL, [$departmentId, $team['name'], $reviewerId, $reviewer['auth_generation'], $authority->id, $authority->generation, $start, $end, $reason, $now]);
        return ['delegation_id' => VacationCommand::positiveInteger($db->lastInsertId()), 'revoked' => false];
    }

    private static function revokeLocked(PDO $db, AccountLifecycleAuthority $authority, int $delegationId, string $reason, int $now): array
    {
        $delegation = \att_one($db, 'SELECT created_at FROM vacation_review_delegations WHERE id=?', [$delegationId]);
        if ($delegation === null) { throw new AttendanceError('Vertretung nicht gefunden.', 404); }
        if ($delegation['created_at'] > $now) { throw new AttendanceError('Serverzeit prüfen.', 503); }
        $revocation = \att_one($db, 'SELECT revoked_by,reason FROM vacation_review_revocations WHERE delegation_id=?', [$delegationId]);
        if ($revocation !== null && ($revocation['revoked_by'] !== $authority->id || $revocation['reason'] !== $reason)) {
            throw new AttendanceError('Diese Vertretung wurde bereits entzogen.', 409);
        }
        if ($revocation === null) {
            \att_exec($db, 'INSERT INTO vacation_review_revocations(delegation_id,revoked_by,reason,revoked_at) VALUES(?,?,?,?)',
                [$delegationId, $authority->id, $reason, $now]);
        }
        return ['delegation_id' => $delegationId, 'revoked' => true];
    }

    private static function hasPlanningSchema(PDO $db): bool
    {
        return PlanningSchema::supportsVersions($db->query('SELECT version FROM app_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function assertAdministrator(PDO $db, AccountLifecycleAuthority $authority): void
    {
        if (!$db->inTransaction() || !self::hasPlanningSchema($db)) {
            throw new LogicException('An admitted V8 planning snapshot is required.');
        }
        $actor = \att_one($db, 'SELECT id,role,auth_source,password,account_status,auth_generation FROM users WHERE id=?', [$authority->id]);
        if ($actor === null || !$authority->matches($actor)) { throw new AttendanceError('Sitzung nicht mehr gültig. Bitte neu anmelden.', 401); }
        if ($authority->role !== 'admin') { throw new AttendanceError('Nur die Verwaltung darf Urlaubsvertretungen vergeben.', 403); }
    }
}
