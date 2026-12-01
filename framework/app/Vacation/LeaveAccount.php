<?php

namespace App\Vacation;

use AttendanceError;
use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/** Whole-day amounts are independent of the minutes credited to attendance. */
final class LeaveAccount
{
    public static function today(): string
    {
        return (new DateTimeImmutable('today', new DateTimeZone('Europe/Berlin')))->format('Y-m-d');
    }

    public static function effectiveDate(PDO $db): ?string
    {
        return \att_one($db, 'SELECT effective_on FROM vacation_account_activation WHERE id=1')['effective_on'] ?? null;
    }

    public static function year(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[0-9]{4}\z/', (string)$value)
            || (int)$value < 1900) {
            throw new InvalidArgumentException('Gültiges Urlaubsjahr erforderlich.');
        }
        return (int)$value;
    }

    public static function balance(PDO $db, int $user, int $year, ?int $exceptRequest = null): array
    {
        $posted = \att_one($db, 'SELECT COUNT(*) AS entries,COALESCE(SUM(days),0) AS days FROM vacation_allowances WHERE user_id=? AND year=?', [$user,$year]);
        $reserved = $approved = $taken = 0;
        $today = self::today();
        foreach (self::liveDays($db, $user, "$year-01-01", "$year-12-31", $exceptRequest) as $row) {
            if ($row['phase'] === 'reservation') {
                $reserved++;
            } elseif ($row['day'] < $today) {
                $taken++;
            } else {
                $approved++;
            }
        }
        return [
            'year' => $year, 'allowance' => (int)$posted['days'], 'reserved' => $reserved,
            'approved' => $approved, 'taken' => $taken,
            'available' => $posted['entries'] > 0 ? (int)$posted['days'] - $reserved - $approved - $taken : null,
        ];
    }

    private static function liveDays(PDO $db, int $user, string $start, string $end, ?int $exceptRequest): array
    {
        $s = $db->prepare(<<<'SQL'
SELECT d.day,d.phase
FROM vacation_account_days d LEFT JOIN vacation_requests r ON r.id=d.request_id
WHERE d.user_id=? AND d.day BETWEEN ? AND ?
AND (d.request_id IS NULL OR d.request_id<>CAST(? AS INTEGER))
AND ((d.phase='legacy' AND EXISTS(SELECT 1 FROM zeiterfassung z WHERE z.id=d.legacy_record_id AND z.user_id=d.user_id))
    OR (d.phase='reservation' AND r.state='pending')
    OR (d.phase='approval' AND r.state IN ('approved','cancel_pending')))
SQL);
        $s->execute([$user,$start,$end,$exceptRequest ?? 0]);
        try { return $s->fetchAll(PDO::FETCH_ASSOC); } finally { $s->closeCursor(); }
    }

    public static function recordAllowance(PDO $db, int $actor, array $input): void
    {
        $target = VacationCommand::positiveInteger($input['user_id'] ?? null);
        $year = self::year($input['year'] ?? null);
        $kind = $input['kind'] ?? null;
        $rawDays = $input['days'] ?? null;
        $reason = $input['reason'] ?? null;
        $command = $input['command_id'] ?? null;
        if (!in_array($kind, ['opening','entitlement','carry','adjustment'], true)
            || (!is_string($rawDays) && !is_int($rawDays)) || !preg_match('/\A-?(0|[1-9][0-9]{0,2})\z/', (string)$rawDays)
            || !is_string($reason) || trim($reason) === '' || strlen($reason) > 1000 || preg_match('//u',$reason) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $reason) !== 0 || !is_string($command) || preg_match('/\A[0-9a-f]{32}\z/', $command) !== 1) {
            throw new InvalidArgumentException('Art, ganze Urlaubstage und eine kurze Begründung angeben.');
        }
        $days = (int)$rawDays;
        if ($days < -366 || $days > 366 || ($days < 0 && $kind !== 'adjustment')) {
            throw new InvalidArgumentException('Urlaubstage liegen außerhalb des gültigen Bereichs.');
        }
        if (!\att_one($db, 'SELECT id FROM users WHERE id=?', [$target])) {
            throw new AttendanceError('Beschäftigtenkonto erforderlich.', 409);
        }
        $old = \att_one($db, 'SELECT user_id,year,kind,days,reason FROM vacation_allowances WHERE actor_id=? AND command_id=?', [$actor,$command]);
        if ($old !== null) {
            if ($old !== ['user_id'=>$target,'year'=>$year,'kind'=>$kind,'days'=>$days,'reason'=>$reason]) {
                throw new AttendanceError('Diese Vorgangskennung wurde bereits verwendet.',409);
            }
            return;
        }
        $prior = \att_one($db, "SELECT kind FROM vacation_allowances WHERE user_id=? AND year=? AND kind IN ('opening','entitlement','carry')", [$target,$year]);
        if ($kind !== 'adjustment' && \att_one($db,
            "SELECT id FROM vacation_allowances WHERE user_id=? AND year=? AND (kind=? OR kind='opening' OR ?='opening') AND kind<>'adjustment'", [$target,$year,$kind,$kind])) {
            throw new AttendanceError('Dieser Anfangswert ist bereits erfasst. Eine begründete Änderung verwenden.',409);
        }
        if ($kind === 'adjustment' && $prior === null) {
            throw new AttendanceError('Zuerst einen Anfangswert oder Anspruch erfassen.',409);
        }
        $balance = self::balance($db,$target,$year);
        if (($balance['available'] ?? 0) + $days < 0) {
            throw new AttendanceError('Damit würden bereits reservierte oder genehmigte Tage ungedeckt.',409);
        }
        \att_exec($db, 'INSERT INTO vacation_allowances(user_id,year,kind,days,reason,actor_id,occurred_at,command_id) VALUES(?,?,?,?,?,?,?,?)',
            [$target,$year,$kind,$days,$reason,$actor,time(),$command]);
    }

    /** V8 callers may reserve or approve only days backed by the local account. */
    public static function validateDays(PDO $db,int $user,array $dates,?int $exceptRequest=null): void
    {
        $byYear = [];
        foreach ($dates as $date) { $byYear[substr($date,0,4)][] = $date; }
        foreach ($byYear as $year => $days) {
            $balance = self::balance($db,$user,(int)$year,$exceptRequest);
            if ($balance['available'] === null || $balance['available'] < count($days)) {
                throw new AttendanceError('Nicht genug verfügbarer Urlaub für das Jahr '.$year.'. Anspruch oder Zeitraum prüfen.',409);
            }
            foreach (self::liveDays($db,$user,$year.'-01-01',$year.'-12-31',$exceptRequest) as $row) {
                if (in_array($row['day'],$days,true)) {
                    throw new AttendanceError('Für mindestens einen Tag ist bereits Urlaub reserviert oder genehmigt.',409);
                }
            }
        }
    }

    public static function workDays(PDO $db,int $user,string $start,string $end,string $effective): array
    {
        [$first,$last] = VacationCommand::range($start,$end);
        $days = [];
        foreach (new DatePeriod($first,new DateInterval('P1D'),$last->modify('+1 day')) as $local) {
            $day = $local->format('Y-m-d');
            if ($day >= $effective && \planned_minutes($db,$user,$day) > 0) { $days[] = $day; }
        }
        return $days;
    }

    /** Counted vacation can only relinquish its day through an audited release path. */
    public static function guardCorrection(PDO $db, array $original, bool $cancel, ?int $newStart): void
    {
        $effective = self::effectiveDate($db);
        if ($effective === null || !($original['absence_kind']==='Urlaub'
            || ($original['absence_kind']===null && $original['beschreibung']==='Urlaub'))) { return; }
        $day = self::dayOf(\booking_time($original['startzeit']));
        $newDay = $newStart===null ? $day : self::dayOf($newStart);
        if ($day < $effective && $newDay < $effective) { return; }
        if (\att_one($db,'SELECT record_id FROM vacation_credits WHERE record_id=?',[$original['id']])) {
            throw new AttendanceError('Genehmigten Urlaub im Urlaubsantrag stornieren und bei Bedarf neu beantragen.',409);
        }
        if (!$cancel && $newDay !== $day) {
            throw new AttendanceError('Urlaubstag stornieren und für das neue Datum separat beantragen.',409);
        }
    }

    public static function dayOf(int $timestamp): string
    {
        return (new DateTimeImmutable('@'.$timestamp))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
    }

    public static function saveDays(PDO $db,int $user,int $request,string $phase,array $dates): void
    {
        foreach ($dates as $date) {
            \att_exec($db, 'INSERT INTO vacation_account_days(user_id,day,phase,request_id) VALUES(?,?,?,?)', [$user,$date,$phase,$request]);
        }
    }
}
