<?php

namespace App\Console\Commands;

final class UpgradeContractAccount extends UpgradeVacationWorkflow
{
    protected $signature = 'chrono:contract-account-v9
        {--instance= : Existing private V8 cohort directory}
        {--backup= : Distinct byte-identical stopped V8 backup}
        {--offline : Confirm the instance and its consumers are stopped and drained}
        {--resume : Resume the recorded upgrade after inspecting the stopped instance}
        {--channel-metadata= : Private JSON with existing external API, terminal and LDAP sync metadata}';

    protected $description = 'Enable contractual account terms in a stopped V8 cohort.';

    protected function targetVersion(): int
    {
        return 9;
    }
}
