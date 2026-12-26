<?php

namespace App\LegacyDatabase;

use App\Accounts\AccountLifecycleAuthority;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;

trait BusinessSettingsWriterOperations
{
    /** Trusted admin identity/role only; command user_id is the model target. */
    public function workModel(int $user, string $role, array $command,
        ?AccountLifecycleAuthority $lifecycleAuthority = null, ?array $webContext = null): void
    {
        if ($role !== 'admin') {
            throw new AuthorizationException('Nur die aktuelle Verwaltung darf Arbeitszeitmodelle ändern.');
        }
        require_once dirname(__DIR__, 3).'/lib/practice.php';

        $this->executeLocked(function () use ($user, $role, $command, $lifecycleAuthority, $webContext): void {
            $this->assertBusinessAdminAuthorityLocked($user, $lifecycleAuthority, $webContext);
            practice_work_model_apply_locked($this->pdo, $user, $role, $command,
                fn (string $reason, Closure $operation): mixed => $this->context->run('web:'.$user, $reason, $operation),
            );
        }, lifecycleReady: $this->hasGenerationBoundAccountAuthority() && $lifecycleAuthority !== null);
    }

    /** One fixed Admin operation; no caller-supplied role, PDO or SQL callback. */
    public function pauseSettings(int $user, mixed $hoursThresholds, mixed $minimumPauses,
        ?AccountLifecycleAuthority $lifecycleAuthority = null, ?array $webContext = null): void
    {
        require_once dirname(__DIR__, 3).'/lib/pause_settings.php';
        // Exact native complete-list validation before any DELETE/INSERT or transaction.
        $rules = \validatePauseSettings($hoursThresholds, $minimumPauses);

        $this->executeLocked(function () use ($user, $rules, $lifecycleAuthority, $webContext): void {
            $this->assertBusinessAdminAuthorityLocked($user, $lifecycleAuthority, $webContext);
            // Re-authorize under the existing IMMEDIATE writer lock, not against
            // a request role or an earlier rendered/refreshed guard snapshot.
            $actor = att_one($this->pdo, 'SELECT role,auth_source FROM users WHERE id=?', [$user]);
            if ($user < 1 || $actor === null || $actor['role'] !== 'admin' || ! in_array($actor['auth_source'], ['local', 'ldap'], true)) {
                throw new AuthorizationException('Nur die Verwaltung darf Pauseneinstellungen ändern.');
            }

            \replacePauseSettingsLocked($this->pdo, $rules);
        }, fn (Closure $transaction): mixed => $this->context->run('web:'.$user, 'Pausenregeln ersetzen', $transaction),
            lifecycleReady: $this->hasGenerationBoundAccountAuthority() && $lifecycleAuthority !== null);
    }

    /** Fixed department operations; native wrapper transactions must not nest here. */
    public function department(int $user, string $operation, mixed $departmentId, mixed $departmentName,
        ?AccountLifecycleAuthority $lifecycleAuthority = null, ?array $webContext = null): bool
    {
        require_once dirname(__DIR__, 3).'/lib/departments.php';
        if (! in_array($operation, ['create', 'rename', 'delete'], true)) {
            throw new \InvalidArgumentException('Unbekannte Abteilungsaktion.');
        }

        // Native validation remains before BEGIN; do not trim or coerce form values.
        if ($operation === 'create' && \department_create_name_missing($departmentName)) {
            return false;
        }
        $targetId = $operation === 'delete' ? \department_delete_id($departmentId) : $departmentId;

        return $this->executeLocked(function () use ($user, $operation, $targetId, $departmentName, $lifecycleAuthority, $webContext): bool {
            $this->assertBusinessAdminAuthorityLocked($user, $lifecycleAuthority, $webContext);
            $actor = att_one($this->pdo, 'SELECT role,auth_source FROM users WHERE id=?', [$user]);
            if ($user < 1 || $actor === null || $actor['role'] !== 'admin' || ! in_array($actor['auth_source'], ['local', 'ldap'], true)) {
                throw new AuthorizationException('Nur die Verwaltung darf Abteilungen ändern.');
            }

            match ($operation) {
                'create' => \department_create_core($this->pdo, $departmentName),
                'rename' => \department_rename_core($this->pdo, $targetId, $departmentName),
                'delete' => \department_delete_locked($this->pdo, $targetId),
            };

            return true;
        }, lifecycleReady: $this->hasGenerationBoundAccountAuthority() && $lifecycleAuthority !== null);
    }
}
