<?php

namespace App\LegacyDatabase;

use App\Accounts\AccountLifecycleAuthority;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;
use PDO;

trait AccountIntakeWriterOperations
{
    /** Operator-authorized setup only; the empty-state decision is made under this lock. */
    public function firstLocalAdministrator(string $username, string $email, #[\SensitiveParameter] string $passwordHash): bool
    {
        if ((password_get_info($passwordHash)['algoName'] ?? 'unknown') !== 'bcrypt') {
            throw new \InvalidArgumentException('A configured bcrypt setup hash is required.');
        }
        if ($this->hasGenerationBoundAccountAuthority() && ! AccountLifecycleAuthority::locallyLoginEligibleAdmin([
            'username' => $username, 'password' => $passwordHash, 'role' => 'admin', 'auth_source' => 'local',
            'account_status' => 'active', 'auth_generation' => 1,
        ])) {
            throw new \InvalidArgumentException('A locally login-eligible first administrator is required.');
        }
        return $this->executeLocked(function () use ($username, $email, $passwordHash): bool {
            if ($this->hasGenerationBoundAccountAuthority()) { $this->assertIntakeProfileLocked(true); }
            // ALL users, not only admins: never take over an existing installation.
            if ((int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) {
                return false;
            }
            $statement = $this->pdo->prepare($this->hasGenerationBoundAccountAuthority()
                ? "INSERT INTO users (username,password,email,role,auth_source,token,department_id,supervisor_id,regelarbeitszeit,ueberstunden,account_status,auth_generation) VALUES (?,?,?,'admin','local',NULL,NULL,NULL,8,0,'active',1)"
                : "INSERT INTO users (username,password,email,role,auth_source,token,department_id,supervisor_id,regelarbeitszeit,ueberstunden) VALUES (?,?,?,'admin','local',NULL,NULL,NULL,8,0)");
            $statement->execute([$username, $passwordHash, $email]);
            $statement->closeCursor();
            if (getenv('APP_TERMINAL_ENABLED') === '1') {
                $this->pdo->exec('UPDATE terminal_settings SET enabled=1 WHERE id=1');
            }
            return true;
        }, fn (Closure $transaction): mixed => $this->context->run('setup:first-local-admin', 'First administrator setup', $transaction),
            lifecycleReady: $this->hasGenerationBoundAccountAuthority());
    }

    /** Existing create only; no request actor, auth source, token or SQL callback. */
    public function createLocalUser(int $user, mixed $username, mixed $password, mixed $email, mixed $role,
        mixed $department, mixed $supervisor, mixed $regularHours, mixed $carryIn,
        ?int $expectedPolicyRevision = null, #[\SensitiveParameter] ?string $expectedWebVersion = null,
        ?AccountLifecycleAuthority $lifecycleAuthority = null): bool
    {
        // Exact native required-field semantics, without trim/default/coercion.
        if (empty($username) || empty($password) || empty($email) || empty($role)
            || empty($department) || empty($regularHours)) {
            return false;
        }
        // HTTP form fields are raw strings. Refuse malformed arrays/objects rather
        // than letting password_hash/PDO coerce them or emit technical diagnostics.
        foreach ([$username, $password, $email, $role, $department, $supervisor, $regularHours, $carryIn] as $value) {
            if ($value !== null && ! is_string($value)) {
                throw new \InvalidArgumentException('Ungültige Benutzereingabe.');
            }
        }
        require_once dirname(__DIR__, 3).'/lib/admin_users.php';

        return $this->executeLocked(function () use ($user, $username, $password, $email, $role,
            $department, $supervisor, $regularHours, $carryIn, $expectedPolicyRevision, $expectedWebVersion, $lifecycleAuthority): bool {
            $this->requireIntakeLocked(\App\Accounts\IntakeMethod::Manual, $expectedPolicyRevision, $user, $expectedWebVersion, $lifecycleAuthority);
            $actor = att_one($this->pdo, 'SELECT role,auth_source FROM users WHERE id=?', [$user]);
            if ($user < 1 || $actor === null || $actor['role'] !== 'admin' || $actor['auth_source'] !== 'local') {
                throw new AuthorizationException('Nur die Verwaltung darf Benutzer erstellen.');
            }
            \admin_validate_user_fields($username, $email, $regularHours, $carryIn);
            // Existing exact role/department/supervisor/chain validation on this
            // same locked PDO. Never call the native raw-BEGIN wrapper here.
            $assignment = \validateUserAssignment($this->pdo, $role, $supervisor, $department);
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $statement = $this->pdo->prepare($this->hasGenerationBoundAccountAuthority()
                ? "INSERT INTO users (username, password, email, role, department_id, supervisor_id, regelarbeitszeit, ueberstunden, account_status, auth_generation) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', 1)"
                : 'INSERT INTO users (username, password, email, role, department_id, supervisor_id, regelarbeitszeit, ueberstunden) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $statement->execute([$username, $hashedPassword, $email, $role,
                $assignment['department_id'], $assignment['supervisor_id'], $regularHours, $carryIn]);
            $statement->closeCursor();
            // Existing initial-work-model and audit triggers run once in this
            // transaction; auth_source/token retain their native defaults.
            return true;
        }, fn (Closure $transaction): mixed => $this->context->run('web:'.$user, 'admin.php', $transaction),
            lifecycleReady: $this->hasGenerationBoundAccountAuthority() && $lifecycleAuthority !== null);
    }

    /** Anonymous self-registration only: fixed ordinary role and no caller actor/privileges. */
    public function registerLocalUser(string $username, string $email, #[\SensitiveParameter] string $passwordHash,
        ?int $expectedPolicyRevision = null): bool
    {
        if ((password_get_info($passwordHash)['algoName'] ?? 'unknown') !== 'bcrypt') {
            throw new \InvalidArgumentException('A configured bcrypt registration hash is required.');
        }
        return $this->executeLocked(function () use ($username, $email, $passwordHash, $expectedPolicyRevision): bool {
            $this->requireIntakeLocked(\App\Accounts\IntakeMethod::Registration, $expectedPolicyRevision);
            // Do not strand first-admin bootstrap or trust an earlier page/count.
            if ($this->hasGenerationBoundAccountAuthority() ? ! $this->hasV5LocalAdministrationLocked()
                : att_one($this->pdo, "SELECT id FROM users WHERE role='admin' AND auth_source='local' LIMIT 1") === null) {
                throw new AuthorizationException('Ordinary registration requires existing local administration.');
            }
            if (att_one($this->pdo, 'SELECT id FROM users WHERE username=? OR email=? LIMIT 1', [$username, $email]) !== null) {
                return false;
            }
            $statement = $this->pdo->prepare($this->hasGenerationBoundAccountAuthority()
                ? "INSERT INTO users (username,password,email,role,auth_source,token,department_id,supervisor_id,regelarbeitszeit,ueberstunden,account_status,auth_generation) VALUES (?,?,?,'user','local',NULL,NULL,NULL,8,0,'active',1)"
                : "INSERT INTO users (username,password,email,role,auth_source,token,department_id,supervisor_id,regelarbeitszeit,ueberstunden) VALUES (?,?,?,'user','local',NULL,NULL,NULL,8,0)");
            $statement->execute([$username, $passwordHash, $email]);
            $statement->closeCursor();
            // Existing model/audit triggers remain inside this one transaction.
            return true;
        }, fn (Closure $transaction): mixed => $this->context->run('web:registration', 'Self-registration', $transaction),
            lifecycleReady: $this->hasGenerationBoundAccountAuthority());
    }

    /** Trusted server Admin ID and completed materialized stage, never request identity. */
    public function importLdapUsers(int $user, #[\SensitiveParameter] \App\Ldap\MaterializedLdapImport $stage): array
    {
        require_once dirname(__DIR__, 3).'/lib/ldap_import.php';

        return $this->executeLocked(function () use ($user, $stage): array {
            $this->assertIntakeProfileLocked();
            if ($this->intakePolicyV4) {
                throw new LogicException('V4 LDAP intake requires the policy-bound operation.');
            }
            $actor = att_one($this->pdo, 'SELECT role,auth_source FROM users WHERE id=?', [$user]);
            if ($user < 1 || $actor === null || $actor['role'] !== 'admin' || $actor['auth_source'] !== 'local') {
                throw new AuthorizationException('Only current local administration may import LDAP users.');
            }
            // Read the complete eligible stage under this same writer lock,
            // before even ldap_settings or departments can be changed.
            $stage->refuseLocalAccountCollisions($this->pdo);

            return \chrono_ldap_import_locked($this->pdo, $stage->entries, $stage->host, $stage->port,
                $stage->bindUser, $stage->ciphertext, $stage->baseDn);
        }, fn (Closure $transaction): mixed => $this->context->run('web:'.$user, 'LDAP synchronization', $transaction));
    }

    /** Guard-derived ID/hash context and snapshot revision only, never request identity. */
    public function importLdapUsersWithIntakePolicy(int $user, #[\SensitiveParameter] string $expectedWebVersion,
        int $expectedPolicyRevision, #[\SensitiveParameter] \App\Ldap\MaterializedLdapImport $stage,
        ?AccountLifecycleAuthority $lifecycleAuthority = null): array
    {
        require_once dirname(__DIR__, 3).'/lib/ldap_import.php';

        return $this->executeLocked(function () use ($user, $expectedWebVersion, $expectedPolicyRevision, $stage, $lifecycleAuthority): array {
            $this->assertIntakeProfileLocked(true);
            $this->assertExpectedWebPrincipal($user, 'local', $expectedWebVersion, 'admin', $lifecycleAuthority);
            (new \App\Accounts\IntakePolicyStore($this->vacationAdmission))->requireAllowedLocked($this->pdo,
                \App\Accounts\IntakeMethod::LdapSync, $expectedPolicyRevision, $this->accountLifecycleV5);
            $stage->refuseLocalAccountCollisions($this->pdo, $this->hasGenerationBoundAccountAuthority());

            return \chrono_ldap_import_locked($this->pdo, $stage->entries, $stage->host, $stage->port,
                $stage->bindUser, $stage->ciphertext, $stage->baseDn, $this->hasGenerationBoundAccountAuthority(),
                $this->vacationAdmission !== null && !$this->vacationAdmission->supportsVacationPlanning(),
                $this->vacationAdmission?->supportsVacationPlanning() ?? false);
        }, fn (Closure $transaction): mixed => $this->context->run('web:'.$user, 'LDAP synchronization', $transaction),
            lifecycleReady: $this->hasGenerationBoundAccountAuthority() && $lifecycleAuthority !== null);
    }

    /** Strict persisted V4 policy CAS only; not an intake path or arbitrary account command. */
    public function changeIntakePolicy(int $user, #[\SensitiveParameter] string $expectedWebVersion,
        \App\Accounts\IntakePolicyChange $change, ?AccountLifecycleAuthority $lifecycleAuthority = null): void
    {
        $this->executeLocked(function () use ($user, $expectedWebVersion, $change, $lifecycleAuthority): void {
            $this->assertIntakeProfileLocked(true);
            $this->assertExpectedWebPrincipal($user, 'local', $expectedWebVersion, 'admin', $lifecycleAuthority);
            (new \App\Accounts\IntakePolicyStore($this->vacationAdmission))->applyLocked($this->pdo, $user, $change, $this->accountLifecycleV5);
        }, fn (Closure $transaction): mixed => $this->context->run('web:'.$user, 'Aufnahmewege ändern', $transaction),
            lifecycleReady: $this->hasGenerationBoundAccountAuthority() && $lifecycleAuthority !== null);
    }

    /** The explicit composition must agree with the actual database, never a request flag. */
    private function assertIntakeProfile(): void
    {
        $versions = $this->pdo->query('SELECT version FROM app_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        $policyType = $this->pdo->query("SELECT type FROM sqlite_schema WHERE type IN ('table','view') AND lower(name)='user_intake_policy'")->fetchColumn();
        if ($this->vacationAdmission !== null) {
            $this->requireVacationWriterProfile();
            return;
        }
        $matches = $this->accountLifecycleV5
            ? $this->intakePolicyV4 && $versions === [1, 2, 3, 4, 5] && $policyType === 'table'
            : ($this->intakePolicyV4
            ? $versions === [1, 2, 3, 4] && $policyType === 'table'
            : in_array($versions, [[1, 2], [1, 2, 3]], true) && $policyType === false);
        if (! $matches) {
            throw new LogicException('The admitted intake profile does not match the database.');
        }
    }

    private function assertIntakeProfileLocked(bool $requireV4 = false): void
    {
        $this->assertActive();
        $this->assertIntakeProfile();
        if ($requireV4 && ! $this->intakePolicyV4) {
            throw new LogicException('An explicit intake-policy-v4 writer is required.');
        }
    }

    /** Legacy profiles retain their contract; V4 never accepts an absent/stale server context. */
    private function requireIntakeLocked(\App\Accounts\IntakeMethod $method, ?int $revision,
        ?int $admin = null, #[\SensitiveParameter] ?string $version = null,
        ?AccountLifecycleAuthority $lifecycleAuthority = null): void
    {
        $this->assertIntakeProfileLocked();
        if (! $this->intakePolicyV4) {
            if ($revision !== null || $version !== null || $lifecycleAuthority !== null) {
                throw new LogicException('A V4 intake context cannot target a legacy profile.');
            }
            return;
        }
        if ($revision === null || $revision < 1) {
            throw new LogicException('A fresh server-derived V4 intake revision is required.');
        }
        if ($method === \App\Accounts\IntakeMethod::Manual) {
            if ($admin === null || $version === null) {
                throw new LogicException('A fresh local Admin intake context is required.');
            }
            $this->assertExpectedWebPrincipal($admin, 'local', $version, 'admin', $lifecycleAuthority);
        }
        (new \App\Accounts\IntakePolicyStore($this->vacationAdmission))->requireAllowedLocked($this->pdo, $method, $revision, $this->accountLifecycleV5);
    }

    /** Anonymous registration still needs an active usable local recovery Admin. */
    private function hasV5LocalAdministrationLocked(): bool
    {
        $this->assertIntakeProfileLocked(true);
        $statement = $this->pdo->query("SELECT username,password,role,auth_source,account_status,auth_generation FROM users WHERE role='admin' AND auth_source='local' AND account_status='active'");
        try {
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (AccountLifecycleAuthority::locallyLoginEligibleAdmin($row)) { return true; }
            }
            return false;
        } finally {
            $statement->closeCursor();
        }
    }
}
