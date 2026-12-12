<?php

namespace App\Vacation;

use App\Accounts\AccountLifecycleAuthority;
use LogicException;
use PDO;

final class VacationCalendar
{
    /** Called inside VacationWeb's authenticated snapshot, including on repeat downloads. */
    public static function ownApprovedLocked(PDO $db, AccountLifecycleAuthority $actor, int $requestId, string $title): array
    {
        if (!$db->inTransaction()) {
            throw new LogicException('A current vacation snapshot is required.');
        }

        // Only the original request's random command ID is used to derive a stable, opaque UID.
        $statement = $db->prepare(<<<'SQL'
            SELECT r.start_date, r.end_date, r.updated_at, t.command_id
            FROM vacation_requests r
            JOIN vacation_transitions t ON t.request_id = r.id AND t.revision = 1 AND t.actor_id = r.user_id
            WHERE r.user_id = ? AND r.id = ? AND r.state = 'approved'
            SQL);
        try {
            $statement->execute([$actor->id, $requestId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }
        if ($row === false) {
            return [];
        }

        [$start, $end] = VacationCommand::range($row['start_date'], $row['end_date']);
        $uid = hash('sha256', 'chrono-vacation:'.$requestId.':'.$row['command_id']);
        // RFC 5545 TEXT escaping applies even to the fixed, translated event label.
        $title = strtr($title, ["\\" => "\\\\", "\r\n" => '\n', "\r" => '\n', "\n" => '\n', ';' => '\;', ',' => '\,']);
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Quodara//Chrono//EN',
            'BEGIN:VEVENT',
            'UID:'.$uid,
            'DTSTAMP:'.gmdate('Ymd\THis\Z', $row['updated_at']),
            'DTSTART;VALUE=DATE:'.$start->format('Ymd'),
            // All-day DTEND is exclusive. The last representable date needs a duration.
            $row['end_date'] === '9999-12-31'
                ? 'DURATION:P'.($start->diff($end)->days + 1).'D'
                : 'DTEND;VALUE=DATE:'.$end->modify('+1 day')->format('Ymd'),
            'SUMMARY:'.$title,
            'CLASS:PRIVATE',
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return [
            'filename' => 'chrono-'.$start->format('Y-m-d').'.ics',
            'content' => implode("\r\n", $lines)."\r\n",
        ];
    }
}
