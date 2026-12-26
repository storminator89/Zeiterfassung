<?php

namespace App\Chrono;

use App\Auth\AccountLifecycleWebIdentity;
use App\Auth\WebWriteIdentity;
use App\LegacyDatabase\AttendanceWriter;
use App\LegacyDatabase\OperationWriter;
use Closure;
use Illuminate\Contracts\Auth\Factory;

/** Guard boundary only; the shared core owns correction permissions and SQL. */
final class LegacyLocalWebCorrections implements LocalWebCorrections
{
    /** @param Closure(): AttendanceWriter $writer Trusted operation-scope resolver. */
    public function __construct(private readonly Factory $auth, private readonly Closure $writer,
        private readonly ?AccountLifecycleWebIdentity $lifecycle = null) {}

    public function apply(array $command): void
    {
        // Mandatory before a later HTTP use: #76 RefreshLocalAccount,
        // auth:web and auth.session, plus the existing web/CSRF middleware.
        [$actor, $provider] = WebWriteIdentity::forProfile($this->auth);
        $context = $provider?->context($actor);

        $authority = $this->lifecycle?->capture($actor);

        $writer = OperationWriter::resolve($this->writer);

        if ($authority !== null) {
            $writer->correctionWeb($authority, $command);

            return;
        }

        // Only the current trusted guard supplies actor/role. Same assurance as
        // the refreshed native session; no new lock-time account/role rule.
        // Command user_id/role/source/audit fields are ignored by the core.
        if ($context !== null) {
            $writer->correction((int) $actor->getKey(), $actor->role, $command, $context[0], $context[1]);

            return;
        }
        $writer->correction((int) $actor->getKey(), $actor->role, $command);
    }
}
