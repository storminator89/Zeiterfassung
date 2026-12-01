<?php

namespace App\Console\Commands;

final class UpgradeContractBalance extends UpgradeVacationWorkflow
{
    protected $signature = 'chrono:contract-balance-v10
        {--instance= : Existing private V9 cohort directory}
        {--backup= : Distinct byte-identical stopped V9 backup}
        {--offline : Confirm the instance and its consumers are stopped and drained}
        {--resume : Resume the recorded upgrade after inspecting the stopped instance}
        {--channel-metadata= : Private JSON with existing external API, terminal and LDAP sync metadata}';

    protected $description = 'Enable dated contract balance entries in a stopped V9 cohort.';

    protected function targetVersion(): int
    {
        return 10;
    }
}
