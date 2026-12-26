<?php

namespace App\Chrono\Reads;

use App\Auth\LegacyUser;
use App\Chrono\LiveAttendanceTiming;
use App\Chrono\OwnStoredValuesExportReads;
use App\Chrono\TodayProgress;
use App\Chrono\WeekOverview;
use PDO;

final readonly class AttendanceQueries implements OwnStoredValuesExportReads
{
    public function __construct(private AuthorizedSnapshot $snapshot) {}

    public function attendanceStatus(?string $receiptReference = null): array
    {
        return $this->snapshot->web(function (PDO $pdo, LegacyUser $actor) use ($receiptReference): array {
            $records = ReadRows::all($pdo,
                'SELECT id,CAST(id AS TEXT) AS id_string,startzeit,endzeit,pause,absence_kind,planned_minutes FROM zeiterfassung WHERE user_id=? ORDER BY id DESC LIMIT 30',
                [$actor->getKey()]);

            // Match native web status: full own context and state share this snapshot.
            // Keep apiAttendanceStatus()'s independent raw API wire unchanged.
            $context = ReadRows::all($pdo, 'SELECT * FROM zeiterfassung WHERE user_id=?', [$actor->getKey()]);
            $today = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin'));

            $status = attendance_status($pdo, (int) $actor->getKey());
            $sessions = ReadRows::all($pdo,
                'SELECT id,record_id,started_at,ended_at FROM work_sessions WHERE user_id=? AND ended_at IS NULL ORDER BY id LIMIT 2',
                [$actor->getKey()]);
            $liveSession = count($sessions) === 1 ? $sessions[0] : null;
            $liveBreaks = $liveSession === null ? [] : ReadRows::all($pdo,
                'SELECT session_id,started_at,ended_at FROM break_intervals WHERE session_id=? ORDER BY started_at,id',
                [$liveSession['id']]);
            $now = time();
            $liveTiming = LiveAttendanceTiming::fromSnapshot($status, $liveSession, $liveBreaks, $now);
            $todayProgress = TodayProgress::fromRecords($context, $status, $liveTiming, $today->format('Y-m-d'),
                planned_minutes($pdo, (int)$actor->getKey(), $today->format('Y-m-d')), $now);

            if ($receiptReference !== null) {
                $status['receipt'] = \attendance_web_receipt($pdo, (int) $actor->getKey(), $receiptReference);
            }

            return ['success' => true, 'start_metadata_version' => 1, 'records' => $records, 'live_timing' => $liveTiming, 'today_progress' => $todayProgress,
                'report_finality' => $this->reportFinality(report_absence_conflicts($context), $today),
                'expected_record' => $status['record_id'] === null ? null : (string) $status['record_id'],
            ] + $status;
        });
    }

    public function reportRows(bool $chronological = false): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($chronological): array {
            // Preserve the default query; Home, CSV and Corrections explicitly
            // opt into native instant/id ordering before their existing paging.
            $order = 'startzeit DESC';
            if ($chronological) {
                require_once dirname(__DIR__, 4).'/lib/report_ordering.php';
                report_register_start_order($pdo);
                $order = 'chrono_report_start_epoch(startzeit) DESC,id DESC';
            }

            return ReadRows::all($pdo, 'SELECT * FROM zeiterfassung WHERE user_id=? ORDER BY '.$order, [$actor->getKey()]);
        });
    }

    /** Complete bounded current own SQL values, independently of report quality/calculation gates. */
    public function ownStoredValuesExport(): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor): array {
            require_once dirname(__DIR__, 4).'/lib/own_stored_values_export.php';

            return \chrono_own_stored_values_export_snapshot($pdo, (int) $actor->getKey(),
                new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')));
        });
    }

    public function latestWorkRecord(): array
    {
        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor): array {
            // Native get_latest_record.php selection, deliberately not report chronology.
            // No request subject, team selector, absence credit or auth fields are exposed.
            return ReadRows::all($pdo, "SELECT id,startzeit,endzeit,pause,standort,beschreibung FROM zeiterfassung WHERE user_id=? AND absence_kind IS NULL AND COALESCE(beschreibung,'') NOT IN ('Urlaub','Krankheit','Feiertag') ORDER BY (endzeit IS NULL) DESC,id DESC LIMIT 1", [$actor->getKey()])[0] ?? [];
        });
    }

    public function homeSummary(): array
    {
        return $this->snapshot->web(function (PDO $pdo, LegacyUser $actor): array {
            $userData = ReadRows::all($pdo, 'SELECT regelarbeitszeit,ueberstunden FROM users WHERE id=?', [$actor->getKey()])[0];
            $records = ReadRows::all($pdo, 'SELECT * FROM zeiterfassung WHERE user_id=? ORDER BY startzeit DESC', [$actor->getKey()]);

            // Explicit diagnostic opt-in is paired with visible Home warnings.
            // The shared helpers own all malformed-row/conflict rules; never
            // suppress an exception and fabricate a zero or a final partial total.
            $days = report_days($records, $invalidRecords, $conflicts);
            $today = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin'));
            $summary = home_summary($pdo, (int) $actor->getKey(), $days, (float) ($userData['ueberstunden'] ?? 0.0), $today);
            $summary['invalid_records'] = $invalidRecords;
            require_once dirname(__DIR__, 4).'/lib/own_invalid_record_links.php';
            $summary['invalid_record_ids'] = \own_invalid_record_links($invalidRecords, $records, (int) $actor->getKey());
            $summary['absence_conflicts'] = $conflicts;
            $summary['report_finality'] = $this->reportFinality($conflicts, $today);
            if ($invalidRecords !== [] || $conflicts !== []) {
                $summary['total_overtime_hours'] = null;
                $summary['total_overtime_formatted'] = $conflicts !== [] ? 'Klärung offen' : 'Unvollständig';
                $summary['positive_overtime'] = null;
            }

            return $summary;
        });
    }

    public function calendarWeek(mixed $calendarDate = null): array
    {
        return $this->snapshot->web(function (PDO $pdo, LegacyUser $actor) use ($calendarDate): array {
            require_once dirname(__DIR__, 4).'/lib/calendar_range.php';
            // One Berlin clock for both current-period cards and selected-week navigation.
            $now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin'));
            $today = $now->format('Y-m-d');
            $user = (int) $actor->getKey();
            $userData = ReadRows::all($pdo, 'SELECT ueberstunden FROM users WHERE id=?', [$user])[0];
            $records = ReadRows::all($pdo, 'SELECT * FROM zeiterfassung WHERE user_id=? ORDER BY startzeit DESC', [$user]);
            $days = report_days($records, $invalidRecords, $conflicts);
            $finality = $this->reportFinality($conflicts, $now);
            [$weekStart, $weekEnd] = report_week_bounds($today);
            $periods = [
                'week' => [$weekStart, $weekEnd],
                'month' => [$now->format('Y-m-01'), $now->format('Y-m-t')],
                'year' => [$now->format('Y-01-01'), $now->format('Y-12-31')],
            ];
            $incomplete = ['all' => $invalidRecords !== [], 'week' => false, 'month' => false, 'year' => false, 'unknown' => false];
            $calendarRecords = [];
            $weeks = [];
            foreach ($records as $record) {
                $calculation = report_record_calculation($record);
                if ($calculation['status'] === 'invalid') {
                    // A known report start-day narrows incompleteness. An unreadable
                    // start cannot acquire a date: conservatively mark every period.
                    $day = $calculation['day'];
                    $incomplete['unknown'] = $incomplete['unknown'] || $day === null;
                    foreach ($periods as $period => [$from, $to]) {
                        $incomplete[$period] = $incomplete[$period] || $day === null || ($day >= $from && $day <= $to);
                    }
                    continue;
                }
                $calendarRecords[] = $record;
                if ($calculation['status'] === 'completed') {
                    $weeks[$calculation['week']] = true;
                }
            }

            $range = calendar_visible_week($calendarDate, $now);
            // Cache only: no native holiday downloader, writes, or today-relative cutoff.
            $holidays = ReadRows::all($pdo, 'SELECT datum,name FROM Feiertage WHERE datum>=? AND datum<? ORDER BY datum', [
                $range['start']->format('Y-m-d'), $range['end']->format('Y-m-d'),
            ]);
            $weekPlan = \planned_minutes_snapshot($pdo, $user, $range['start']->format('Y-m-d'),
                $range['end']->modify('-1 day')->format('Y-m-d'), requireValidMinutes: true);
            $weekOverview = WeekOverview::build($range['start'], $today, $records, $days, $conflicts, $weekPlan);
            $weekHours = report_period_minutes($days, $weekStart, $weekEnd) / 60;
            $monthHours = report_period_minutes($days, ...$periods['month']) / 60;
            $yearHours = report_period_minutes($days, ...$periods['year']) / 60;
            // One operation-local resolver in this already-authorized read snapshot.
            // Cover current periods (including ISO-week year edges) and every report-start-day.
            $plannedFirst = min($weekStart, $periods['year'][0]);
            $plannedLast = max($weekEnd, $periods['year'][1]);
            foreach ($days as $day => $_minutes) {
                if (strcmp((string) $day, $plannedFirst) < 0) { $plannedFirst = (string) $day; }
                if (strcmp((string) $day, $plannedLast) > 0) { $plannedLast = (string) $day; }
            }
            $planned = \planned_minutes_snapshot($pdo, $user, $plannedFirst, $plannedLast);
            $plannedWeek = planned_hours($pdo, $user, $weekStart, $weekEnd, $planned);
            $plannedMonth = planned_hours($pdo, $user, $periods['month'][0], $periods['month'][1], $planned);
            $plannedYear = planned_hours($pdo, $user, $periods['year'][0], $periods['year'][1], $planned);
            $monthDays = array_filter($days, static fn (string $day): bool => $day >= $periods['month'][0] && $day <= $periods['month'][1], ARRAY_FILTER_USE_KEY);
            $workedDays = count($monthDays);
            require_once dirname(__DIR__, 4).'/lib/dashboard_presentation.php';
            $components = \chrono_dashboard_components($records, $weekStart, $weekEnd, ...$periods['month']);
            $recordedBalances = home_recorded_day_balances($pdo, $user, $days, (float) ($userData['ueberstunden'] ?? 0.0), $planned, $today);
            // The native cards remain CURRENT-period statistics when browsing an old week.
            $statistics = [
                'regular_hours' => home_daily_hours($pdo, $user, $today, $planned),
                'weeks_count' => count($weeks), 'is_first_week' => count($weeks) === 1,
                'total_overtime' => report_format_hours($recordedBalances['total_hours']),
                'recorded_as_of_day' => $recordedBalances['as_of_day'],
                'recorded_as_of_overtime' => report_format_hours($recordedBalances['as_of_hours']),
                'year_overtime' => report_format_hours($yearHours - $plannedYear),
                'week_hours' => report_format_hours($weekHours),
                'week_work_hours' => report_format_hours($components['week_work_minutes'] / 60),
                'week_absence_hours' => report_format_hours($components['week_absence_minutes'] / 60),
                'week_from' => $weekStart, 'week_to' => $weekEnd,
                'remaining_week' => report_format_hours(max(0, $plannedWeek - $weekHours)),
                'weekly_productivity' => number_format(report_percentage($weekHours, $plannedWeek), 1).'%',
                'month_hours' => report_format_hours($monthHours),
                'month_work_hours' => report_format_hours($components['month_work_minutes'] / 60),
                'month_absence_hours' => report_format_hours($components['month_absence_minutes'] / 60),
                'month_from' => $periods['month'][0], 'month_to' => $periods['month'][1],
                'planned_month' => report_format_hours($plannedMonth),
                'average_daily_hours' => report_format_hours($workedDays > 0 ? $monthHours / $workedDays : 0),
                'worked_days' => $workedDays,
                'monthly_productivity' => number_format(report_percentage($monthHours, $plannedMonth), 1).'%',
            ];
            foreach ([
                'all' => ['weeks_count', 'is_first_week', 'total_overtime', 'recorded_as_of_overtime'],
                'year' => ['year_overtime'],
                'week' => ['week_hours', 'week_work_hours', 'week_absence_hours', 'remaining_week', 'weekly_productivity'],
                'month' => ['month_hours', 'month_work_hours', 'month_absence_hours', 'average_daily_hours', 'worked_days', 'monthly_productivity'],
            ] as $period => $keys) {
                if ($finality[$period] || $incomplete[$period]) {
                    foreach ($keys as $key) {
                        $statistics[$key] = null;
                    }
                }
            }

            // The existing header needs the current exact binding even when
            // the browsed calendar week has no events. Keep it in this snapshot.
            $status = attendance_status($pdo, $user);

            return [
                'current_date' => $today, 'range' => $range, 'records' => $calendarRecords,
                'holidays' => $holidays, 'statistics' => $statistics, 'week_overview' => $weekOverview,
                'invalid_records' => $invalidRecords, 'absence_conflicts' => $conflicts,
                'report_finality' => $finality, 'report_incomplete' => $incomplete,
                'status' => ['success' => true, 'report_finality' => $finality,
                    'expected_record' => $status['record_id'] === null ? null : (string) $status['record_id'],
                ] + $status,
            ];
        });
    }

    /** Shared native conflict evidence in, native web presentation flags out. */
    private function reportFinality(array $conflicts, \DateTimeImmutable $today): array
    {
        [$weekStart, $weekEnd] = report_week_bounds($today->format('Y-m-d'));

        return [
            'all' => $conflicts !== [],
            'week' => report_conflicts_in_period($conflicts, $weekStart, $weekEnd),
            'month' => report_conflicts_in_period($conflicts, $today->format('Y-m-01'), $today->format('Y-m-t')),
            'year' => report_conflicts_in_period($conflicts, $today->format('Y-01-01'), $today->format('Y-12-31')),
        ];
    }
}
