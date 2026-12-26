<?php

namespace App\Chrono;

use App\Auth\AccountLifecycleWebIdentity;
use App\Auth\WebWriteIdentity;
use App\LegacyDatabase\AttendanceWriter;
use App\LegacyDatabase\OperationWriter;
use Closure;
use Illuminate\Contracts\Auth\Factory;

/** Local guard boundary only; the shared core owns absence rules and SQL. */
final class LegacyLocalWebAbsences implements LocalWebAbsences
{
    /** @param Closure(): AttendanceWriter $writer Trusted operation-scope resolver. */
    public function __construct(private readonly Factory $auth, private readonly Closure $writer,
        private readonly ?AccountLifecycleWebIdentity $lifecycle = null) {}

    public function create(string $start, string $end, string $kind): array
    {
        // Mandatory before later HTTP use: #76 RefreshLocalAccount, auth:web,
        // auth.session and the existing web/session/CSRF middleware.
        [$actor, $provider] = WebWriteIdentity::forProfile($this->auth);
        $context = $provider?->context($actor);

        $authority = $this->lifecycle?->capture($actor);

        // Resolve no writer/path/configuration before authenticating the owner.
        $writer = OperationWriter::resolve($this->writer);

        if ($authority !== null) {
            return $writer->absenceWeb($authority, $start, $end, $kind);
        }

        if ($context !== null) {
            return $writer->absence((int) $actor->getKey(), $start, $end, $kind, $context[0], $context[1]);
        }
        return $writer->absence((int) $actor->getKey(), $start, $end, $kind);
    }
}
