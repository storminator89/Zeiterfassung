<?php

namespace App\LegacyDatabase;

use App\Accounts\AccountLifecycleAuthority;
use App\Vacation\ReviewDelegation;
use Closure;
use LogicException;

trait ReviewDelegationWriterOperations
{
    public function saveVacationReviewDelegation(AccountLifecycleAuthority $actor, array $input): array
    {
        if ($this->vacationAdmission === null || !$this->vacationAdmission->supportsVacationPlanning()) {
            throw new LogicException('Vacation delegation requires the complete planning profile.');
        }
        return $this->executeLocked(function () use ($actor, $input): array {
            $this->assertLifecycleWebPrincipalLocked($actor);
            $result = ReviewDelegation::applyLocked($this->pdo, $actor, $input);
            $this->requireVacationWriterProfile();
            return $result;
        }, fn (Closure $operation): mixed => $this->context->run('web:'.$actor->id, 'Urlaubsvertretung', $operation),
            lifecycleReady: true);
    }
}
