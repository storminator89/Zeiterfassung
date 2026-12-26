<?php

namespace App\Chrono;

use App\Auth\AccountLifecycleWebIdentity;
use App\Auth\WebWriteIdentity;
use App\LegacyDatabase\AttendanceWriter;
use App\LegacyDatabase\OperationWriter;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use InvalidArgumentException;

/** Current local guard boundary; the fixed writer rechecks Admin under its lock. */
final class LegacyLocalWebHolidayRefill implements LocalWebHolidayRefill
{
    /** @param Closure(): AttendanceWriter $writer Trusted operation-scope resolver. */
    public function __construct(private readonly Factory $auth, private readonly Closure $writer,
        private readonly ?AccountLifecycleWebIdentity $lifecycle = null) {}

    public function apply(array $command): array
    {
        [$actor, $provider] = WebWriteIdentity::forProfile($this->auth);
        if ($actor->role !== 'admin' || $actor->auth_source !== 'local') {
            throw new AuthorizationException('Nur lokale Verwaltung darf Feiertage ergänzen.');
        }
        if (($command['refill_holidays'] ?? null) !== '1'
            || array_diff(array_keys($command), self::COMMAND_FIELDS) !== []) {
            throw new InvalidArgumentException('Diese Verwaltungsaktion ist in der Laravel-Ansicht noch nicht verbunden.');
        }

        require_once dirname(__DIR__, 3).'/lib/holiday_refill.php';
        \chrono_holiday_refill_stage($command['holiday_year'] ?? null, $command['confirm_bw_source'] ?? null, $command['holiday_json'] ?? null);

        // Never resolve a writer for nonadmins or an unsupported/mixed command.
        $context = $provider?->context($actor);
        $authority = $this->lifecycle?->capture($actor);
        $writer = OperationWriter::resolve($this->writer);
        try {
            return $writer->holidayRefill(
                (int) $actor->getKey(), $command['holiday_year'] ?? null, $command['confirm_bw_source'] ?? null,
                $command['holiday_json'] ?? null, $authority, $context,
            );
        } catch (\AttendanceError $error) {
            if ($authority !== null && $error->status === 401) { throw new AuthenticationException('Unauthenticated.', ['web']); }
            throw $error;
        }
    }
}
