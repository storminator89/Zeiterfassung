<?php

namespace App\Chrono\Reads;

use App\Auth\LegacyUser;
use App\Chrono\CorrectionQueueRequestReads;
use App\Chrono\HistoryQuery;
use App\Chrono\OwnCorrectionQueueReads;
use PDO;

final readonly class CorrectionsQueries implements
    CorrectionQueueRequestReads,
    OwnCorrectionQueueReads
{
    public function __construct(private AuthorizedSnapshot $snapshot) {}

    public function corrections(): array
    {
        return $this->snapshot->web(fn (PDO $pdo, LegacyUser $actor): array =>
            ReadRows::all($pdo, "SELECT a.*,u.username FROM time_adjustments a JOIN users u ON u.id=a.user_id WHERE a.user_id=? OR ?='admin' OR (?='supervisor' AND u.supervisor_id=?) ORDER BY a.id DESC LIMIT 100", [
                $actor->getKey(), $actor->role, $actor->role, $actor->getKey(),
            ])
        );
    }

    public function correctionsPage(string $status = 'pending', int $page = 1, ?int $previewRequestId = null): array
    {
        return $this->correctionQueueSnapshot($status, $page, $previewRequestId, []);
    }

    public function correctionRequestPage(string $status, int $page, ?int $previewRequestId, mixed $requestId): array
    {
        return $this->correctionQueueSnapshot($status, $page, $previewRequestId, ['request_id' => $requestId]);
    }

    public function ownCorrectionRequestsPage(string $status, int $page, ?int $previewRequestId, mixed $requestId = null): array
    {
        $query = ['own_requests' => '1'];
        if ($requestId !== null) { $query['request_id'] = $requestId; }

        return $this->correctionQueueSnapshot($status, $page, $previewRequestId, $query);
    }

    private function correctionQueueSnapshot(string $status, int $page, ?int $previewRequestId, array $query): array
    {
        require_once dirname(__DIR__, 4).'/lib/correction_queue_filter.php';
        $lookup = \correction_queue_request_filter($query);
        $own = \correction_queue_own_filter($query);

        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($status, $page, $previewRequestId, $lookup, $own): array {
            if (! in_array($status, ['pending', 'all', 'approved', 'rejected', 'withdrawn'], true) || $page < 1) {
                throw new \InvalidArgumentException('Invalid correction request page.');
            }
            // Exact native owner/admin/current-direct-team scope. Counting and
            // paging share this fresh snapshot; no request supplies an actor.
            $scope = "(a.user_id=? OR ?='admin' OR (?='supervisor' AND u.supervisor_id=?))";
            $parameters = [$actor->getKey(), $actor->role, $actor->role, $actor->getKey()];
            if ($own['enabled']) {
                $scope .= ' AND a.user_id=?';
                $parameters[] = $actor->getKey();
            }
            if ($lookup['invalid'] || $own['invalid']) {
                $scope .= ' AND 0'; // Invalid selectors never widen counts or rows.
            } elseif ($lookup['id'] !== null) {
                $scope .= ' AND a.id=?';
                $parameters[] = $lookup['id'];
            }
            $counts = array_fill_keys(['pending', 'all', 'approved', 'rejected', 'withdrawn'], 0);
            foreach (ReadRows::all($pdo, 'SELECT a.status,COUNT(*) AS total FROM time_adjustments a JOIN users u ON u.id=a.user_id WHERE '.$scope.' GROUP BY a.status', $parameters) as $count) {
                $counts[$count['status']] = (int) $count['total'];
                $counts['all'] += (int) $count['total'];
            }
            $total = $counts[$status];
            $pageSize = 50;
            $pages = max(1, (int) ceil($total / $pageSize));
            $page = min($page, $pages);
            $offset = ($page - 1) * $pageSize;
            if ($status !== 'all') {
                $scope .= ' AND a.status=?';
                $parameters[] = $status;
            }
            $records = ReadRows::all($pdo, 'SELECT a.*,u.username FROM time_adjustments a JOIN users u ON u.id=a.user_id WHERE '.$scope.' ORDER BY a.id DESC LIMIT '.$pageSize.' OFFSET '.$offset, $parameters);

            // At most ONE explicit own pending request from this visible page.
            // Never load another person's balance or recompute fifty histories.
            $balancePreview = [];
            if ($previewRequestId !== null && $previewRequestId > 0) {
                foreach ($records as $request) {
                    if ((int) $request['id'] !== $previewRequestId
                        || (int) $request['user_id'] !== (int) $actor->getKey()
                        || $request['status'] !== 'pending') {
                        continue;
                    }
                    require_once dirname(__DIR__, 4).'/lib/correction_balance_preview.php';
                    $balancePreview = ['available' => false, 'before' => null, 'after' => null, 'difference' => null];
                    $carryIn = ReadRows::all($pdo, 'SELECT ueberstunden FROM users WHERE id=?', [$actor->getKey()])[0]['ueberstunden'] ?? null;
                    if ((is_int($carryIn) || is_float($carryIn) || is_string($carryIn)) && is_numeric($carryIn)) {
                        $ownRecords = ReadRows::all($pdo, 'SELECT * FROM zeiterfassung WHERE user_id=? ORDER BY startzeit DESC', [$actor->getKey()]);
                        $balancePreview = \chrono_correction_balance_preview($pdo, (int) $actor->getKey(), $ownRecords, (float) $carryIn, $request, time());
                    }
                    break;
                }
            }

            return compact('records', 'counts', 'status', 'total', 'page', 'pages', 'balancePreview');
        });
    }

    public function history(int $before = PHP_INT_MAX): array
    {
        return $this->snapshot->web(fn (PDO $pdo, LegacyUser $actor): array =>
            ReadRows::all($pdo, "SELECT a.* FROM audit_log a LEFT JOIN users u ON u.id=a.user_id WHERE a.id<? AND (a.user_id=? OR ?='admin' OR (?='supervisor' AND u.supervisor_id=?)) ORDER BY a.id DESC LIMIT 100", [
                max(1, $before), $actor->getKey(), $actor->role, $actor->role, $actor->getKey(),
            ])
        );
    }

    public function historyQuery(HistoryQuery $query): array
    {
        if ($query->errors) {
            return [];
        }

        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($query): array {
            $statement = $query->statementFor((int) $actor->getKey(), $actor->role);

            return ReadRows::all($pdo, $statement['sql'], $statement['params']);
        });
    }

    public function historyCorrelations(HistoryQuery $query): array
    {
        if ($query->errors) {
            throw new \InvalidArgumentException('Ungültige Historienfilter.');
        }

        return $this->snapshot->web(static function (PDO $pdo, LegacyUser $actor) use ($query): array {
            require_once dirname(__DIR__, 4).'/lib/history_correlation.php';
            $statement = $query->statementFor((int) $actor->getKey(), $actor->role);
            $rows = ReadRows::all($pdo, $statement['sql'], $statement['params']);

            return ['rows' => $rows, 'correlation' => \chrono_history_correlations(
                $pdo, $rows, (int) $actor->getKey(), $actor->role,
            )];
        });
    }
}
