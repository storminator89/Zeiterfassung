<?php

namespace App\Chrono\Reads;

use App\Auth\LegacyUser;
use App\Chrono\ApiTimeEntriesQuery;
use App\Chrono\OwnApiCorrectionCursorStatusReads;
use App\Chrono\OwnApiCorrectionRecordStatusReads;
use App\Chrono\OwnApiCorrectionRequestStatusReads;
use App\Chrono\OwnApiCorrectionStatusReads;
use App\Chrono\OwnApiTimeEntryKindReads;
use App\Chrono\OwnApiWorkModelReads;
use App\Chrono\OwnApiWorkModelVersionsReads;
use PDO;

final readonly class ApiQueries implements
    OwnApiTimeEntryKindReads,
    OwnApiCorrectionStatusReads,
    OwnApiCorrectionRequestStatusReads,
    OwnApiCorrectionRecordStatusReads,
    OwnApiCorrectionCursorStatusReads,
    OwnApiWorkModelReads,
    OwnApiWorkModelVersionsReads
{
    public function __construct(private AuthorizedSnapshot $snapshot) {}

    public function apiIdentity(): array
    {
        return $this->snapshot->api(fn (PDO $pdo, LegacyUser $actor): array => [
            'success' => true,
            'data' => ReadRows::all($pdo, 'SELECT id,username,email,role FROM users WHERE id=?', [$actor->getKey()]),
        ]);
    }

    public function apiAttendanceStatus(): array
    {
        return $this->snapshot->api(
            fn (PDO $pdo, LegacyUser $actor): array => attendance_record_id_string(['success' => true, 'start_metadata_version' => 1] + attendance_status($pdo, (int) $actor->getKey())),
        );
    }

    public function ownApiCorrectionStatus(string $status, int $limit, ?int $offset): array
    {
        return $this->correctionStatus($status, $limit, $offset);
    }

    public function ownApiCorrectionRequestStatus(string $requestId, string $status, int $limit, ?int $offset): array
    {
        return $this->correctionStatus($status, $limit, $offset, requestId: $requestId);
    }

    public function ownApiCorrectionRecordStatus(string $recordId, ?string $requestId, string $status, int $limit, ?int $offset): array
    {
        return $this->correctionStatus($status, $limit, $offset, requestId: $requestId, recordId: $recordId);
    }

    public function ownApiCorrectionCursorStatus(string $beforeId, ?string $requestId, ?string $recordId, string $status, int $limit, ?int $offset): array
    {
        return $this->correctionStatus($status, $limit, $offset, requestId: $requestId, recordId: $recordId, beforeId: $beforeId);
    }

    private function correctionStatus(
        string $status,
        int $limit,
        ?int $offset,
        ?string $requestId = null,
        ?string $recordId = null,
        ?string $beforeId = null,
    ): array {
        return $this->snapshot->api(static function (PDO $pdo, LegacyUser $actor) use ($status, $limit, $offset, $requestId, $recordId, $beforeId): array {
            require_once dirname(__DIR__, 4).'/lib/api_correction_status.php';

            return \api_own_correction_status_snapshot(
                $pdo, (int) $actor->getKey(), $status, $limit, $offset, $requestId, $recordId, $beforeId,
            );
        });
    }

    public function ownApiWorkModelVersions(int $limit, ?int $offset): array
    {
        return $this->snapshot->api(static function (PDO $pdo, LegacyUser $actor) use ($limit, $offset): array {
            require_once dirname(__DIR__, 4).'/lib/api_work_model.php';

            return \api_own_work_model_versions_snapshot($pdo, (int) $actor->getKey(), $limit, $offset);
        });
    }

    public function ownApiWorkModel(?string $day): array
    {
        return $this->snapshot->api(static function (PDO $pdo, LegacyUser $actor) use ($day): array {
            require_once dirname(__DIR__, 4).'/lib/api_work_model.php';

            return \api_own_work_model_snapshot($pdo, (int) $actor->getKey(), $day);
        });
    }

    public function apiTimeEntries(ApiTimeEntriesQuery $query): array
    {
        return $this->apiTimeEntriesSnapshot($query, null);
    }

    public function ownApiTimeEntriesByKind(ApiTimeEntriesQuery $query, string $kind): array
    {
        return $this->apiTimeEntriesSnapshot($query, $kind);
    }

    private function apiTimeEntriesSnapshot(ApiTimeEntriesQuery $query, ?string $entryKind): array
    {
        return $this->snapshot->api(static function (PDO $pdo, LegacyUser $actor) use ($query, $entryKind): array {
            require_once dirname(__DIR__, 4).'/lib/api_time_entries.php';

            return \api_own_time_entries_snapshot($pdo, (int) $actor->getKey(), $query, $entryKind);
        });
    }
}
