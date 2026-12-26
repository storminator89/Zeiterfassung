<?php

require_once __DIR__.'/api_time_entries.php';
require_once __DIR__.'/native_api_reads.php';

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
function getTimeEntries(PDO $conn, int $user_id): void
{
    try {
        [$input, $kind] = api_time_entries_query($_GET, (string) ($_SERVER['QUERY_STRING'] ?? ''));
    } catch (InvalidArgumentException $error) {
        native_api_error(400, $error->getMessage());
        return;
    }
    native_api_read($conn, static fn() => api_own_time_entries_snapshot($conn, $user_id, $input, $kind));
}
