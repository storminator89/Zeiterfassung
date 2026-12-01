<?php

namespace App\Console\Commands;

/** Explicit offline handoff from the existing V7 cohort to V8. */
final class UpgradeVacationPlanning extends UpgradeVacationWorkflow
{
    protected $signature = 'chrono:vacation-planning-v8
        {--instance= : Existing canonical private V7 cohort directory}
        {--backup= : Distinct byte-identical stopped V7 database backup (original backup on resume)}
        {--offline : Confirm all Web/API/LDAP/Terminal/CLI consumers are stopped and drained}
        {--resume : Explicit forward resume of the exact private pending upgrade after inspection}
        {--channel-metadata= : Optional private canonical JSON of currently configured external API, terminal and LDAP sync metadata}';

    protected $description = 'Enable vacation planning in a stopped V7 cohort while preserving existing records and credential roots.';

    protected function enablesPlanning(): bool
    {
        return true;
    }
}
