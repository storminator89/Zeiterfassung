<?php

namespace App\LegacyDatabase;

use App\Accounts\AccountLifecycleAuthority;
use App\Vacation\TeamCoverage;
use LogicException;

/** Delegates a fixed settings command to the existing admitted IMMEDIATE writer. */
trait TeamCoverageWriterOperations
{
    public function changeTeamCoverage(AccountLifecycleAuthority $authority, array $input): void
    {
        if ($this->vacationAdmission?->supportsVacationPlanning() !== true) {
            throw new LogicException('Team coverage requires the explicit planning profile.');
        }
        $this->executeLocked(function () use ($authority, $input): void {
            $this->requireVacationWriterProfile();
            $this->assertLifecycleWebPrincipalLocked($authority);
            TeamCoverage::changeLocked($this->pdo, $authority, $input);
            $this->requireVacationWriterProfile();
        }, lifecycleReady: true);
    }
}
