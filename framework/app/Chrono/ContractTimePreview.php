<?php

namespace App\Chrono;

use DateTimeImmutable;
use LogicException;
use PDO;

/** A live calculation on one authenticated read snapshot. Nothing from the preview is stored. */
final class ContractTimePreview
{
    public static function fromSnapshot(PDO $db, int $owner, ContractPreviewInput $input, DateTimeImmutable $now): array
    {
        require_once dirname(__DIR__, 3).'/lib/reporting.php';
        require_once dirname(__DIR__, 3).'/lib/planning_snapshot.php';
        require_once dirname(__DIR__, 3).'/lib/legacy_timestamp_assessment.php';
        if (!$db->inTransaction() || $owner < 1) {
            throw new LogicException('An admitted own-account snapshot is required.');
        }
        $today = \booking_local_date($now->getTimestamp())->setTime(0, 0);
        $month = ContractPreviewInput::date($input->month.'-01');
        $first = max($month, $input->employedFrom);
        $last = $month->modify('last day of this month');
        if ($input->employedThrough !== null) {
            $last = min($last, $input->employedThrough);
        }
        $days = [];
        if ($first <= $last) {
            $planned = \planned_minutes_snapshot($db, $owner, $first->format('Y-m-d'), $last->format('Y-m-d'), requireValidMinutes: true);
            for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
                $date = $day->format('Y-m-d');
                $target = $planned($date);
                $days[$date] = [
                    'date' => $date, 'from' => $day->getTimestamp(), 'to' => $day->modify('+1 day')->getTimestamp(),
                    'elapsed' => $day < $today, 'target' => $target,
                    'work' => 0, 'credit' => 0, 'has_entry' => false, 'issues' => [], 'intervals' => [],
                ];
                if ($days[$date]['target'] === null) {
                    $days[$date]['issues']['model'] = true;
                }
            }
        }
        $elapsed = array_filter($days, static fn (array $row): bool => $row['elapsed']);
        if ($elapsed !== []) {
            self::collect($db, $owner, $days, $elapsed[array_key_first($elapsed)]['from'],
                $elapsed[array_key_last($elapsed)]['to'], $now->getTimestamp());
        }
        return self::summarize($days, $input->openingMinutes);
    }

    private static function collect(PDO $db, int $owner, array &$days, int $from, int $to, int $now): void
    {
        $records = $db->prepare(<<<'SQL'
SELECT id, startzeit, endzeit, pause, absence_kind, planned_minutes,
       CASE WHEN beschreibung IN ('Urlaub','Krankheit','Feiertag') THEN beschreibung END AS beschreibung
FROM zeiterfassung WHERE user_id = ? ORDER BY id
SQL);
        $records->execute([$owner]);
        // An open transaction supplies all bookings, actual breaks and pending corrections at the same instant.
        try {
            while (($row = $records->fetch(PDO::FETCH_ASSOC)) !== false) {
                self::addRecord($db, $owner, $days, $row, $from, $to, $now);
            }
        } finally {
            $records->closeCursor();
        }
        self::markPendingCorrections($db, $owner, $days, $from, $to);
        if (\att_one($db, 'SELECT version FROM app_migrations WHERE version=7') !== null) {
            $pending = $db->prepare("SELECT start_date,end_date FROM vacation_requests WHERE user_id=? AND state IN ('pending','cancel_pending') AND start_date<=? AND end_date>=?");
            $pending->execute([$owner, \booking_local_date($to - 1)->format('Y-m-d'), \booking_local_date($from)->format('Y-m-d')]);
            try {
                while (($request = $pending->fetch(PDO::FETCH_ASSOC)) !== false) {
                    foreach ($days as &$day) {
                        if ($day['elapsed'] && $day['date'] >= $request['start_date'] && $day['date'] <= $request['end_date']) {
                            $day['issues']['pending_leave'] = true;
                        }
                    }
                    unset($day);
                }
            } finally {
                $pending->closeCursor();
            }
        }
    }

    private static function addRecord(PDO $db, int $owner, array &$days, array $row, int $from, int $to, int $now): void
    {
        $start = self::epoch($row['startzeit']);
        $isOpen = $row['endzeit'] === null || $row['endzeit'] === '';
        $end = $isOpen ? null : self::epoch($row['endzeit']);
        $absence = \booking_is_absence($row);
        if ($start === null) {
            self::mark($days, $from, $to, 'invalid_record');
            return;
        }
        if ($start >= $to) {
            return;
        }
        $startDay = \booking_local_date($start)->setTime(0, 0);
        $bounds = $absence ? [$startDay->getTimestamp(), $startDay->modify('+1 day')->getTimestamp()]
            : [$start, $end === null ? $to : max($start + 1, $end)];
        if ($bounds[1] <= $from) {
            return;
        }
        if ($isOpen) {
            self::mark($days, $bounds[0], $bounds[1], 'open_record');
            return;
        }
        $calculation = \report_record_calculation($row);
        if ($end === null || $calculation['status'] !== 'completed' || (!$absence && $end > $now)) {
            self::mark($days, $bounds[0], $bounds[1], 'invalid_record');
            return;
        }
        $minutes = $calculation['minutes'];
        if ($absence) {
            $credit = $row['planned_minutes'];
            if ($minutes > 1440 || $calculation['pause'] !== 0 ||
                ($credit !== null && filter_var($credit, FILTER_VALIDATE_INT) !== $minutes)) {
                self::mark($days, $bounds[0], $bounds[1], 'invalid_record');
                return;
            }
            self::addDay($days, $startDay->format('Y-m-d'), $bounds[0], $bounds[1], 'credit', $minutes);
            return;
        }
        if ($end <= $startDay->modify('+1 day')->getTimestamp()) {
            self::addDay($days, $startDay->format('Y-m-d'), $start, $end, 'work', $minutes);
            return;
        }
        $breaks = self::datedBreaks($db, $owner, (int) $row['id'], $start, $end, $calculation['pause']);
        if ($breaks === null) {
            self::mark($days, $bounds[0], $bounds[1], 'unallocated_pause');
            return;
        }
        self::addSplitWork($days, $start, $end, $breaks, $minutes);
    }

    /** Match actual intervals to the current projection. Changed or aggregate-only pauses can't be dated. */
    private static function datedBreaks(PDO $db, int $owner, int $record, int $start, int $end, int $minutes): ?array
    {
        $session = \att_one($db, 'SELECT id,started_at,ended_at FROM work_sessions WHERE record_id=? AND user_id=?', [$record, $owner]);
        if ($session === null || $session['started_at'] !== $start || $session['ended_at'] !== $end) {
            return $minutes === 0 ? [] : null;
        }
        $s = $db->prepare('SELECT started_at,ended_at FROM break_intervals WHERE session_id=? ORDER BY started_at,id');
        $s->execute([$session['id']]);
        $breaks = $s->fetchAll(PDO::FETCH_ASSOC);
        $s->closeCursor();
        $previousEnd = $start;
        $total = 0;
        foreach ($breaks as $break) {
            if (!is_int($break['started_at']) || !is_int($break['ended_at']) || $break['started_at'] < $previousEnd
                || $break['ended_at'] < $break['started_at'] || $break['ended_at'] > $end) {
                return null;
            }
            $total += $break['ended_at'] - $break['started_at'];
            $previousEnd = $break['ended_at'];
        }
        return intdiv($total, 60) === $minutes ? $breaks : null;
    }

    private static function addSplitWork(array &$days, int $start, int $end, array $breaks, int $recordMinutes): void
    {
        foreach ($days as $date => $day) {
            if (!$day['elapsed'] || $day['to'] <= $start || $day['from'] >= $end) {
                continue;
            }
            $begin = max($start, $day['from']);
            $finish = min($end, $day['to']);
            // Round cumulative net work through each midnight. On the final day
            // use the stored row's total (gross and pause rounded separately).
            $throughFinish = $finish === $end ? $recordMinutes : self::workMinutesAt($start, $finish, $breaks);
            $minutes = $throughFinish - self::workMinutesAt($start, $begin, $breaks);
            self::addDay($days, $date, $begin, $finish, 'work', $minutes);
        }
    }

    private static function workMinutesAt(int $start, int $until, array $breaks): int
    {
        $paused = 0;
        foreach ($breaks as $break) {
            $paused += max(0, min($until, $break['ended_at']) - $break['started_at']);
        }
        return intdiv($until - $start - $paused, 60);
    }

    private static function addDay(array &$days, string $date, int $start, int $end, string $kind, int $minutes): void
    {
        if (!isset($days[$date]) || !$days[$date]['elapsed']) {
            return;
        }
        $days[$date][$kind] += $minutes;
        $days[$date]['has_entry'] = true;
        if ($start < $end) {
            $days[$date]['intervals'][] = [$start, $end];
        }
    }

    private static function mark(array &$days, int $from, int $to, string $issue): void
    {
        foreach ($days as &$day) {
            if ($day['elapsed'] && $day['from'] < $to && $day['to'] > $from) {
                $day['issues'][$issue] = true;
            }
        }
    }

    private static function markPendingCorrections(PDO $db, int $owner, array &$days, int $from, int $to): void
    {
        $s = $db->prepare(<<<'SQL'
SELECT a.record_id,a.proposed_start,a.proposed_end,a.cancel,
       CASE WHEN length(CAST(a.original_json AS BLOB))<=65536 THEN a.original_json END AS original_json,
       z.startzeit,z.endzeit,z.absence_kind,
       CASE WHEN z.beschreibung IN ('Urlaub','Krankheit','Feiertag') THEN z.beschreibung END AS beschreibung
FROM time_adjustments a LEFT JOIN zeiterfassung z ON z.id=a.record_id AND z.user_id=a.user_id
WHERE a.user_id=? AND a.status='pending'
SQL);
        $s->execute([$owner]);
        try {
            while (($row = $s->fetch(PDO::FETCH_ASSOC)) !== false) {
                $original = null;
                $absence = \booking_is_absence($row);
                if ($row['record_id'] !== null) {
                    $original = is_string($row['original_json']) ? json_decode($row['original_json'], true, 8) : null;
                    if ($row['startzeit'] !== null) {
                        self::markCorrectionSpan($days, self::epoch($row['startzeit']), self::epoch($row['endzeit']),
                            $absence, $from, $to);
                    }
                    $originalAbsence = is_array($original) && \booking_is_absence($original);
                    self::markCorrectionSpan($days, self::epoch($original['startzeit'] ?? null), self::epoch($original['endzeit'] ?? null),
                        $originalAbsence, $from, $to);
                    $absence = $absence || $originalAbsence;
                }
                if ($row['cancel'] !== 1) {
                    self::markCorrectionSpan($days, self::proposalEpoch($row['proposed_start']), self::proposalEpoch($row['proposed_end']),
                        $absence, $from, $to);
                }
            }
        } finally {
            $s->closeCursor();
        }
    }

    private static function markCorrectionSpan(array &$days, ?int $start, ?int $end, bool $absence, int $from, int $to): void
    {
        if ($start === null) {
            self::mark($days, $from, $to, 'pending_correction');
            return;
        }
        if ($absence) {
            $date = \booking_local_date($start)->setTime(0, 0);
            $start = $date->getTimestamp();
            $end = $date->modify('+1 day')->getTimestamp();
        }
        self::mark($days, $start, max($start + 1, $end ?? $to), 'pending_correction');
    }

    private static function proposalEpoch(mixed $value): ?int
    {
        // Supported UTC calendar range from year 0001 through 9999.
        return is_int($value) && $value >= -62135596800 && $value < 253402300800 ? $value : null;
    }

    private static function epoch(mixed $value): ?int
    {
        return \legacy_timestamp_assessment($value)['category'] === null ? \report_stored_epoch($value) : null;
    }

    private static function summarize(array $days, int $opening): array
    {
        $totals = ['target' => 0, 'work' => 0, 'credit' => 0];
        $result = [];
        $assessed = $unresolved = 0;
        foreach ($days as $day) {
            $issues = $day['issues'];
            $delta = $work = $credit = null;
            $state = 'planned';
            if ($day['elapsed']) {
                $assessed++;
                sort($day['intervals'], SORT_REGULAR);
                $previousEnd = null;
                foreach ($day['intervals'] as [$start, $end]) {
                    if ($previousEnd !== null && $start < $previousEnd) {
                        $issues['overlap'] = true;
                        break;
                    }
                    $previousEnd = $end;
                }
                $totals['target'] += $day['target'] ?? 0;
                if ($issues === []) {
                    $work = $day['work'];
                    $credit = $day['credit'];
                    $totals['work'] += $work;
                    $totals['credit'] += $credit;
                    $delta = $work + $credit - $day['target'];
                    $state = !$day['has_entry'] && $day['target'] > 0 ? 'missing' : 'calculated';
                } else {
                    $state = 'unresolved';
                    $unresolved++;
                }
            }
            $result[] = ['date' => $day['date'], 'target' => $day['target'], 'work' => $work, 'credit' => $credit,
                'delta' => $delta, 'state' => $state, 'issues' => array_keys($issues)];
        }
        $ready = $assessed > 0 && $unresolved === 0;
        return ['days' => $result, 'opening' => $opening, 'assessed' => $assessed,
            'unresolved' => $unresolved,
            'totals' => $ready ? $totals : null,
            'balance' => $ready ? $opening + $totals['work'] + $totals['credit'] - $totals['target'] : null];
    }
}
