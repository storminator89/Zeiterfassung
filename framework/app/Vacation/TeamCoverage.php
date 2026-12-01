<?php

namespace App\Vacation;

use App\Accounts\AccountLifecycleAuthority;
use AttendanceError;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PDO;

/** Department-level outlook in an existing read snapshot or the vacation writer lock. */
final class TeamCoverage
{
    public static function tables(): array
    {
        return [['name' => 'vacation_team_minimums', 'presence' => 'required', 'primary_key' => ['id']]];
    }

    public static function createStatements(): array
    {
        return [
            <<<'SQL'
CREATE TABLE vacation_team_minimums(
 id INTEGER PRIMARY KEY AUTOINCREMENT,
 department_id INTEGER NOT NULL CHECK(typeof(department_id)='integer' AND department_id>0),
 weekday INTEGER NOT NULL CHECK(typeof(weekday)='integer' AND weekday BETWEEN 1 AND 7),
 minimum INTEGER CHECK(minimum IS NULL OR (typeof(minimum)='integer' AND minimum BETWEEN 0 AND 10000)),
 changed_by INTEGER NOT NULL REFERENCES users(id) CHECK(typeof(changed_by)='integer' AND changed_by>0),
 changed_at INTEGER NOT NULL CHECK(typeof(changed_at)='integer' AND changed_at>0),
 reason TEXT NOT NULL CHECK(typeof(reason)='text' AND length(CAST(reason AS BLOB)) BETWEEN 1 AND 1000 AND instr(reason,char(0))=0)
)
SQL,
            'CREATE INDEX vacation_team_minimum_weekday ON vacation_team_minimums(department_id,weekday,id DESC)',
            "CREATE TRIGGER immutable_vacation_team_minimums_update BEFORE UPDATE ON vacation_team_minimums BEGIN SELECT RAISE(ABORT,'Retain team minimum history'); END",
            "CREATE TRIGGER immutable_vacation_team_minimums_delete BEFORE DELETE ON vacation_team_minimums BEGIN SELECT RAISE(ABORT,'Retain team minimum history'); END",
        ];
    }

    public static function weekLocked(PDO $db, AccountLifecycleAuthority $authority, ?int $department, ?string $date): array
    {
        self::ready($db);
        $actor = self::currentActor($db, $authority);
        $week = \calendar_visible_week($date, new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')));
        $teams = match ($actor['role']) {
            'admin' => self::rows($db, 'SELECT id,name FROM departments ORDER BY name,id'),
            'supervisor' => self::rows($db, "SELECT d.id,d.name FROM departments d WHERE d.id=? OR EXISTS (
                SELECT 1 FROM users u WHERE u.department_id=d.id AND u.supervisor_id=? AND u.account_status='active') ORDER BY d.name,d.id",
                [$actor['department_id'], $actor['id']]),
            default => self::rows($db, 'SELECT id,name FROM departments WHERE id=?', [$actor['department_id']]),
        };
        $selected = $department === null ? ($teams[0] ?? null) : null;
        if ($department !== null) {
            foreach ($teams as $team) {
                if ($team['id'] === $department) { $selected = $team; break; }
            }
            if ($selected === null) { throw new AttendanceError('Keine Berechtigung für dieses Team.', 403); }
        }
        $start = $week['start']->format('Y-m-d');
        $end = $week['end']->modify('-1 day')->format('Y-m-d');
        $settings = $selected === null ? null : self::settings($db, $selected['id']);
        $days = $selected === null ? [] : self::project($db, $selected['id'], $start, $end, $settings['minimums']);

        return ['teams' => $teams, 'selected' => $selected, 'days' => $days, 'from' => $start, 'through' => $end,
            'previous' => $week['previous'], 'next' => $week['next'], 'today' => $week['today'],
            'settings' => $actor['role'] === 'admin' ? $settings : null];
    }

    /** Called only after authorizing this exact request, in the same snapshot as its credit plan. */
    public static function approvalPreviewLocked(PDO $db, array $request, array $plan): array
    {
        self::ready($db);
        $team = \att_one($db, 'SELECT d.id,d.name FROM departments d JOIN users u ON u.department_id=d.id WHERE u.id=?', [$request['user_id']]);
        if ($team === null) {
            return ['team' => null, 'days' => [], 'warning' => false, 'incomplete' => false];
        }
        $creditDays = [];
        foreach ($plan['days'] as $day) {
            if ($day['minutes'] > 0) { $creditDays[$day['day']] = true; }
        }
        $days = [];
        $warning = false;
        $incomplete = false;
        if ($creditDays !== []) {
            $settings = self::settings($db, $team['id']);
            $projection = self::project($db, $team['id'], array_key_first($creditDays), array_key_last($creditDays),
                $settings['minimums'], (int) $request['user_id'], (int) $request['id']);
            foreach ($projection as $day) {
                if (!isset($creditDays[$day['date']])) { continue; }
                $days[] = $day;
                $warning = $warning || $day['shortfall'];
                $incomplete = $incomplete || !$day['complete'];
            }
        }
        return ['team' => $team['name'], 'days' => $days, 'warning' => $warning, 'incomplete' => $incomplete];
    }

    /** All affected weekdays are committed together with an optimistic settings revision. */
    public static function changeLocked(PDO $db, AccountLifecycleAuthority $authority, array $input): void
    {
        self::ready($db);
        $actor = self::currentActor($db, $authority);
        if ($actor['role'] !== 'admin') { throw new AttendanceError('Nur die Verwaltung darf Mindestbesetzungen ändern.', 403); }
        if (count($input) !== 4 || array_diff(['department_id','version','minimum','reason'], array_keys($input)) !== []) {
            throw new InvalidArgumentException('Eingaben für die Mindestbesetzung prüfen.');
        }
        $department = VacationCommand::positiveInteger($input['department_id']);
        if (\att_one($db, 'SELECT id FROM departments WHERE id=?', [$department]) === null) {
            throw new AttendanceError('Team ist nicht mehr verfügbar.', 409);
        }
        $reason = $input['reason'];
        if (!is_string($reason) || $reason === '' || strlen($reason) > 1000 || trim($reason) !== $reason
            || preg_match('//u', $reason) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $reason) !== 0) {
            throw new InvalidArgumentException('Eine kurze Begründung ist erforderlich.');
        }
        $minimums = $input['minimum'];
        if (!is_array($minimums) || count($minimums) !== 7 || array_diff(range(1,7), array_keys($minimums)) !== []) {
            throw new InvalidArgumentException('Mindestbesetzungen für alle sieben Wochentage senden.');
        }
        foreach ($minimums as &$minimum) {
            if ($minimum === '' || $minimum === null) { $minimum = null; continue; }
            if (!is_string($minimum) || preg_match('/\A(?:0|[1-9][0-9]{0,3}|10000)\z/', $minimum) !== 1) {
                throw new InvalidArgumentException('Eine Mindestbesetzung muss eine ganze Zahl zwischen 0 und 10000 sein.');
            }
            $minimum = (int) $minimum;
        }
        unset($minimum);
        $settings = self::settings($db, $department);
        if (!is_string($input['version']) || !hash_equals($settings['version'], $input['version'])) {
            throw new AttendanceError('Mindestbesetzung wurde inzwischen geändert. Neu laden und prüfen.', 409);
        }
        $now = time();
        foreach ($minimums as $weekday => $minimum) {
            if ($settings['minimums'][$weekday] === $minimum) { continue; }
            \att_exec($db, 'INSERT INTO vacation_team_minimums(department_id,weekday,minimum,changed_by,changed_at,reason) VALUES(?,?,?,?,?,?)',
                [$department, $weekday, $minimum, $actor['id'], $now, $reason]);
        }
    }

    /** Never returns people, absence kinds, reasons or request identifiers. */
    private static function project(PDO $db, int $department, string $first, string $last, array $minimums,
        ?int $requestOwner = null, ?int $excludeRequest = null): array
    {
        $start = \practice_date($first);
        $end = \practice_date($last)->modify('+1 day');
        $people = self::rows($db, "SELECT id FROM users WHERE department_id=? AND account_status='active' ORDER BY id", [$department]);
        $holidayDays = array_fill_keys(array_column(self::rows($db, 'SELECT datum FROM Feiertage WHERE datum>=? AND datum<=?', [$first, $last]), 'datum'), true);
        $dates = [];
        for ($date = $start; $date < $end; $date = $date->modify('+1 day')) {
            $key = $date->format('Y-m-d');
            $dates[$key] = isset($holidayDays[$key]) ? null : $minimums[(int) $date->format('N')];
        }
        $scheduled = array_fill_keys(array_keys($dates), []);
        foreach ($people as $person) {
            $plannedMinutes = \planned_minutes_snapshot($db, $person['id'], $first, $last);
            foreach ($dates as $date => $_) {
                if ($plannedMinutes($date) > 0) { $scheduled[$date][$person['id']] = true; }
            }
        }
        [$absent, $unclear, $unknownDate] = self::confirmedAbsences($db, $department, $start, $end);
        $pending = self::rows($db, "SELECT r.user_id,r.start_date,r.end_date FROM vacation_requests r JOIN users u ON u.id=r.user_id
            WHERE u.department_id=? AND u.account_status='active' AND r.state='pending' AND r.start_date<=? AND r.end_date>=?
            AND r.id<>?", [$department, $last, $first, $excludeRequest ?? 0]);
        $pendingDays = array_fill_keys(array_keys($dates), []);
        foreach ($pending as $request) {
            $from = \practice_date(max($first, $request['start_date']));
            $through = \practice_date(min($last, $request['end_date']));
            for ($day = $from; $day <= $through; $day = $day->modify('+1 day')) {
                $key = $day->format('Y-m-d');
                $owner = $request['user_id'];
                if (isset($scheduled[$key][$owner])) { $pendingDays[$key][$owner] = true; }
            }
        }
        $result = [];
        foreach ($dates as $date => $minimum) {
            $planned = $scheduled[$date];
            $available = array_diff_key($planned, $absent[$date] ?? []);
            $complete = $planned === [] || (!$unknownDate && array_intersect_key($planned, $unclear[$date] ?? []) === []);
            $remaining = $complete ? count($available) : null;
            $requestReducesCoverage = $requestOwner !== null && isset($available[$requestOwner]);
            $remainingAfter = $remaining === null ? null : $remaining - (int) $requestReducesCoverage;
            $result[] = ['date' => $date, 'scheduled' => count($planned),
                'confirmed_absent' => $complete ? count($planned) - $remaining : null,
                'pending' => count($pendingDays[$date]), 'remaining' => $remaining, 'remaining_after' => $remainingAfter,
                'minimum' => $minimum, 'shortfall' => $minimum !== null && $remainingAfter !== null && $remainingAfter < $minimum,
                'complete' => $complete];
        }
        return $result;
    }

    private static function confirmedAbsences(PDO $db, int $department, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        if (!$db->createFunction('chrono_coverage_epoch', 'report_stored_epoch', 1)) {
            throw new LogicException('Team coverage requires exact stored date parsing.');
        }
        $rows = self::rows($db, "SELECT z.user_id,z.startzeit,z.endzeit,z.pause FROM zeiterfassung z JOIN users u ON u.id=z.user_id
            WHERE u.department_id=? AND u.account_status='active'
            AND (z.absence_kind IN ('Urlaub','Krankheit') OR (COALESCE(z.absence_kind,'')='' AND z.beschreibung IN ('Urlaub','Krankheit')))
            AND ((chrono_coverage_epoch(z.startzeit)>=CAST(? AS INTEGER) AND chrono_coverage_epoch(z.startzeit)<CAST(? AS INTEGER))
                OR chrono_coverage_epoch(z.startzeit) IS NULL)", [$department, $start->getTimestamp(), $end->getTimestamp()]);
        $confirmed = [];
        $unclear = [];
        $unknownDate = false;
        foreach ($rows as $record) {
            $calculation = \report_record_calculation($record);
            if ($calculation['day'] === null) { $unknownDate = true; continue; }
            if ($calculation['status'] !== 'completed') {
                $unclear[$calculation['day']][$record['user_id']] = true;
            } elseif ($calculation['minutes'] > 0) {
                $confirmed[$calculation['day']][$record['user_id']] = true;
            }
        }
        return [$confirmed, $unclear, $unknownDate];
    }

    private static function settings(PDO $db, int $department): array
    {
        $rows = self::rows($db, 'SELECT m.id,m.weekday,m.minimum FROM vacation_team_minimums m
            WHERE m.department_id=? AND m.id=(SELECT MAX(n.id) FROM vacation_team_minimums n
            WHERE n.department_id=m.department_id AND n.weekday=m.weekday) ORDER BY m.weekday', [$department]);
        $values = array_fill_keys(range(1,7), null);
        foreach ($rows as $row) { $values[$row['weekday']] = $row['minimum']; }
        return ['minimums' => $values, 'version' => hash('sha256', json_encode([$department,$rows], JSON_THROW_ON_ERROR))];
    }

    private static function currentActor(PDO $db, AccountLifecycleAuthority $authority): array
    {
        $actor = \att_one($db, 'SELECT id,password,auth_source,role,account_status,auth_generation,department_id FROM users WHERE id=?', [$authority->id]);
        if ($actor === null || !$authority->matches($actor)) { throw new AttendanceError('Bitte erneut anmelden.', 401); }
        return $actor;
    }

    private static function ready(PDO $db): void
    {
        require_once dirname(__DIR__, 3).'/lib/attendance.php';
        require_once dirname(__DIR__, 3).'/lib/planning_snapshot.php';
        require_once dirname(__DIR__, 3).'/lib/calendar_range.php';
        if (!$db->inTransaction()) { throw new LogicException('An admitted planning snapshot is required.'); }
    }

    private static function rows(PDO $db, string $sql, array $params = []): array
    {
        $statement = $db->prepare($sql);
        try {
            $statement->execute($params);
            return $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
    }
}
