<?php

namespace App\Chrono;

use Closure;
use DateTimeImmutable;

/** Seven Berlin start days from the same authorized snapshot as the calendar. */
final class WeekOverview
{
    public static function build(DateTimeImmutable $monday, string $today, array $records, array $totals,
        array $conflicts, Closure $planned): array
    {
        require_once dirname(__DIR__, 3).'/lib/time_record_review.php';
        $days = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $day = $monday->modify("+$offset days")->format('Y-m-d');
            $days[$day] = [
                'target' => $planned($day),
                'booked' => $totals[$day] ?? null,
                'open' => false,
                'absence' => false,
                'review' => \report_conflicts_in_period($conflicts, $day, $day),
            ];
        }

        $unknownDay = false;
        $participants = [];
        $weekStart = $monday->getTimestamp();
        $weekEnd = $monday->modify('+7 days')->getTimestamp();
        foreach ($records as $record) {
            $calculation = \report_record_calculation($record);
            $day = $calculation['day'];
            if ($day === null) {
                $unknownDay = true;
                continue;
            }
            // Include overnight counterparts in overlap detection even if their start is outside this week.
            if ($calculation['status'] === 'completed' && $calculation['start'] < $weekEnd
                && ($calculation['end'] > $weekStart || isset($days[$day]))) {
                $participants[] = $record;
            }
            if (!isset($days[$day])) continue;
            if ($calculation['status'] === 'invalid' || \time_record_local_time_findings($record) !== []) {
                $days[$day]['review'] = true;
            } elseif ($calculation['status'] === 'open') {
                $days[$day]['open'] = true;
            } elseif (\booking_is_absence($record)) {
                $days[$day]['absence'] = true;
            }
        }

        $overlap = \time_record_absence_overlap_lookup($participants) + \time_record_work_overlap_lookup($participants);
        foreach ($participants as $record) {
            if (isset($overlap[\report_conflict_key($record)])) {
                $day = \report_day($record);
                if (isset($days[$day])) $days[$day]['review'] = true;
            }
        }

        $target = 0;
        $booked = 0;
        foreach ($days as $day => &$values) {
            $values['review'] = $values['review'] || $unknownDay;
            if ($values['review']) $values['booked'] = null;
            $values['empty'] = !$values['open'] && !$values['review'] && $values['booked'] === null
                && $day < $today && $values['target'] > 0;
            $target = $target === null || $values['target'] === null ? null : $target + $values['target'];
            $booked = $booked === null || $values['review'] ? null : $booked + ($values['booked'] ?? 0);
        }
        unset($values);

        return ['days' => $days, 'today' => $today, 'target' => $target, 'booked' => $booked];
    }
}
