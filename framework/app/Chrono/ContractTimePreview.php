<?php

namespace App\Chrono;

use DateTimeImmutable;
use LogicException;
use PDO;

/** A live calculation on one authenticated read snapshot. Nothing from the preview is stored. */
final class ContractTimePreview
{
    private array $starts = [];
    private array $issueChanges = [];
    private array $active = [];
    private array $issues = [];

    private function __construct(private readonly int $from, private readonly int $to) {}

    public static function fromSnapshot(PDO $db, int $owner, ContractPreviewInput $input, DateTimeImmutable $now, bool $automatic = false): array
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
        $from = $automatic ? $input->employedFrom : $first;
        $totals = ['target' => 0, 'work' => 0, 'credit' => 0] + ($automatic ? ['balance_adjustment' => 0] : []);
        $opening = $automatic && ($first > $today || $first > $last) ? null : $input->openingMinutes;
        $result = [];
        $assessed = $unresolved = 0;
        $blockedOn = null;

        if ($first <= $last) {
            $until = min($today, $last->modify('+1 day'));
            $activity = new self($from->getTimestamp(), $until->getTimestamp());
            $adjustments = [];
            if ($from < $until) {
                $activity->collect($db, $owner, $now->getTimestamp());
                if ($automatic) {
                    $adjustments = ContractBalanceEntries::byDay($db, $owner, $from->format('Y-m-d'), $until->modify('-1 day')->format('Y-m-d'));
                }
            }

            $planned = \planned_minutes_snapshot($db, $owner, $from->format('Y-m-d'), $last->format('Y-m-d'), requireValidMinutes: true);
            // At most the selected month's rows are retained. The historical scan
            // consumes booking/issue endpoints in order and skips future history.
            for ($day = $from; $day <= $last; $day = $day->modify('+1 day')) {
                if ($day >= $today && $day < $first) {
                    $day = $first;
                }
                $date = $day->format('Y-m-d');
                $target = $planned($date);
                $row = $activity->day($day, $target, $day < $today, $adjustments[$date] ?? 0);
                if ($day < $first) {
                    if ($row['state'] === 'unresolved') {
                        $blockedOn ??= $date;
                    } elseif ($opening !== null) {
                        $opening += $row['delta'];
                    }
                    continue;
                }
                if ($day < $today) {
                    $assessed++;
                    if ($row['state'] === 'unresolved') {
                        $unresolved++;
                    } else {
                        foreach (array_keys($totals) as $key) {
                            $totals[$key] += $row[$key];
                        }
                    }
                }
                if (!$automatic) {
                    unset($row['balance_adjustment']);
                }
                $result[] = $row;
            }
        }
        if ($blockedOn !== null) {
            $opening = null;
        }
        $ready = $assessed > 0 && $unresolved === 0;
        return ['days' => $result, 'opening' => $opening, 'assessed' => $assessed, 'unresolved' => $unresolved,
            'totals' => $ready ? $totals : null,
            'balance' => $ready && $opening !== null
                ? $opening + $totals['work'] + $totals['credit'] + ($totals['balance_adjustment'] ?? 0) - $totals['target'] : null,
            'automatic' => $automatic, 'carry_blocked_on' => $blockedOn,
            'outside_account' => $automatic && $first > $last];
    }

    private function collect(PDO $db, int $owner, int $now): void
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
                $this->addRecord($db, $owner, $row, $now);
            }
        } finally {
            $records->closeCursor();
        }
        $this->markPendingCorrections($db, $owner);
        if (\att_one($db, 'SELECT version FROM app_migrations WHERE version=7') !== null) {
            $pending = $db->prepare("SELECT start_date,end_date FROM vacation_requests WHERE user_id=? AND state IN ('pending','cancel_pending') AND start_date<=? AND end_date>=?");
            $pending->execute([$owner, \booking_local_date($this->to - 1)->format('Y-m-d'), \booking_local_date($this->from)->format('Y-m-d')]);
            try {
                while (($request = $pending->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $start = \practice_date($request['start_date']);
                    $end = \practice_date($request['end_date'])->modify('+1 day');
                    $this->mark($start->getTimestamp(), $end->getTimestamp(), 'pending_leave');
                }
            } finally {
                $pending->closeCursor();
            }
        }
    }

    private function addRecord(PDO $db, int $owner, array $row, int $now): void
    {
        $start = self::epoch($row['startzeit']);
        $isOpen = $row['endzeit'] === null || $row['endzeit'] === '';
        $end = $isOpen ? null : self::epoch($row['endzeit']);
        $absence = \booking_is_absence($row);
        if ($start === null) {
            $this->mark($this->from, $this->to, 'invalid_record');
            return;
        }
        if ($start >= $this->to) {
            return;
        }
        $startDay = \booking_local_date($start)->setTime(0, 0);
        $bounds = $absence ? [$startDay->getTimestamp(), $startDay->modify('+1 day')->getTimestamp()]
            : [$start, $end === null ? $this->to : max($start + 1, $end)];
        if ($bounds[1] <= $this->from) {
            return;
        }
        if ($isOpen) {
            $this->mark($bounds[0], $bounds[1], 'open_record');
            return;
        }
        $calculation = \report_record_calculation($row);
        if ($end === null || $calculation['status'] !== 'completed' || (!$absence && $end > $now)) {
            $this->mark($bounds[0], $bounds[1], 'invalid_record');
            return;
        }
        $minutes = $calculation['minutes'];
        if ($absence) {
            $credit = $row['planned_minutes'];
            if ($minutes > 1440 || $calculation['pause'] !== 0 ||
                ($credit !== null && filter_var($credit, FILTER_VALIDATE_INT) !== $minutes)) {
                $this->mark($bounds[0], $bounds[1], 'invalid_record');
                return;
            }
            $this->addSpan($bounds[0], $bounds[1], 'credit', $minutes);
            return;
        }
        if ($end <= $startDay->modify('+1 day')->getTimestamp()) {
            $this->addSpan($start, $end, 'work', $minutes);
            return;
        }
        $breaks = self::datedBreaks($db, $owner, (int) $row['id'], $start, $end, $calculation['pause']);
        if ($breaks === null) {
            $this->mark($bounds[0], $bounds[1], 'unallocated_pause');
            return;
        }
        $this->addSpan($start, $end, 'work', $minutes, $breaks);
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

    private static function workMinutesAt(int $start, int $until, array $breaks): int
    {
        $paused = 0;
        foreach ($breaks as $break) {
            $paused += max(0, min($until, $break['ended_at']) - $break['started_at']);
        }
        return intdiv($until - $start - $paused, 60);
    }

    private function addSpan(int $start, int $end, string $kind, int $minutes, ?array $breaks = null): void
    {
        $date = \booking_local_date(max($this->from, $start))->format('Y-m-d');
        $this->starts[$date][] = [$start, $end, $kind, $minutes, $breaks];
    }

    private function mark(int $from, int $to, string $issue): void
    {
        $from = max($from, $this->from);
        $to = min($to, $this->to);
        if ($from >= $to) {
            return;
        }
        $first = \booking_local_date($from)->format('Y-m-d');
        $after = \booking_local_date($to - 1)->modify('+1 day')->format('Y-m-d');
        $this->issueChanges[$first][$issue] = ($this->issueChanges[$first][$issue] ?? 0) + 1;
        $this->issueChanges[$after][$issue] = ($this->issueChanges[$after][$issue] ?? 0) - 1;
    }

    private function markPendingCorrections(PDO $db, int $owner): void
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
                        $this->markCorrectionSpan(self::epoch($row['startzeit']), self::epoch($row['endzeit']),
                            $absence);
                    }
                    $originalAbsence = is_array($original) && \booking_is_absence($original);
                    $this->markCorrectionSpan(self::epoch($original['startzeit'] ?? null), self::epoch($original['endzeit'] ?? null),
                        $originalAbsence);
                    $absence = $absence || $originalAbsence;
                }
                if ($row['cancel'] !== 1) {
                    $this->markCorrectionSpan(self::proposalEpoch($row['proposed_start']), self::proposalEpoch($row['proposed_end']),
                        $absence);
                }
            }
        } finally {
            $s->closeCursor();
        }
    }

    private function markCorrectionSpan(?int $start, ?int $end, bool $absence): void
    {
        if ($start === null) {
            $this->mark($this->from, $this->to, 'pending_correction');
            return;
        }
        if ($absence) {
            $date = \booking_local_date($start)->setTime(0, 0);
            $start = $date->getTimestamp();
            $end = $date->modify('+1 day')->getTimestamp();
        }
        $this->mark($start, max($start + 1, $end ?? $this->to), 'pending_correction');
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

    private function day(DateTimeImmutable $day, ?int $target, bool $elapsed, int $adjustment): array
    {
        $date = $day->format('Y-m-d');
        $issues = $target === null ? ['model'] : [];
        $row = ['date' => $date, 'target' => $target, 'work' => null, 'credit' => null, 'delta' => null,
            'balance_adjustment' => $elapsed ? $adjustment : null, 'state' => 'planned', 'issues' => $issues];
        if (!$elapsed) {
            return $row;
        }

        foreach ($this->issueChanges[$date] ?? [] as $issue => $change) {
            $this->issues[$issue] = ($this->issues[$issue] ?? 0) + $change;
        }
        unset($this->issueChanges[$date]);
        $issues = [...$issues, ...array_keys(array_filter($this->issues))];
        $this->active = [...$this->active, ...($this->starts[$date] ?? [])];
        unset($this->starts[$date]);
        $from = $day->getTimestamp();
        $to = $day->modify('+1 day')->getTimestamp();
        $work = $credit = 0;
        $intervals = [];
        $hasEntry = $this->active !== [];
        foreach ($this->active as $index => [$start, $end, $kind, $minutes, $breaks]) {
            $begin = max($start, $from);
            $finish = min($end, $to);
            if ($end <= $to) {
                unset($this->active[$index]);
            }
            if ($breaks !== null) {
                // Use cumulative minutes at midnight and the stored row's net
                // minutes on the final day. This keeps both months consistent.
                $through = $finish === $end ? $minutes : self::workMinutesAt($start, $finish, $breaks);
                $minutes = $through - self::workMinutesAt($start, $begin, $breaks);
            }
            if ($kind === 'work') {
                $work += $minutes;
            } else {
                $credit += $minutes;
            }
            if ($begin < $finish) {
                $intervals[] = [$begin, $finish];
            }
        }
        sort($intervals, SORT_REGULAR);
        $previousEnd = null;
        foreach ($intervals as [$start, $end]) {
            if ($previousEnd !== null && $start < $previousEnd) {
                $issues[] = 'overlap';
                break;
            }
            $previousEnd = $end;
        }
        if ($issues !== []) {
            return array_replace($row, ['state' => 'unresolved', 'issues' => $issues]);
        }
        $missing = !$hasEntry && $target > 0;
        return array_replace($row, ['work' => $work, 'credit' => $credit, 'delta' => $work + $credit + $adjustment - $target,
            'state' => $missing ? 'missing' : 'calculated']);
    }
}
