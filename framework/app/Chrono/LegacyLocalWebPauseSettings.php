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
final class LegacyLocalWebPauseSettings implements LocalWebPauseSettings
{
    /** @param Closure(): AttendanceWriter $writer Trusted operation-scope resolver. */
    public function __construct(private readonly Factory $auth, private readonly Closure $writer,
        private readonly ?AccountLifecycleWebIdentity $lifecycle = null) {}

    public function apply(array $command): void
    {
        [$actor, $provider] = WebWriteIdentity::forProfile($this->auth);
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Nur die Verwaltung darf Pauseneinstellungen ändern.');
        }
        if (! isset($command['update_pause_settings'])
            || array_diff(array_keys($command), self::COMMAND_FIELDS) !== []) {
            throw new InvalidArgumentException('Diese Verwaltungsaktion ist in der Laravel-Ansicht noch nicht verbunden.');
        }

        // Never resolve a writer for nonadmins or an unsupported/mixed command.
        $context = $provider?->context($actor);
        $authority = $this->lifecycle?->capture($actor);
        $writer = OperationWriter::resolve($this->writer);
        try {
            $writer->pauseSettings(
                (int) $actor->getKey(), $command['hours_threshold'] ?? null, $command['minimum_pause'] ?? null, $authority, $context,
            );
        } catch (\AttendanceError $error) {
            if ($authority !== null && $error->status === 401) { throw new AuthenticationException('Unauthenticated.', ['web']); }
            throw $error;
        }
    }
}
