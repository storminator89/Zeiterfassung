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

/** Current local Admin only; the fixed site writer rechecks under its lock. */
final class LegacyLocalWebTerminalSites implements LocalWebTerminalSites
{
    /** @param Closure(): AttendanceWriter $writer Trusted operation-scope resolver. */
    public function __construct(private readonly Factory $auth, private readonly Closure $writer,
        private readonly ?AccountLifecycleWebIdentity $lifecycle = null) {}

    public function create(array $command): void
    {
        $actor = WebWriteIdentity::local($this->auth);
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Nur die Verwaltung darf Terminal-Standorte anlegen.');
        }
        if (($command['action'] ?? null) !== 'site'
            || array_diff(array_keys($command), self::COMMAND_FIELDS) !== []) {
            throw new InvalidArgumentException('Diese Terminalaktion ist in der Laravel-Ansicht nicht verbunden.');
        }
        $authority = $this->lifecycle?->capture($actor);
        $writer = OperationWriter::resolve($this->writer,
            'An admitted operation-scoped terminal site writer is required.');

        try {
            $writer->createTerminalSite((int) $actor->getKey(), $command['name'] ?? null, $authority);
        } catch (\AttendanceError $error) {
            if ($authority !== null && $error->status === 401) { throw new AuthenticationException('Unauthenticated.', ['web']); }
            throw $error;
        }
    }
}
