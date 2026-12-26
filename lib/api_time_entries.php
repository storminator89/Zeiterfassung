<?php

use App\Chrono\ApiTimeEntriesQuery;

require_once dirname(__DIR__).'/framework/app/Chrono/ApiTimeEntriesQuery.php';
require_once __DIR__.'/api_booking_day.php';
require_once __DIR__.'/api_pagination.php';
require_once __DIR__.'/api_time_entry_kind.php';
require_once __DIR__.'/report_ordering.php';

/**
 * Both web stacks use PHP's raw query semantics. Preserve validation order,
 * shape-only date checks and the stricter duplicate checks for entry_kind.
 * No request parameter can supply the owner of the rows.
 *
 * @return array{ApiTimeEntriesQuery, ?string}
 */
function api_time_entries_query(array $query, string $raw): array
{
    $pagination = api_pagination($query);
    foreach (['start_date', 'end_date'] as $name) {
        if (isset($query[$name]) && (!is_string($query[$name])
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $query[$name]) !== 1)) {
            throw new InvalidArgumentException('Invalid '.$name.' format. Use YYYY-MM-DD');
        }
    }

    return [
        new ApiTimeEntriesQuery(
            startDate: $query['start_date'] ?? null,
            endDate: $query['end_date'] ?? null,
            limit: $pagination['limit'],
            offset: $pagination['offset'],
            limitMetadata: $pagination['limit'],
            offsetMetadata: $pagination['offset'],
        ),
        api_time_entry_kind_query($raw),
    ];
}

/** The caller owns authentication and the read transaction covering count and page. */
function api_own_time_entries_snapshot(
    PDO $db,
    int $owner,
    ApiTimeEntriesQuery $query,
    ?string $kind,
): array {
    if (!$db->inTransaction() || $owner < 1) {
        throw new LogicException('An active snapshot and an authenticated owner are required.');
    }
    $where = ['user_id = :user_id'];
    $parameters = [':user_id' => $owner];
    if ($query->startDate !== null || $query->endDate !== null) {
        api_register_booking_day($db);
    }
    if ($query->startDate !== null) {
        $where[] = 'chrono_api_booking_day(startzeit) >= :start_date';
        $parameters[':start_date'] = $query->startDate;
    }
    if ($query->endDate !== null) {
        $where[] = 'chrono_api_booking_day(startzeit) <= :end_date';
        $parameters[':end_date'] = $query->endDate;
    }
    if ($kind !== null) {
        $where[] = api_time_entry_kind_predicate($db, $kind);
    }
    report_register_start_order($db);
    $predicate = implode(' AND ', $where);

    $count = $db->prepare('SELECT COUNT(*) FROM zeiterfassung WHERE '.$predicate);
    try {
        $count->execute($parameters);
        $total = $count->fetchColumn();
    } finally {
        $count->closeCursor();
    }

    $sql = 'SELECT * FROM zeiterfassung WHERE '.$predicate.' ORDER BY chrono_report_start_epoch(startzeit) DESC, id DESC';
    if ($query->limit !== null) {
        $sql .= ' LIMIT :limit';
        $parameters[':limit'] = $query->limit;
    }
    if ($query->offset !== null) {
        // Direct adapter calls can omit the limit. HTTP defaults to a bounded page.
        $sql .= $query->limit === null ? ' LIMIT -1 OFFSET :offset' : ' OFFSET :offset';
        $parameters[':offset'] = $query->offset;
    }
    $statement = $db->prepare($sql);
    try {
        $statement->execute($parameters);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    } finally {
        $statement->closeCursor();
    }

    return [
        'success' => true,
        'data' => $rows,
        'meta' => [
            'total' => $total, 'filtered' => count($rows),
            'limit' => $query->limitMetadata, 'offset' => $query->offsetMetadata,
        ] + ($kind === null ? [] : ['entry_kind' => $kind]),
    ];
}
