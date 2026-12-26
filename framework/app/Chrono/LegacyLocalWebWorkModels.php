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

/** Local guard/admin boundary only; the native core owns model validation/SQL. */
final class LegacyLocalWebWorkModels implements LocalWebWorkModels
{
    /** @param Closure(): AttendanceWriter $writer Trusted operation-scope resolver. */
    public function __construct(private readonly Factory $auth, private readonly Closure $writer,
        private readonly ?AccountLifecycleWebIdentity $lifecycle = null) {}

    public function apply(array $command): void
    {
        // Mandatory before later HTTP use: #76 RefreshLocalAccount, auth:web,
        // auth.session and the existing web/session/CSRF middleware.
        [$actor, $provider] = WebWriteIdentity::forProfile($this->auth);
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Nur die Verwaltung darf Arbeitszeitmodelle festlegen.');
        }

        // No writer/path/configuration resolution before authentication/admin.
        $context = $provider?->context($actor);
        $authority = $this->lifecycle?->capture($actor);
        $writer = OperationWriter::resolve($this->writer);

        // user_id remains the existing target field, never the audit actor.
        try {
            $writer->workModel((int) $actor->getKey(), $actor->role, $command, $authority, $context);
        } catch (\AttendanceError $error) {
            if ($authority !== null && $error->status === 401) { throw new AuthenticationException('Unauthenticated.', ['web']); }
            throw $error;
        }
    }
}
