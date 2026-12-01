<?php

namespace App\LegacyDatabase;

use App\Accounts\IntakePolicy;
use App\Chrono\ContractAccountSchema;
use App\Chrono\ContractBalanceSchema;
use App\Vacation\PlanningSchema;
use App\Vacation\VacationSchema;
use LogicException;
use PDO;
use Pdo\Sqlite;

/** Trusted operator manifest, not a request DTO or automatic admission claim. */
final readonly class RuntimeAdmission
{
    public const INTAKE_POLICY_SQL = 'SELECT id,manual_enabled,ldap_sync_enabled,registration_enabled,revision,updated_at,updated_by FROM user_intake_policy ORDER BY id LIMIT 2';

    // Uninitialized for older profiles: their array/JSON/serialization bytes stay exact.
    private string $accountLifecycleSchemaSignature;
    private string $vacationWorkflowSchemaSignature;
    private string $vacationPlanningSchemaSignature;
    private string $contractAccountSchemaSignature;

    public function accountLifecycleSchemaSignature(): ?string
    {
        return isset($this->accountLifecycleSchemaSignature) ? $this->accountLifecycleSchemaSignature : null;
    }

    public function vacationWorkflowSchemaSignature(): ?string
    {
        return isset($this->vacationWorkflowSchemaSignature) ? $this->vacationWorkflowSchemaSignature : null;
    }

    public function vacationPlanningSchemaSignature(): ?string
    {
        return $this->vacationPlanningSchemaSignature ?? null;
    }

    public function contractAccountSchemaSignature(): ?string
    {
        return $this->contractAccountSchemaSignature ?? null;
    }

    private function __construct(
        public string $path,
        public int $device,
        public int $inode,
        public int $schemaVersion,
        public string $schemaSignature,
        public int $foreignKeys,
        public string $journalMode,
        public int $synchronous,
        public ?string $schemaProfile = null,
        public ?string $baseSchemaSignature = null,
        public ?string $userAuditSchemaSignature = null,
        public ?string $intakePolicySchemaSignature = null,
        ?string $accountLifecycleSignature = null,
        ?string $vacationWorkflowSignature = null,
        ?string $vacationPlanningSignature = null,
        ?string $contractAccountSignature = null,
    ) {
        if ($accountLifecycleSignature !== null) { $this->accountLifecycleSchemaSignature = $accountLifecycleSignature; }
        if ($vacationWorkflowSignature !== null) { $this->vacationWorkflowSchemaSignature = $vacationWorkflowSignature; }
        if ($vacationPlanningSignature !== null) { $this->vacationPlanningSchemaSignature = $vacationPlanningSignature; }
        if ($contractAccountSignature !== null) { $this->contractAccountSchemaSignature = $contractAccountSignature; }
    }

    /** Pure manifest lineage capability; runtime file admission is still mandatory. */
    public function isGenerationBoundAccountProfile(): bool
    {
        return $this->schemaProfile === 'account-lifecycle-v5' || $this->isVacationWorkflowProfile();
    }

    public function isVacationWorkflowProfile(): bool
    {
        return $this->schemaProfile === VacationSchema::PROFILE || $this->supportsVacationPlanning();
    }

    public function isVacationPlanningV8(): bool
    {
        return $this->schemaProfile === PlanningSchema::PROFILE;
    }

    public function supportsVacationPlanning(): bool
    {
        return $this->planningSchemaVersion() >= 8;
    }

    public function planningSchemaVersion(): int
    {
        return match ($this->schemaProfile) {
            PlanningSchema::PROFILE => 8,
            ContractAccountSchema::PROFILE => 9,
            ContractBalanceSchema::PROFILE => 10,
            default => 0,
        };
    }

    public function supportsContractAccount(): bool
    {
        return $this->planningSchemaVersion() >= 9;
    }

    public function isContractBalanceV10(): bool
    {
        return $this->schemaProfile === ContractBalanceSchema::PROFILE;
    }

    public function isContractAccountV9(): bool
    {
        return $this->schemaProfile === ContractAccountSchema::PROFILE;
    }

    // Pure configuration validation: no stat, file read, PDO or source bootstrap.
    public static function fromConfiguration(array $manifest): self
    {
        $keys = ['path', 'device', 'inode', 'schema_version', 'schema_signature', 'foreign_keys', 'journal_mode', 'synchronous'];
        $profile = null;
        $baseSignature = null;
        $userAuditSignature = null;
        $intakePolicySignature = null;
        $accountLifecycleSignature = null;
        $vacationWorkflowSignature = null;
        $vacationPlanningSignature = null;
        $contractAccountSignature = null;
        if (array_key_exists('schema_profile', $manifest) || array_key_exists('base_schema_signature', $manifest)
            || array_key_exists('user_audit_schema_signature', $manifest)
            || array_key_exists('intake_policy_schema_signature', $manifest)) {
            $keys = [...$keys, 'schema_profile', 'base_schema_signature'];
            $profile = $manifest['schema_profile'] ?? null;
            $baseSignature = $manifest['base_schema_signature'] ?? null;
            if (in_array($profile, [VacationSchema::PROFILE, PlanningSchema::PROFILE, ContractAccountSchema::PROFILE, ContractBalanceSchema::PROFILE], true)) {
                $keys = [...$keys, 'user_audit_schema_signature', 'intake_policy_schema_signature', 'account_lifecycle_schema_signature'];
                $userAuditSignature = $manifest['user_audit_schema_signature'] ?? null;
                $intakePolicySignature = $manifest['intake_policy_schema_signature'] ?? null;
                $accountLifecycleSignature = $manifest['account_lifecycle_schema_signature'] ?? null;
                foreach ([$baseSignature, $userAuditSignature, $intakePolicySignature, $accountLifecycleSignature, $manifest['schema_signature'] ?? null] as $value) {
                    if (!is_string($value)) { throw new LogicException('Complete distinct vacation profile signatures required.'); }
                }
                if ($profile !== VacationSchema::PROFILE) {
                    $keys[] = 'vacation_workflow_schema_signature';
                    $vacationWorkflowSignature = $manifest['vacation_workflow_schema_signature'] ?? null;
                    if (!is_string($vacationWorkflowSignature)) { throw new LogicException('A complete V7 predecessor signature is required.'); }
                    if ($profile === ContractAccountSchema::PROFILE || $profile === ContractBalanceSchema::PROFILE) {
                        $keys[] = 'vacation_planning_schema_signature';
                        $vacationPlanningSignature = $manifest['vacation_planning_schema_signature'] ?? null;
                        if (!is_string($vacationPlanningSignature)) { throw new LogicException('A complete V8 predecessor signature is required.'); }
                        if ($profile === ContractBalanceSchema::PROFILE) {
                            $keys[] = 'contract_account_schema_signature';
                            $contractAccountSignature = $manifest['contract_account_schema_signature'] ?? null;
                            if (!is_string($contractAccountSignature)) { throw new LogicException('A complete V9 predecessor signature is required.'); }
                            self::contractBalanceV10LedgerRows($baseSignature, $userAuditSignature, $intakePolicySignature,
                                $accountLifecycleSignature, $vacationWorkflowSignature, $vacationPlanningSignature,
                                $contractAccountSignature, $manifest['schema_signature']);
                        } else {
                            self::contractAccountV9LedgerRows($baseSignature, $userAuditSignature, $intakePolicySignature,
                                $accountLifecycleSignature, $vacationWorkflowSignature, $vacationPlanningSignature, $manifest['schema_signature']);
                        }
                    } else {
                        self::vacationPlanningV8LedgerRows($baseSignature, $userAuditSignature, $intakePolicySignature,
                            $accountLifecycleSignature, $vacationWorkflowSignature, $manifest['schema_signature']);
                    }
                } else {
                    self::vacationWorkflowV7LedgerRows($baseSignature, $userAuditSignature, $intakePolicySignature,
                        $accountLifecycleSignature, $manifest['schema_signature']);
                }
            } elseif ($profile === 'account-lifecycle-v5') {
                $keys = [...$keys, 'user_audit_schema_signature', 'intake_policy_schema_signature'];
                $userAuditSignature = $manifest['user_audit_schema_signature'] ?? null;
                $intakePolicySignature = $manifest['intake_policy_schema_signature'] ?? null;
                if (! is_string($baseSignature) || ! is_string($userAuditSignature)
                    || ! is_string($intakePolicySignature) || ! is_string($manifest['schema_signature'] ?? null)) {
                    throw new LogicException('The complete distinct V2/V3/V4/V5 signature chain is required.');
                }
                self::accountLifecycleV5LedgerRows($baseSignature, $userAuditSignature, $intakePolicySignature, $manifest['schema_signature']);
            } elseif ($profile === 'intake-policy-v4') {
                $keys[] = 'user_audit_schema_signature';
                $userAuditSignature = $manifest['user_audit_schema_signature'] ?? null;
                if (! is_string($baseSignature) || ! preg_match('/^[a-f0-9]{64}$/D', $baseSignature)
                    || ! is_string($userAuditSignature) || ! preg_match('/^[a-f0-9]{64}$/D', $userAuditSignature)
                    || $baseSignature === $userAuditSignature || $baseSignature === ($manifest['schema_signature'] ?? null)
                    || $userAuditSignature === ($manifest['schema_signature'] ?? null)) {
                    throw new LogicException('The complete distinct V2/V3/V4 signature chain is required.');
                }
            } elseif ($profile !== 'user-audit-v3' || ! is_string($baseSignature)
                || ! preg_match('/^[a-f0-9]{64}$/D', $baseSignature)
                || $baseSignature === ($manifest['schema_signature'] ?? null)) {
                throw new LogicException('An explicit complete user-audit-v3 profile and distinct base signature are required.');
            }
        }
        if (count($manifest) !== count($keys) || array_diff($keys, array_keys($manifest)) !== []) {
            throw new LogicException('A complete explicit runtime database admission manifest is required.');
        }
        $path = $manifest['path'];
        $signature = $manifest['schema_signature'];
        if (! is_string($path) || $path === '' || $path[0] !== '/' || str_contains($path, "\0")
            || array_intersect(explode('/', substr($path, 1)), ['', '.', '..']) !== []
            || ! is_string($signature) || ! preg_match('/^[a-f0-9]{64}$/D', $signature)
            || ! in_array($manifest['journal_mode'], ['delete', 'truncate', 'persist'], true)) {
            throw new LogicException('Only an explicit canonical known-v2 rollback-journal admission is supported.');
        }

        $device = self::integer($manifest['device']);
        $inode = self::integer($manifest['inode']);
        $version = self::integer($manifest['schema_version']);
        $foreignKeys = self::integer($manifest['foreign_keys']);
        $synchronous = self::integer($manifest['synchronous']);
        if ($inode < 1 || $version < 1 || ! in_array($foreignKeys, [0, 1], true)
            || ! in_array($synchronous, [0, 1, 2, 3], true)) {
            throw new LogicException('The runtime database identity and approved settings are invalid.');
        }

        return new self($path, $device, $inode, $version, $signature, $foreignKeys, $manifest['journal_mode'], $synchronous, $profile, $baseSignature, $userAuditSignature, $intakePolicySignature, $accountLifecycleSignature, $vacationWorkflowSignature, $vacationPlanningSignature, $contractAccountSignature);
    }

    /** Pure exact ledger projection shared by all PDO/SQLite3 admission sites. */
    public function expectedLedgerRows(): array
    {
        return match ($this->schemaProfile) {
            ContractBalanceSchema::PROFILE => self::contractBalanceV10LedgerRows(...array_values($this->vacationSchemaSignatures())),
            ContractAccountSchema::PROFILE => self::contractAccountV9LedgerRows(...array_values($this->vacationSchemaSignatures())),
            PlanningSchema::PROFILE => self::vacationPlanningV8LedgerRows($this->baseSchemaSignature, $this->userAuditSchemaSignature,
                $this->intakePolicySchemaSignature, $this->accountLifecycleSchemaSignature(), $this->vacationWorkflowSchemaSignature(), $this->schemaSignature),
            'vacation-requests-v7' => self::vacationWorkflowV7LedgerRows($this->baseSchemaSignature, $this->userAuditSchemaSignature, $this->intakePolicySchemaSignature, $this->accountLifecycleSchemaSignature(), $this->schemaSignature),
            'account-lifecycle-v5' => self::accountLifecycleV5LedgerRows($this->baseSchemaSignature, $this->userAuditSchemaSignature, $this->intakePolicySchemaSignature, $this->schemaSignature),
            'user-audit-v3' => self::userAuditV3LedgerRows($this->baseSchemaSignature, $this->schemaSignature),
            'intake-policy-v4' => self::intakePolicyV4LedgerRows($this->baseSchemaSignature, $this->userAuditSchemaSignature, $this->schemaSignature),
            default => [['id' => 1, 'migration' => V2Adoption::migrationName($this->schemaSignature), 'batch' => 1]],
        };
    }

    /** Explicit independent V7 lineage; never invent or adopt reserved V6. */
    public static function vacationWorkflowV7LedgerRows(string $baseSignature, string $userAuditSignature,
        string $intakePolicySignature, string $accountLifecycleSignature, string $postSignature): array
    {
        $signatures = [$baseSignature, $userAuditSignature, $intakePolicySignature, $accountLifecycleSignature, $postSignature];
        foreach ($signatures as $signature) {
            if (!preg_match('/^[a-f0-9]{64}$/D', $signature)) { throw new LogicException('Five complete vacation profile signatures required.'); }
        }
        if (count(array_unique($signatures)) !== 5) { throw new LogicException('Five distinct vacation profile signatures required.'); }
        return [...self::accountLifecycleV5LedgerRows($baseSignature, $userAuditSignature, $intakePolicySignature, $accountLifecycleSignature),
            ['id' => 5, 'migration' => '2026_10_30_000007_vacation_requests_v7_'.$postSignature, 'batch' => 5]];
    }

    public function assertVacationWorkflowState(array $versions, array $rows): void
    {
        if ($versions !== $this->vacationApplicationVersions() || count($rows) !== 1) {
            throw new LogicException('Complete admitted vacation profile state required.');
        }
        IntakePolicy::fromRow($rows[0]);
    }

    public function vacationApplicationVersions(): array
    {
        return match ($this->schemaProfile) {
            VacationSchema::PROFILE => VacationSchema::VERSIONS,
            PlanningSchema::PROFILE => PlanningSchema::VERSIONS,
            ContractAccountSchema::PROFILE => ContractAccountSchema::VERSIONS,
            ContractBalanceSchema::PROFILE => ContractBalanceSchema::VERSIONS,
            default => throw new LogicException('Explicit vacation profile required.'),
        };
    }

    public static function vacationPlanningV8LedgerRows(string $baseSignature, string $userAuditSignature,
        string $intakePolicySignature, string $accountLifecycleSignature, string $vacationSignature, string $postSignature): array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $postSignature) !== 1
            || in_array($postSignature, [$baseSignature, $userAuditSignature, $intakePolicySignature,
                $accountLifecycleSignature, $vacationSignature], true)) {
            throw new LogicException('A distinct V8 vacation planning schema signature is required.');
        }

        return [...self::vacationWorkflowV7LedgerRows($baseSignature, $userAuditSignature, $intakePolicySignature,
            $accountLifecycleSignature, $vacationSignature),
            ['id' => 6, 'migration' => '2026_12_01_000008_vacation_planning_v8_'.$postSignature, 'batch' => 6]];
    }

    public function vacationSchemaSignatures(): array
    {
        if (!$this->isVacationWorkflowProfile()) { throw new LogicException('Explicit vacation profile required.'); }
        $signatures = [
            'base_schema_signature' => $this->baseSchemaSignature,
            'user_audit_schema_signature' => $this->userAuditSchemaSignature,
            'intake_policy_schema_signature' => $this->intakePolicySchemaSignature,
            'account_lifecycle_schema_signature' => $this->accountLifecycleSchemaSignature(),
        ];
        if ($this->supportsVacationPlanning()) {
            $signatures['vacation_workflow_schema_signature'] = $this->vacationWorkflowSchemaSignature();
        }
        if ($this->supportsContractAccount()) {
            $signatures['vacation_planning_schema_signature'] = $this->vacationPlanningSchemaSignature();
        }
        if ($this->isContractBalanceV10()) {
            $signatures['contract_account_schema_signature'] = $this->contractAccountSchemaSignature();
        }
        return $signatures + ['schema_signature' => $this->schemaSignature];
    }

    public static function contractAccountV9LedgerRows(string $base, string $audit, string $intake,
        string $lifecycle, string $vacation, string $planning, string $post): array
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $post) !== 1 || in_array($post, [$base, $audit, $intake, $lifecycle, $vacation, $planning], true)) {
            throw new LogicException('A distinct V9 contract account schema signature is required.');
        }
        return [...self::vacationPlanningV8LedgerRows($base, $audit, $intake, $lifecycle, $vacation, $planning),
            ['id' => 7, 'migration' => '2026_12_01_000009_contract_account_v9_'.$post, 'batch' => 7]];
    }

    public static function contractBalanceV10LedgerRows(string $base, string $audit, string $intake,
        string $lifecycle, string $vacation, string $planning, string $terms, string $post): array
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $post) !== 1 || in_array($post, [$base, $audit, $intake, $lifecycle, $vacation, $planning, $terms], true)) {
            throw new LogicException('A distinct V10 contract balance schema signature is required.');
        }
        return [...self::contractAccountV9LedgerRows($base, $audit, $intake, $lifecycle, $vacation, $planning, $terms),
            ['id' => 8, 'migration' => '2026_12_01_000010_contract_balance_v10_'.$post, 'batch' => 8]];
    }

    public static function accountLifecycleV5LedgerRows(string $baseSignature, string $userAuditSignature, string $intakePolicySignature, string $postSignature): array
    {
        $signatures = [$baseSignature, $userAuditSignature, $intakePolicySignature, $postSignature];
        foreach ($signatures as $signature) {
            if (! preg_match('/^[a-f0-9]{64}$/D', $signature)) {
                throw new LogicException('Four complete distinct account-lifecycle-v5 signatures are required.');
            }
        }
        if (count(array_unique($signatures)) !== 4) {
            throw new LogicException('Four complete distinct account-lifecycle-v5 signatures are required.');
        }

        return [...self::intakePolicyV4LedgerRows($baseSignature, $userAuditSignature, $intakePolicySignature),
            ['id' => 4, 'migration' => '2026_10_28_000004_account_lifecycle_v5_'.$postSignature, 'batch' => 4]];
    }

    /** Pure exact V5 application/policy rows; V4 validation remains unchanged. */
    public function assertAccountLifecycleState(array $versions, array $rows): void
    {
        if ($this->schemaProfile !== 'account-lifecycle-v5' || $versions !== [1, 2, 3, 4, 5] || count($rows) !== 1) {
            throw new LogicException('The complete admitted account-lifecycle-v5 state is required.');
        }
        IntakePolicy::fromRow($rows[0]);
    }

    public static function intakePolicyV4LedgerRows(string $baseSignature, string $userAuditSignature, string $postSignature): array
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $postSignature)
            || in_array($postSignature, [$baseSignature, $userAuditSignature], true)) {
            throw new LogicException('A distinct complete intake-policy-v4 signature is required.');
        }

        return [...self::userAuditV3LedgerRows($baseSignature, $userAuditSignature),
            ['id' => 3, 'migration' => '2026_10_28_000003_intake_policy_v4_'.$postSignature, 'batch' => 3]];
    }

    /** Pure row validation shared by PDO and native SQLite snapshot ingress. */
    public function assertIntakePolicyState(array $versions, array $rows): void
    {
        if ($this->schemaProfile !== 'intake-policy-v4' || $versions !== [1, 2, 3, 4] || count($rows) !== 1) {
            throw new LogicException('The complete admitted intake-policy-v4 state is required.');
        }
        IntakePolicy::fromRow($rows[0]);
    }

    public static function userAuditV3MigrationName(string $signature): string
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $signature)) {
            throw new LogicException('A complete user-audit-v3 schema signature is required.');
        }

        return '2026_10_28_000002_user_audit_v3_'.$signature;
    }

    public static function userAuditV3LedgerRows(string $baseSignature, string $postSignature): array
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $baseSignature) || $baseSignature === $postSignature) {
            throw new LogicException('A distinct complete original V2 signature is required.');
        }

        return [
            ['id' => 1, 'migration' => V2Adoption::migrationName($baseSignature), 'batch' => 1],
            ['id' => 2, 'migration' => self::userAuditV3MigrationName($postSignature), 'batch' => 2],
        ];
    }

    public function configuration(bool $write = false): array
    {
        return [
            'driver' => 'sqlite',
            'database' => $this->path,
            'prefix' => '',
            'busy_timeout' => 5000,
            // Do not change journal/FK/synchronous policy while connecting.
            'options' => [
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                Sqlite::ATTR_OPEN_FLAGS => $write ? Sqlite::OPEN_READWRITE : Sqlite::OPEN_READONLY,
            ],
            'transaction_mode' => $write ? 'IMMEDIATE' : 'DEFERRED',
            'name' => $write ? 'chrono_runtime_writer' : 'chrono',
        ];
    }

    private static function integer(mixed $value): int
    {
        if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value)
            && strlen($value) <= strlen((string) PHP_INT_MAX)
            && (strlen($value) < strlen((string) PHP_INT_MAX) || strcmp($value, (string) PHP_INT_MAX) <= 0)) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < 0) {
            throw new LogicException('Admission numbers must be explicit nonnegative integers.');
        }

        return $value;
    }
}
