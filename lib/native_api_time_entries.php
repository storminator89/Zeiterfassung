<?php
require_once __DIR__.'/api_booking_day.php';
require_once __DIR__.'/api_pagination.php';
require_once __DIR__.'/api_time_entry_kind.php';
require_once __DIR__.'/report_ordering.php';

/**
 * @OA\Get(
 *     path="/api.php/timeentries",
 *     summary="Get filtered time entries for the authenticated user",
 *     @OA\Parameter(name="entry_kind", in="query", required=false, description="Optional stored classification only: work or absence; no approval/validity promise. Omitted keeps all own rows.", @OA\Schema(type="string", enum={"work", "absence"})),
 *     @OA\Parameter(
 *         name="start_date",
 *         in="query",
 *         description="Start date (YYYY-MM-DD)",
 *         required=false,
 *         @OA\Schema(type="string")
 *     ),
 *     @OA\Parameter(
 *         name="end_date",
 *         in="query",
 *         description="End date (YYYY-MM-DD)",
 *         required=false,
 *         @OA\Schema(type="string")
 *     ),
 *     @OA\Parameter(
 *         name="limit",
 *         in="query",
 *         description="ASCII integer 0..1000; omitted defaults to 100, including offset-only queries. Zero returns an empty page.",
 *         required=false,
 *         @OA\Schema(type="integer", minimum=0, maximum=1000, default=100)
 *     ),
 *     @OA\Parameter(
 *         name="offset",
 *         in="query",
 *         description="ASCII integer 0..2147483647; omitted skips zero and meta.offset remains null.",
 *         required=false,
 *         @OA\Schema(type="integer", minimum=0, maximum=2147483647, default=0)
 *     ),
 *     @OA\Response(response=200, description="List of time entries"),
 *     @OA\Response(response=400, description="Invalid parameters"),
 *     @OA\Response(response=401, description="Unauthorized"),
 *     @OA\Response(response=500, description="Internal server error")
 * )
 */
function getTimeEntries($conn, $user_id) {
    try {
        $pagination = api_pagination($_GET);
    } catch (\InvalidArgumentException $exception) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $exception->getMessage()]);
        return;
    }
    try {
        $params = [];
        $whereConditions = ["user_id = :user_id"];
        $params[':user_id'] = $user_id;

        // Add date filters if provided
        if (isset($_GET['start_date'])) {
            if (!is_string($_GET['start_date']) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $_GET['start_date'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid start_date format. Use YYYY-MM-DD']);
                return;
            }
            $whereConditions[] = "chrono_api_booking_day(startzeit) >= :start_date";
            $params[':start_date'] = $_GET['start_date'];
        }

        if (isset($_GET['end_date'])) {
            if (!is_string($_GET['end_date']) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $_GET['end_date'])) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'Invalid end_date format. Use YYYY-MM-DD']);
                return;
            }
            $whereConditions[] = "chrono_api_booking_day(startzeit) <= :end_date";
            $params[':end_date'] = $_GET['end_date'];
        }

        try {
            $entryKind = api_time_entry_kind_query((string) ($_SERVER['QUERY_STRING'] ?? ''));
        } catch (\InvalidArgumentException $error) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            return;
        }
        if ($entryKind !== null) {
            $whereConditions[] = api_time_entry_kind_predicate($conn, $entryKind);
        }

        if (isset($_GET['start_date']) || isset($_GET['end_date'])) {
            api_register_booking_day($conn);
        }

        // Same admitted connection/helper as the own list/CSV, before paging.
        report_register_start_order($conn);

        // Build the base query
        $query = "SELECT * FROM zeiterfassung WHERE " . implode(' AND ', $whereConditions);

        // Add ORDER BY
        $query .= " ORDER BY chrono_report_start_epoch(startzeit) DESC, id DESC";

        // Only validated integers reach SQL; omitted limit has a bounded default.
        if ($pagination['limit'] !== null) {
            $limit = $pagination['limit'];
            $query .= " LIMIT :limit";
            $params[':limit'] = $limit;
        }

        if ($pagination['offset'] !== null) {
            if (!array_key_exists(':limit', $params)) {
                // SQLite requires LIMIT before OFFSET; -1 leaves the page unbounded.
                $query .= " LIMIT -1";
            }
            $offset = $pagination['offset'];
            $query .= " OFFSET :offset";
            $params[':offset'] = $offset;
        }

        // Get total count for pagination
        $countStmt = $conn->prepare("SELECT COUNT(*) FROM zeiterfassung WHERE " . implode(' AND ', $whereConditions));
        foreach ($params as $key => $value) {
            if (!in_array($key, [':limit', ':offset'])) {
                $countStmt->bindValue($key, $value);
            }
        }
        $countStmt->execute();
        $totalCount = $countStmt->fetchColumn();

        // Execute main query
        $stmt = $conn->prepare($query);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->execute();
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'success' => true,
            'data' => $entries,
            'meta' => [
                'total' => $totalCount,
                'filtered' => count($entries),
                'limit' => $pagination['limit'],
                'offset' => $pagination['offset']
            ] + ($entryKind === null ? [] : ['entry_kind' => $entryKind])
        ], JSON_THROW_ON_ERROR);
    } catch (\Exception $exception) {
        http_response_code(500);
        if (function_exists('chrono_native_error_correlation')) { chrono_native_error_correlation(500); }
        echo json_encode(['success' => false, 'message' => 'Internal server error']);
    }
}
