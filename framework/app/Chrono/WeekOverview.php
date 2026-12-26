<?php

namespace App\Chrono;

use Closure;
use DateTimeImmutable;

/** Seven Berlin start days from one authorized report, including overnight overlaps. */
final class WeekOverview
{
    private array $days = [];
    private array $participants = [];
    private bool $unknownDay = false;
    private readonly int $start;
    private readonly int $end;

    public function __construct(DateTimeImmutable $monday)
    {
        require_once dirname(__DIR__, 3).'/lib/time_record_review.php';
        $this->start = $monday->getTimestamp();
        $this->end = $monday->modify('+7 days')->getTimestamp();
        for ($offset = 0; $offset < 7; $offset++) {
            $day = $monday->modify("+$offset days")->format('Y-m-d');
            $this->days[$day] = ['open' => false, 'absence' => false, 'review' => false];
        }
    }

    /** report_days() supplies this row's checked calculation before applying any date filter. */
    public function observe(array $record, array $calculation): void
    {
        $day = $calculation['day'];
        if ($day === null) {
            $this->unknownDay = true;
            return;
        }
        // A shift that starts on the previous Sunday can overlap this Monday.
        if ($calculation['status'] === 'completed' && $calculation['start'] < $this->end
            && ($calculation['end'] > $this->start || isset($this->days[$day]))) {
            $this->participants[] = $record;
        }
        if (!isset($this->days[$day])) {
            return;
        }
        if ($calculation['status'] === 'invalid' || \time_record_local_time_findings($record) !== []) {
            $this->days[$day]['review'] = true;
        } elseif ($calculation['status'] === 'open') {
            $this->days[$day]['open'] = true;
        } elseif (\booking_is_absence($record)) {
            $this->days[$day]['absence'] = true;
        }
    }

    public function summary(string $today, array $totals, array $conflicts, Closure $planned): array
    {
        $overlap = \time_record_absence_overlap_lookup($this->participants)
            + \time_record_work_overlap_lookup($this->participants);
        $overlapDays = [];
        foreach ($this->participants as $record) {
            if (isset($overlap[\report_conflict_key($record)])) {
                $overlapDays[\report_day($record)] = true;
            }
        }

        $target = 0;
        $booked = 0;
        $days = [];
        foreach ($this->days as $day => $flags) {
            $review = $flags['review'] || $this->unknownDay || isset($overlapDays[$day])
                || \report_conflicts_in_period($conflicts, $day, $day);
            $minutes = $review ? null : ($totals[$day] ?? null);
            $goal = $planned($day);
            $days[$day] = [
                'target' => $goal,
                'booked' => $minutes,
                'open' => $flags['open'],
                'absence' => $flags['absence'],
                'review' => $review,
                'empty' => !$flags['open'] && !$review && $minutes === null && $day < $today && $goal > 0,
            ];
            $target = $target === null || $goal === null ? null : $target + $goal;
            $booked = $booked === null || $review ? null : $booked + ($minutes ?? 0);
        }

        return ['days' => $days, 'today' => $today, 'target' => $target, 'booked' => $booked];
    }

    /** Standalone consumers may already have the totals and conflict evidence. */
    public static function build(DateTimeImmutable $monday, string $today, array $records, array $totals,
        array $conflicts, Closure $planned): array
    {
        $week = new self($monday);
        foreach ($records as $record) {
            $week->observe($record, \report_record_calculation($record));
        }

        return $week->summary($today, $totals, $conflicts, $planned);
    }
}
