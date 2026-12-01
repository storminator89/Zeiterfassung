<?php

namespace App\LegacyDatabase;

use App\Accounts\AccountLifecycleAuthority;
use App\Vacation\LeaveAccount;
use App\Vacation\LeaveAccountActivation;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use LogicException;

trait LeaveAccountWriterOperations
{
    public function changeLeaveAccount(AccountLifecycleAuthority $actor,array $input): void
    {
        if (!$this->vacationAdmission?->supportsVacationPlanning()) {
            throw new LogicException('Vacation planning requires its explicit runtime profile.');
        }
        $this->executeLocked(function () use ($actor,$input): array {
            $this->requireVacationWriterProfile();
            $this->assertLifecycleWebPrincipalLocked($actor);
            if ($actor->role !== 'admin') { throw new AuthorizationException; }
            $action = $input['action'] ?? null;
            $keys = match ($action) {
                'allowance' => ['action','user_id','year','kind','days','reason','command_id'],
                'activate' => ['action','effective_on','preview_hash'],
                default => throw new InvalidArgumentException('Ungültiger Urlaubskontovorgang.'),
            };
            if (count($input) !== count($keys) || array_diff($keys,array_keys($input)) !== []) {
                throw new InvalidArgumentException('Vollständige Formulardaten erforderlich.');
            }
            if ($action === 'allowance') {
                LeaveAccount::recordAllowance($this->pdo,$actor->id,$input);
            } else {
                if (!is_string($input['effective_on']) || !is_string($input['preview_hash'])
                    || !preg_match('/\A[0-9a-f]{64}\z/',$input['preview_hash'])) {
                    throw new InvalidArgumentException('Geprüfte Vorschau erforderlich.');
                }
                LeaveAccountActivation::activate($this->pdo,$actor->id,$input['effective_on'],$input['preview_hash']);
            }
            return ['success'=>true];
        },lifecycleReady:true);
    }
}
