<?php

namespace App\Chrono;

use ChronoDashboardRows;
use PDO;

/** Current-period cards stay independent from the week selected for browsing. */
final class DashboardStatistics
{
    public static function current(
        PDO $pdo,
        int $user,
        float $carryIn,
        string $today,
        array $days,
        ChronoDashboardRows $history,
        array $finality,
    ): array {
        $periods = $history->periods;
        [$weekStart, $weekEnd] = $periods['week'];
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
        $components = $history->components;
        $recordedBalances = home_recorded_day_balances($pdo, $user, $days, $carryIn, $planned, $today);
        // The native cards remain CURRENT-period statistics when browsing an old week.
        $statistics = [
            'regular_hours' => home_daily_hours($pdo, $user, $today, $planned),
            'weeks_count' => $history->weekCount(), 'is_first_week' => $history->weekCount() === 1,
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
            if ($finality[$period] || $history->incomplete[$period]) {
                foreach ($keys as $key) {
                    $statistics[$key] = null;
                }
            }
        }

        return $statistics;
    }
}
