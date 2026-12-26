<?php

require_once __DIR__.'/reporting.php';

/**
 * One request's calendar and current-period cards. The reporting engine owns
 * durations and conflict detection. Only pass rows already scoped to the actor.
 */
final class ChronoDashboardRows
{
    /** Preserve order and all valid rows, including open shifts. */
    public private(set) array $records = [];
    public private(set) array $incomplete = [
        'all' => false, 'week' => false, 'month' => false, 'year' => false, 'unknown' => false,
    ];
    public private(set) array $components = [
        'week_work_minutes' => 0, 'week_absence_minutes' => 0,
        'month_work_minutes' => 0, 'month_absence_minutes' => 0,
    ];

    private array $weeks = [];
    public readonly array $periods;

    public function __construct(string $weekStart, string $weekEnd, string $monthStart, string $monthEnd)
    {
        $year = substr($monthStart, 0, 4);
        $this->periods = [
            'week' => [$weekStart, $weekEnd],
            'month' => [$monthStart, $monthEnd],
            'year' => [$year.'-01-01', $year.'-12-31'],
        ];
    }

    /** Consume the checked result produced for this row by report_days(). */
    public function observe(array $record, array $calculation): void
    {
        $day = $calculation['day'];
        if ($calculation['status'] === 'invalid') {
            $this->incomplete['all'] = true;
            // An unreadable start has no safe period to which it can be confined.
            $this->incomplete['unknown'] = $this->incomplete['unknown'] || $day === null;
            foreach ($this->periods as $period => [$from, $to]) {
                if ($day === null || ($day >= $from && $day <= $to)) {
                    $this->incomplete[$period] = true;
                }
            }
            return;
        }

        $this->records[] = $record;
        if ($calculation['status'] !== 'completed') {
            return;
        }
        $this->weeks[$calculation['week']] = true;
        $kind = booking_is_absence($record) ? 'absence' : 'work';
        foreach (['week', 'month'] as $period) {
            [$from, $to] = $this->periods[$period];
            if ($day >= $from && $day <= $to) {
                $this->components[$period.'_'.$kind.'_minutes'] += $calculation['minutes'];
            }
        }
    }

    public function weekCount(): int
    {
        return count($this->weeks);
    }

    public static function fromRecords(array $records, string $weekStart, string $weekEnd, string $monthStart, string $monthEnd): self
    {
        $result = new self($weekStart, $weekEnd, $monthStart, $monthEnd);
        foreach ($records as $record) {
            $result->observe($record, report_record_calculation($record));
        }

        return $result;
    }
}

/** Existing display-only interface. Conflict and incomplete masks belong to the caller. */
function chrono_dashboard_components(array $records, string $weekStart, string $weekEnd, string $monthStart, string $monthEnd): array
{
    return ChronoDashboardRows::fromRecords($records, $weekStart, $weekEnd, $monthStart, $monthEnd)->components;
}
