<?php

namespace App\Vacation;

use App\Chrono\ContractAccountSchema;
use App\Chrono\ContractBalanceSchema;

/** Fixed additive inventory for the separately admitted V8 profile. */
final class PlanningSchema
{
    public const PROFILE = 'vacation-planning-v8';
    public const VERSIONS = [1, 2, 3, 4, 5, 7, 8];

    public static function supportsVersions(array $versions): bool
    {
        return in_array($versions, [self::VERSIONS, ContractAccountSchema::VERSIONS, ContractBalanceSchema::VERSIONS], true);
    }

    public static function tables(): array
    {
        return [...LeaveAccountSchema::tables(), ...TeamCoverage::tables(), ...ReviewDelegation::tables()];
    }

    public static function createStatements(): array
    {
        return [...LeaveAccountSchema::createStatements(), ...TeamCoverage::createStatements(), ...ReviewDelegation::createStatements()];
    }
}
