<?php

namespace App\Chrono\Reads;

use App\Auth\LegacyUser;
use App\Chrono\TeamReportPeriodReads;
use App\Chrono\TeamTimeRecordReviewReads;
use Illuminate\Contracts\Auth\Access\Gate;
use PDO;

final readonly class TeamQueries implements
    TeamReportPeriodReads,
    TeamTimeRecordReviewReads
{
    public function __construct(private AuthorizedSnapshot $snapshot, private Gate $gate) {}

    public function teamReport(string $userSearch = '', mixed $page = null): array
    {
        return $this->teamReportSnapshot($userSearch, $page, null, false);
    }

    public function teamReportPeriod(string $userSearch, mixed $page, ?array $range, bool $invalid): array
    {
        return $this->teamReportSnapshot($userSearch, $page, $range, $invalid);
    }

    private function teamReportSnapshot(string $userSearch, mixed $page, ?array $range, bool $invalid): array
    {
        return $this->snapshot->team('This report requires a current supervisor or administrator.', function (PDO $pdo, LegacyUser $actor) use ($userSearch, $page, $range, $invalid): array {
            // The snapshot freshly reloads role/team. A user's own-row policy
            // must NOT accidentally widen this native supervisor-only report.
            require_once dirname(__DIR__, 4).'/lib/supervisor_projection.php';
            require_once dirname(__DIR__, 4).'/lib/report_ordering.php';
            \report_register_start_order($pdo);
            // Exact native scope/order: no subject selector or implicit own rows.
            $records = ReadRows::all($pdo, "SELECT z.*, u.username, u.id as user_id, u.regelarbeitszeit, u.ueberstunden as vorherige_ueberstunden, substr(z.startzeit,1,10) AS day, NULL AS weekNumber
                            FROM zeiterfassung z
                            JOIN users u ON z.user_id = u.id
                            WHERE u.supervisor_id = ? OR ?='admin'
                            ORDER BY chrono_report_start_epoch(z.startzeit) DESC, z.id DESC", [$actor->getKey(), $actor->role]);

            $report = \supervisor_report_projection($pdo, $records, $userSearch, $page, $range, $invalid);

            return $report + ['team_status' => $this->currentTeamStatus($pdo, $actor)];
        });
    }

    public function teamTimeRecordReview(): array
    {
        return $this->snapshot->team('This review requires a current supervisor or administrator.', static function (PDO $pdo, LegacyUser $actor): array {
            require_once dirname(__DIR__, 4).'/lib/team_time_record_review.php';
            // Exactly the existing report scope, refreshed in this same snapshot.
            // No request user/date/search selector can hide counterpart evidence.
            $rows = ReadRows::all($pdo, "SELECT z.id,z.user_id,u.username,z.startzeit,z.endzeit,z.pause,z.absence_kind,z.planned_minutes,z.beschreibung
                FROM zeiterfassung z JOIN users u ON z.user_id=u.id
                WHERE u.supervisor_id=? OR ?='admin' ORDER BY z.id DESC", [$actor->getKey(), $actor->role]);

            return \team_time_record_review($rows);
        });
    }

    /** Planning evidence only: never an availability promise, health detail or new absence writer. */
    public function teamAbsenceWeek(mixed $calendarDate = null, mixed $page = null): array
    {
        return $this->snapshot->team('This plan requires a current supervisor or administrator.', static function (PDO $pdo, LegacyUser $actor) use ($calendarDate, $page): array {
            require_once dirname(__DIR__, 4).'/lib/team_absence_week.php';

            return \chrono_team_absence_week_snapshot($pdo, (int) $actor->getKey(), $actor->role, $calendarDate, $page,
                new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')));
        });
    }

    /** Current authorized roster only, independent of historical report rows/pages. */
    private function currentTeamStatus(PDO $pdo, LegacyUser $actor): array
    {
        require_once dirname(__DIR__, 4).'/lib/team_status.php';

        return \chrono_team_status_snapshot($pdo, (int) $actor->getKey(), $actor->role,
            new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')));
    }

    public function period(string $start, string $end, ?int $subject = null): array
    {
        return $this->snapshot->web(function (PDO $pdo, LegacyUser $actor) use ($start, $end, $subject): array {
            // The legacy date parser owns calendar validation; no Carbon/UTC or
            // SQL DATE() replacement of Berlin/start-day/holiday/model semantics.
            practice_date($start);
            practice_date($end);
            $target = $subject === null || $subject === (int) $actor->getKey()
                ? $actor : ReadRows::account($pdo, $subject);
            $this->gate->forUser($actor)->authorize('view', $target);
            $records = ReadRows::all($pdo, 'SELECT * FROM zeiterfassung WHERE user_id=? ORDER BY startzeit DESC', [$target->getKey()]);
            // Full effective context catches a counterpart outside the period;
            // unrelated historical conflicts must not invalidate this period.
            // The shared helper retains the existing malformed-data fail-close.
            $days = report_days_for_period($records, $start, $end);
            $minutes = report_period_minutes($days, $start, $end);
            $planned = planned_hours($pdo, (int) $target->getKey(), $start, $end);

            return [
                'days' => array_filter($days, fn (string $day): bool => $day >= $start && $day <= $end, ARRAY_FILTER_USE_KEY),
                'actual_minutes' => $minutes,
                'planned_hours' => $planned,
                'actual_formatted' => report_format_hours($minutes / 60),
                'percentage' => report_percentage($minutes / 60, $planned),
            ];
        });
    }
}
