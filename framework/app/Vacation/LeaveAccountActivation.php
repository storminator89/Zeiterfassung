<?php

namespace App\Vacation;

use AttendanceError;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/** Confirm a one-time opening snapshot before enforcing annual balances. */
final class LeaveAccountActivation
{
    public static function preview(PDO $db, string $effective): array
    {
        VacationCommand::range($effective,$effective);
        $today = LeaveAccount::today();
        if ($effective < $today || $effective > (new DateTimeImmutable($today))->modify('+1 year')->format('Y-m-d')) {
            throw new InvalidArgumentException('Stichtag zwischen heute und einem Jahr in der Zukunft wählen.');
        }
        if (LeaveAccount::effectiveDate($db) !== null) {
            throw new AttendanceError('Das Urlaubskonto wurde bereits aktiviert.',409);
        }
        $items = [];
        $issues = [];
        $mappings = $db->query(<<<'SQL'
SELECT c.request_id,c.record_id,c.original_json,r.user_id,r.revision,z.startzeit AS current_start,
       z.absence_kind AS current_kind,z.user_id AS current_owner,z.endzeit AS current_end,
       z.pause AS current_pause,z.beschreibung AS current_description,z.standort AS current_location,
       z.planned_minutes AS current_minutes
FROM vacation_credits c JOIN vacation_requests r ON r.id=c.request_id
LEFT JOIN zeiterfassung z ON z.id=c.record_id
WHERE r.state IN ('approved','cancel_pending')
ORDER BY c.request_id,c.record_id
SQL)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($mappings as $row) {
            $original = json_decode($row['original_json'],true,16,JSON_THROW_ON_ERROR);
            $originalDay = self::localDay($original['startzeit']);
            $currentDay = $row['current_start'] === null ? null : self::localDay($row['current_start']);
            if ($originalDay < $effective && ($currentDay === null || $currentDay < $effective)) { continue; }
            $current = ['id'=>$row['record_id'],'startzeit'=>$row['current_start'],'endzeit'=>$row['current_end'],
                'pause'=>$row['current_pause'],'beschreibung'=>$row['current_description'],'standort'=>$row['current_location'],
                'user_id'=>$row['current_owner'],'absence_kind'=>$row['current_kind'],'planned_minutes'=>$row['current_minutes']];
            if ($current !== $original) {
                $issues[] = 'Urlaubsfreigabe #'.$row['request_id'].' und Buchung #'.$row['record_id'].' weichen voneinander ab.';
                continue;
            }
            $items[] = ['user_id'=>$row['user_id'],'day'=>$currentDay,'phase'=>'approval','request_id'=>$row['request_id'],
                'record_id'=>$row['record_id'],'revision'=>$row['revision']];
        }
        $legacy = $db->query(<<<'SQL'
SELECT z.id,z.user_id,z.startzeit,z.endzeit FROM zeiterfassung z
WHERE (z.absence_kind='Urlaub' OR (z.absence_kind IS NULL AND z.beschreibung='Urlaub'))
  AND NOT EXISTS(SELECT 1 FROM vacation_credits c WHERE c.record_id=z.id)
ORDER BY z.id
SQL)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($legacy as $row) {
            $day = self::localDay($row['startzeit']);
            if ($day < $effective) { continue; }
            if ($row['endzeit'] === null) {
                $issues[] = 'Offene Urlaubsbuchung #'.$row['id'].' klären.';
                continue;
            }
            $items[] = ['user_id'=>$row['user_id'],'day'=>$day,'phase'=>'legacy','request_id'=>null,'record_id'=>$row['id'],'revision'=>null];
        }
        $pending = $db->prepare("SELECT id,user_id,start_date,end_date,revision FROM vacation_requests WHERE state='pending' AND end_date>=? ORDER BY id");
        $pending->execute([$effective]);
        $requests = $pending->fetchAll(PDO::FETCH_ASSOC);
        $pending->closeCursor();
        foreach ($requests as $row) {
            foreach (LeaveAccount::workDays($db,$row['user_id'],$row['start_date'],$row['end_date'],$effective) as $day) {
                $items[] = ['user_id'=>$row['user_id'],'day'=>$day,'phase'=>'reservation','request_id'=>$row['id'],
                    'record_id'=>null,'revision'=>$row['revision']];
            }
        }
        $seen = [];
        $accounts = [];
        foreach ($items as $item) {
            $user = $item['user_id'];
            $day = $item['day'];
            $year = (int)substr($day,0,4);
            if (isset($seen[$user][$day])) { $issues[] = 'Überlappende Urlaubstage für Konto #'.$user.' am '.$day.'.'; }
            $seen[$user][$day] = true;
            $accounts[$user][$year] ??= ['reserved'=>0,'approved'=>0];
            $accounts[$user][$year][$item['phase']==='reservation'?'reserved':'approved']++;
        }
        $summary = [];
        $opening = $db->query('SELECT user_id,year,SUM(days) AS allowance FROM vacation_allowances GROUP BY user_id,year ORDER BY user_id,year');
        foreach ($opening->fetchAll(PDO::FETCH_ASSOC) as $row) { $accounts[$row['user_id']][$row['year']] ??= ['reserved'=>0,'approved'=>0]; }
        foreach ($accounts as $user => $years) {
            foreach ($years as $year => $counts) {
                $budget = LeaveAccount::balance($db,$user,$year)['available'];
                $needed = $counts['reserved']+$counts['approved'];
                if ($budget === null || $budget < $needed) { $issues[] = 'Urlaubsbestand für Konto #'.$user.' ('.$year.') reicht für vorgemerkte Tage nicht aus.'; }
                $summary[] = ['user_id'=>$user,'year'=>$year,'opening'=>$budget] + $counts + ['available'=>$budget === null ? null : $budget-$needed];
            }
        }
        if ($summary === []) { $issues[] = 'Mindestens einen bestätigten Urlaubsbestand hinterlegen.'; }
        $preview = ['effective_on'=>$effective,'summary'=>$summary,'items'=>$items,'issues'=>array_values(array_unique($issues))];
        return $preview + ['hash'=>hash('sha256',json_encode($preview,JSON_THROW_ON_ERROR))];
    }

    public static function activate(PDO $db,int $actor,string $effective,string $hash): void
    {
        $prior = \att_one($db,'SELECT effective_on,source_sha256 FROM vacation_account_activation WHERE id=1');
        if ($prior !== null && $prior['effective_on'] === $effective && hash_equals($prior['source_sha256'],$hash)) { return; }
        $preview = self::preview($db,$effective);
        if ($preview['issues'] !== [] || !hash_equals($preview['hash'],$hash)) {
            throw new AttendanceError('Die Ausgangswerte oder Buchungen haben sich geändert. Vorschau erneut prüfen.',409);
        }
        \att_exec($db,'INSERT INTO vacation_account_activation(id,effective_on,actor_id,activated_at,source_sha256) VALUES(1,?,?,?,?)',
            [$effective,$actor,time(),$hash]);
        foreach ($preview['items'] as $item) {
            if ($item['phase'] === 'legacy') {
                \att_exec($db,'INSERT INTO vacation_account_days(user_id,day,phase,legacy_record_id) VALUES(?,?,\'legacy\',?)',
                    [$item['user_id'],$item['day'],$item['record_id']]);
            } else {
                LeaveAccount::saveDays($db,$item['user_id'],$item['request_id'],$item['phase'],[$item['day']]);
            }
        }
    }

    private static function localDay(string $value): string
    {
        return LeaveAccount::dayOf(\booking_time($value));
    }
}
