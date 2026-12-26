<?php

namespace App\Chrono;

use App\Auth\AccountLifecycleWebIdentity;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;

/**
 * Compatibility boundary for the existing route capabilities. All reads below
 * share a lazy snapshot service. The query classes own the actual projections.
 */
final readonly class LegacyChronoReads implements
    ChronoReads,
    OwnApiTimeEntryKindReads,
    WorkModelCreditPreviewReads,
    OwnOpenReviewReads,
    OwnCorrectionDecisionsReads,
    HolidayInventoryReads,
    HolidayRefillPreviewReads,
    OwnStoredValuesExportReads,
    DepartmentIntegrityReads,
    AdminRuntimeObservationReads,
    OwnApiCorrectionStatusReads,
    OwnApiCorrectionRequestStatusReads,
    OwnApiCorrectionRecordStatusReads,
    OwnApiCorrectionCursorStatusReads,
    OwnApiWorkModelReads,
    OwnApiWorkModelVersionsReads,
    OwnSettingsProfileReads,
    OwnMonthReviewReads,
    OwnMonthReviewFindingReads,
    CorrectionQueueRequestReads,
    OwnCorrectionQueueReads,
    TeamReportPeriodReads,
    TeamTimeRecordReviewReads,
    OwnPeriodComparisonReads,
    WorkModelCreditPreviewPageReads,
    OwnAbsenceYearReads,
    OwnContractTimePreviewReads
{
    private Reads\AttendanceQueries $attendance;
    private Reads\TeamQueries $team;
    private Reads\ApiQueries $api;
    private Reads\PersonalQueries $personal;
    private Reads\CorrectionsQueries $corrections;
    private Reads\WorkModelQueries $workModel;
    private Reads\AdminQueries $admin;
    private Reads\TerminalQueries $terminal;
    private Reads\ContractQueries $contract;

    public function __construct(
        DatabaseManager $database,
        Repository $config,
        Factory $auth,
        Gate $gate,
        ?AccountLifecycleWebIdentity $lifecycle = null,
    ) {
        $snapshot = new Reads\AuthorizedSnapshot($database, $config, $auth, $lifecycle);
        $this->attendance = new Reads\AttendanceQueries($snapshot);
        $this->team = new Reads\TeamQueries($snapshot, $gate);
        $this->api = new Reads\ApiQueries($snapshot);
        $this->personal = new Reads\PersonalQueries($snapshot);
        $this->corrections = new Reads\CorrectionsQueries($snapshot);
        $this->workModel = new Reads\WorkModelQueries($snapshot, $auth);
        $this->admin = new Reads\AdminQueries($snapshot);
        $this->terminal = new Reads\TerminalQueries($snapshot);
        $this->contract = new Reads\ContractQueries($snapshot);
    }

    public function attendanceStatus(?string $receiptReference = null): array
    {
        return $this->attendance->attendanceStatus($receiptReference);
    }

    public function reportRows(bool $chronological = false): array
    {
        return $this->attendance->reportRows($chronological);
    }

    public function ownStoredValuesExport(): array
    {
        return $this->attendance->ownStoredValuesExport();
    }

    public function latestWorkRecord(): array
    {
        return $this->attendance->latestWorkRecord();
    }

    public function homeSummary(): array
    {
        return $this->attendance->homeSummary();
    }

    public function calendarWeek(mixed $calendarDate = null): array
    {
        return $this->attendance->calendarWeek($calendarDate);
    }

    public function teamReport(string $userSearch = '', mixed $page = null): array
    {
        return $this->team->teamReport($userSearch, $page);
    }

    public function teamReportPeriod(string $userSearch, mixed $page, ?array $range, bool $invalid): array
    {
        return $this->team->teamReportPeriod($userSearch, $page, $range, $invalid);
    }

    public function teamTimeRecordReview(): array
    {
        return $this->team->teamTimeRecordReview();
    }

    public function teamAbsenceWeek(mixed $calendarDate = null, mixed $page = null): array
    {
        return $this->team->teamAbsenceWeek($calendarDate, $page);
    }

    public function period(string $start, string $end, ?int $subject = null): array
    {
        return $this->team->period($start, $end, $subject);
    }

    public function apiIdentity(): array
    {
        return $this->api->apiIdentity();
    }

    public function apiAttendanceStatus(): array
    {
        return $this->api->apiAttendanceStatus();
    }

    public function ownApiCorrectionStatus(string $status, int $limit, ?int $offset): array
    {
        return $this->api->ownApiCorrectionStatus($status, $limit, $offset);
    }

    public function ownApiCorrectionRequestStatus(string $requestId, string $status, int $limit, ?int $offset): array
    {
        return $this->api->ownApiCorrectionRequestStatus($requestId, $status, $limit, $offset);
    }

    public function ownApiCorrectionRecordStatus(string $recordId, ?string $requestId, string $status, int $limit, ?int $offset): array
    {
        return $this->api->ownApiCorrectionRecordStatus($recordId, $requestId, $status, $limit, $offset);
    }

    public function ownApiCorrectionCursorStatus(string $beforeId, ?string $requestId, ?string $recordId, string $status, int $limit, ?int $offset): array
    {
        return $this->api->ownApiCorrectionCursorStatus($beforeId, $requestId, $recordId, $status, $limit, $offset);
    }

    public function ownApiWorkModelVersions(int $limit, ?int $offset): array
    {
        return $this->api->ownApiWorkModelVersions($limit, $offset);
    }

    public function ownApiWorkModel(?string $day): array
    {
        return $this->api->ownApiWorkModel($day);
    }

    public function apiTimeEntries(ApiTimeEntriesQuery $query): array
    {
        return $this->api->apiTimeEntries($query);
    }

    public function ownApiTimeEntriesByKind(ApiTimeEntriesQuery $query, string $kind): array
    {
        return $this->api->ownApiTimeEntriesByKind($query, $kind);
    }

    public function ownAbsenceYear(mixed $year = null, mixed $page = null): array
    {
        return $this->personal->ownAbsenceYear($year, $page);
    }

    public function ownPeriodComparison(string $from, string $through): array
    {
        return $this->personal->ownPeriodComparison($from, $through);
    }

    public function ownMonthReview(string $month): array
    {
        return $this->personal->ownMonthReview($month);
    }

    public function ownMonthReviewFindings(string $month,int $page): array
    {
        return $this->personal->ownMonthReviewFindings($month, $page);
    }

    public function ownSettingsProfile(): array
    {
        return $this->personal->ownSettingsProfile();
    }

    public function ownOpenReview(): array
    {
        return $this->personal->ownOpenReview();
    }

    public function ownCorrectionDecisions(): array
    {
        return $this->personal->ownCorrectionDecisions();
    }

    public function holidayInventory(mixed $requestedYear = null): array
    {
        return $this->personal->holidayInventory($requestedYear);
    }

    public function corrections(): array
    {
        return $this->corrections->corrections();
    }

    public function correctionsPage(string $status = 'pending', int $page = 1, ?int $previewRequestId = null): array
    {
        return $this->corrections->correctionsPage($status, $page, $previewRequestId);
    }

    public function correctionRequestPage(string $status, int $page, ?int $previewRequestId, mixed $requestId): array
    {
        return $this->corrections->correctionRequestPage($status, $page, $previewRequestId, $requestId);
    }

    public function ownCorrectionRequestsPage(string $status, int $page, ?int $previewRequestId, mixed $requestId = null): array
    {
        return $this->corrections->ownCorrectionRequestsPage($status, $page, $previewRequestId, $requestId);
    }

    public function history(int $before = PHP_INT_MAX): array
    {
        return $this->corrections->history($before);
    }

    public function historyQuery(HistoryQuery $query): array
    {
        return $this->corrections->historyQuery($query);
    }

    public function historyCorrelations(HistoryQuery $query): array
    {
        return $this->corrections->historyCorrelations($query);
    }

    public function workModels(): array
    {
        return $this->workModel->workModels();
    }

    public function workModelsPage(int $page = 1, ?int $selectedModelId = null): array
    {
        return $this->workModel->workModelsPage($page, $selectedModelId);
    }

    public function workModelTargets(): array
    {
        return $this->workModel->workModelTargets();
    }

    public function workModelCreditPreview(array $command): array
    {
        return $this->workModel->workModelCreditPreview($command);
    }

    public function workModelCreditPreviewPage(array $command, mixed $page): array
    {
        return $this->workModel->workModelCreditPreviewPage($command, $page);
    }

    public function adminPauseSettings(): array
    {
        return $this->admin->adminPauseSettings();
    }

    public function adminDepartments(): array
    {
        return $this->admin->adminDepartments();
    }

    public function adminUsersPage(string $search = '', int $page = 1): array
    {
        return $this->admin->adminUsersPage($search, $page);
    }

    public function adminUserDetail(mixed $identifier): array
    {
        return $this->admin->adminUserDetail($identifier);
    }

    public function adminSupervisorOptions(): array
    {
        return $this->admin->adminSupervisorOptions();
    }

    public function adminRuntimeObservation(bool $includeTerminal): array
    {
        return $this->admin->adminRuntimeObservation($includeTerminal);
    }

    public function departmentIntegrity(mixed $after = null): array
    {
        return $this->admin->departmentIntegrity($after);
    }

    public function holidayRefillPreview(mixed $year, mixed $region, #[\SensitiveParameter] mixed $json): array
    {
        return $this->admin->holidayRefillPreview($year, $region, $json);
    }

    public function adminTerminalDevices(): array
    {
        return $this->terminal->adminTerminalDevices();
    }

    public function adminTerminalPairingSites(): array
    {
        return $this->terminal->adminTerminalPairingSites();
    }

    public function adminTerminalModuleSettings(): array
    {
        return $this->terminal->adminTerminalModuleSettings();
    }

    public function adminTerminalUsers(): array
    {
        return $this->terminal->adminTerminalUsers();
    }

    public function adminTerminalCredentials(): array
    {
        return $this->terminal->adminTerminalCredentials();
    }

    public function adminTerminalCredentialRevocationTargets(): array
    {
        return $this->terminal->adminTerminalCredentialRevocationTargets();
    }

    public function ownContractTimePreview(?ContractPreviewInput $input, bool $useOpening = false, ?string $accountMonth = null): array
    {
        return $this->contract->ownContractTimePreview($input, $useOpening, $accountMonth);
    }

    public function contractAccountPage(?int $target, int $historyPage, int $ledgerPage = 1): array
    {
        return $this->contract->contractAccountPage($target, $historyPage, $ledgerPage);
    }
}
