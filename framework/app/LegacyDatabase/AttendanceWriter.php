<?php

namespace App\LegacyDatabase;

use App\Accounts\AccountLifecycleAuthority;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\SQLiteConnection;
use LogicException;
use PDO;
use Pdo\Sqlite;
use RuntimeException;
use Throwable;

/** Opt-in domain bridge, not a path opener, route, or production connection. */
final class AttendanceWriter
{
    use TimeRecordWriterOperations;
    use TerminalProtocolWriterOperations;
    use TerminalAdministrationWriterOperations;
    use BusinessSettingsWriterOperations;
    use ContractAccountWriterOperations;
    use LoginBudgetWriterOperations;
    use AccountIntakeWriterOperations;
    use ManagedUserWriterOperations;
    use LdapSessionWriterOperations;
    use AccountLifecycleWriterOperations;
    use AccountLifecycleTerminalWriterOperations;
    use OwnPasswordWriterOperations;
    use ApiManagementWriterOperations;
    use HolidayRefillWriterOperations;
    use VacationWriterOperations;
    use LeaveAccountWriterOperations;
    use TeamCoverageWriterOperations;
    use ReviewDelegationWriterOperations;

    private readonly SQLiteConnection $connection;
    private bool $unusable = false;

    // The caller must first admit/preflight/adopt the known-v2 private file.
    // Own a bare stock connection: no shared manager, listeners, read replica,
    // transaction callbacks, or reconnect hooks can replace this writer's PDO.
    public function __construct(
        private readonly PDO $pdo,
        array $configuration,
        private readonly AuditContext $context,
        AuditFunctions $functions,
        private readonly bool $intakePolicyV4 = false,
        private readonly ?int $loginBudgetSchemaVersion = null,
        private readonly bool $accountLifecycleV5 = false,
        private readonly ?RuntimeAdmission $vacationAdmission = null,
    ) {
        if (! $pdo instanceof Sqlite || $pdo->inTransaction()
            || ($configuration['driver'] ?? null) !== 'sqlite'
            || ($configuration['transaction_mode'] ?? null) !== 'IMMEDIATE'
            || ($configuration['busy_timeout'] ?? null) !== 5000
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('A dedicated admitted Pdo\Sqlite writer with IMMEDIATE/5000 is required.');
        }
        if ($this->vacationAdmission !== null && $configuration !== $this->vacationAdmission->configuration(true)) {
            throw new LogicException('Vacation writer configuration differs from its admitted source.');
        }
        $databases = $pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
        if ($this->vacationAdmission!==null) {
            VacationWorkflowV7References::requireSourceConnection($pdo,$this->vacationAdmission);
        } elseif (count($databases) !== 1 || $databases[0]['name'] !== 'main'
            || $databases[0]['file'] !== ($configuration['database'] ?? null)) {
            throw new LogicException('Only the one admitted legacy main source is supported.');
        }
        if (! in_array($pdo->query('PRAGMA journal_mode')->fetchColumn(), ['delete', 'truncate', 'persist'], true)
            || (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn() !== 5000
            || (int) $pdo->query('PRAGMA query_only')->fetchColumn() !== 0) {
            throw new LogicException('Only the admitted rollback-journal file and its existing settings are supported.');
        }

        $functions->register($pdo);
        $this->connection = new SQLiteConnection($pdo, $configuration['database'], '', $configuration);
        $this->connection->setReconnector(static fn () => throw new RuntimeException('A writer must never reconnect; admit a fresh operation scope instead.'));
        require_once dirname(__DIR__, 3).'/lib/attendance.php';
        $this->assertIntakeProfile();
    }

    private function hasGenerationBoundAccountAuthority(): bool
    {
        return $this->accountLifecycleV5 || $this->vacationAdmission !== null;
    }

    /** Exact admitted vacation profile and lineage. */
    private function requireVacationWriterProfile(): void
    {
        $admission = $this->vacationAdmission;
        if ($admission === null || !$admission->isVacationWorkflowProfile()
            || $this->accountLifecycleV5 || !$this->intakePolicyV4
            || $admission->schemaVersion !== $this->loginBudgetSchemaVersion) {
            throw new LogicException('Exact vacation writer admission required.');
        }
        VacationWorkflowV7References::requireWorkflowAdmission($this->pdo, $admission);
    }

    /** One fixed Admin identity check; never infer a V5 actor from current-active alone. */
    private function assertAdminOperationAuthorityLocked(int $user, ?AccountLifecycleAuthority $authority,
        ?string $role = null): void
    {
        if (! $this->hasGenerationBoundAccountAuthority()) {
            if ($authority !== null) { throw new LogicException('V5 Admin authority cannot target an older account profile.'); }
            return;
        }
        if ($authority === null || $authority->id !== $user || $authority->source !== 'local' || $authority->role !== 'admin'
            || ($role !== null && $role !== $authority->role)) {
            throw new \AttendanceError('Sitzung nicht mehr gültig. Bitte neu anmelden.', 401);
        }
        $this->assertLifecyclePrincipalLocked($authority, localAdmin: true);
    }

    /** Existing business administration only; security administration stays local. */
    private function assertBusinessAdminAuthorityLocked(int $user,
        ?AccountLifecycleAuthority $authority, ?array $webContext): void
    {
        if ($webContext !== null) {
            if (array_keys($webContext) !== [0, 1]
                || ! in_array($webContext[0], ['local', 'ldap'], true)
                || ! is_string($webContext[1]) || preg_match('/\A[a-f0-9]{64}\z/', $webContext[1]) !== 1) {
                throw new \AttendanceError('Sitzung nicht mehr gültig. Bitte neu anmelden.', 401);
            }
            // Only the verified existing-account provider supplies this source/hash.
            // Current role/source/hash and V5 generation are checked under this lock.
            $this->assertExpectedWebPrincipal($user, $webContext[0], $webContext[1], 'admin', $authority);
            return;
        }
        $this->assertAdminOperationAuthorityLocked($user, $authority);
        $actor = att_one($this->pdo, 'SELECT role,auth_source FROM users WHERE id=?', [$user]);
        if ($user < 1 || $actor === null || $actor['role'] !== 'admin' || $actor['auth_source'] !== 'local') {
            throw new AuthorizationException('Nur die aktuelle Verwaltung darf diese Facheinstellung ändern.');
        }
    }

    /** Trusted guard-derived pair only; never accepted from command/request data. */
    private function assertExpectedWebPrincipal(int $user, ?string $source, #[\SensitiveParameter] ?string $version,
        ?string $role = null, ?AccountLifecycleAuthority $lifecycleAuthority = null): void
    {
        if ($this->hasGenerationBoundAccountAuthority()) {
            if ($lifecycleAuthority === null || ! $lifecycleAuthority->binds($user, $source, $version, $role)) {
                throw new \AttendanceError('Sitzung nicht mehr gültig. Bitte neu anmelden.', 401);
            }
            $this->assertLifecyclePrincipalLocked($lifecycleAuthority,
                localAdmin: $source === 'local' && $role === 'admin');

            return;
        }
        if ($lifecycleAuthority !== null) {
            throw new LogicException('A V5 authority cannot target an older account profile.');
        }
        if ($source === null && $version === null) {
            return; // Existing local/API/terminal methods do not gain new rules.
        }
        if (! $this->pdo->inTransaction() || ! in_array($source, ['local', 'ldap'], true)
            || ! is_string($version) || preg_match('/\A[a-f0-9]{64}\z/', $version) !== 1) {
            throw new \AttendanceError('Sitzung nicht mehr gültig. Bitte neu anmelden.', 401);
        }
        $actor = att_one($this->pdo, 'SELECT role,auth_source,password FROM users WHERE id=?', [$user]);
        if ($user < 1 || $actor === null || $actor['auth_source'] !== $source
            || ! in_array($actor['role'], ['user', 'supervisor', 'admin'], true)
            || ($role !== null && $actor['role'] !== $role)
            || ! is_string($actor['password']) || ! $actor['password']
            || ! hash_equals($version, hash('sha256', $actor['password']))) {
            throw new \AttendanceError('Sitzung nicht mehr gültig. Bitte neu anmelden.', 401);
        }
    }

    // The single existing #75 transaction/guard/failure lifecycle, shared only
    // internally. No public arbitrary-write API or second transaction manager.
    private function executeLocked(Closure $body, ?Closure $auditScope = null, bool $lifecycleReady = false): mixed
    {
        $this->assertIdle();
        // V5 is not globally active. Until every facade/channel carries a
        // captured generation, old operations (including API null/null) must
        // refuse V5 before BEGIN, rather than silently applying V4 rules.
        if ($this->hasGenerationBoundAccountAuthority() && ! $lifecycleReady) {
            throw new LogicException('This operation is not yet bound to V5 account authority.');
        }
        // The legacy operation still sets globals. Framework UDFs use scoped
        // context instead; nevertheless restore even pre-existing null values.
        $globals = array_intersect_key($GLOBALS, array_flip(['audit_actor', 'audit_reason']));
        $commitAttempted = false;

        try {
            $transaction = function () use ($body, &$commitAttempted): mixed {
                // Exactly one attempt. Laravel owns BEGIN/COMMIT/ROLLBACK and
                // transactionLevel; the domain's raw-BEGIN wrapper is NOT used.
                $this->connection->beginTransaction();
                $this->assertActive();
                $response = $body();
                $this->assertActive();
                $commitAttempted = true;
                $this->connection->commit();
                $this->assertIdle();

                return $response;
            };

            return $auditScope === null ? $transaction() : $auditScope($transaction);
        } catch (Throwable $error) {
            try {
                // Explicit begin/commit (not transaction()) leaves Laravel's
                // level intact on COMMIT failure. Rollback also releases a BUSY
                // commit's still-live SQLite transaction; never retry the body.
                if ($this->connection->getRawPdo() !== $this->pdo) {
                    $this->unusable = true;
                    // Never roll back/commit a replacement handle. The captured
                    // PDO is the only handle that may own our domain mutation.
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                } else {
                    $this->connection->rollBack(0);
                }
                $this->assertIdle();
            } catch (Throwable) {
                $this->unusable = true;
                // A known domain refusal is no longer a confirmed outcome when
                // cleanup/idle state is unknown. Never expose either failure or
                // let callers treat it as safe validation/replay feedback.
                throw new RuntimeException('Writer outcome could not be confirmed. Do not retry automatically.');
            }
            if ($commitAttempted) {
                // COMMIT may have succeeded before its acknowledgement/callback
                // failed. An idle handle cannot prove the mutation rolled back.
                $this->unusable = true;
                throw new RuntimeException('Writer outcome could not be confirmed. Do not retry automatically.');
            }
            throw $error;
        } finally {
            unset($GLOBALS['audit_actor'], $GLOBALS['audit_reason']);
            foreach ($globals as $key => $value) {
                $GLOBALS[$key] = $value;
            }
        }
    }

    private function assertIdle(): void
    {
        if ($this->unusable || $this->connection->getRawPdo() !== $this->pdo
            || $this->connection->transactionLevel() !== 0 || $this->pdo->inTransaction()) {
            throw new LogicException('The writer is not idle; nesting, savepoints and connection replacement are forbidden.');
        }
    }

    private function assertActive(): void
    {
        if ($this->connection->getRawPdo() !== $this->pdo
            || $this->connection->transactionLevel() !== 1 || ! $this->pdo->inTransaction()) {
            throw new LogicException('The single writer transaction was replaced or interrupted.');
        }
    }
}
