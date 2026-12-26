<?php

namespace App\Chrono;

use App\Auth\AccountLifecycleWebIdentity;
use App\Auth\WebWriteIdentity;
use App\LegacyDatabase\AttendanceWriter;
use App\LegacyDatabase\OperationWriter;
use Closure;
use Illuminate\Contracts\Auth\Factory;

/** Auth/source boundary only. All booking/transaction/replay rules stay in #75. */
final class LegacyLocalWebAttendance implements LocalWebAttendance
{
    /** @param Closure(): AttendanceWriter $writer Trusted operation-scope resolver. */
    public function __construct(private readonly Factory $auth, private readonly Closure $writer,
        private readonly ?AccountLifecycleWebIdentity $lifecycle = null) {}

    public function transition(string $eventId, string $action, bool $confirm = false, ?int $expectedRecord = null, ?array $startMetadata = null): array
    {
        // This guard must already have passed #76 RefreshLocalAccount,
        // auth:web and auth.session. No actor/source/role is accepted as input.
        [$actor, $provider] = WebWriteIdentity::forProfile($this->auth);
        $context = $provider?->context($actor);

        $authority = $this->lifecycle?->capture($actor);

        // Resolve only after authentication. The application never constructs a
        // PDO, opens a path, binds a default connection or adopts a file here.
        $writer = OperationWriter::resolve($this->writer);
        $identifier = (int) $actor->getKey();

        if ($authority !== null) {
            return $writer->transitionWeb($authority, $eventId, $action, $confirm, $expectedRecord, $startMetadata);
        }

        // EXACT existing web namespace. Do not rotate it across migration,
        // recompute payloads/responses, catch errors or replay automatically.
        if ($context !== null) {
            return $writer->transition($identifier, 'web:'.$identifier, $eventId, $action, $confirm, $expectedRecord, true, $context[0], $context[1], $startMetadata);
        }
        return $writer->transition($identifier, 'web:'.$identifier, $eventId, $action, $confirm, $expectedRecord, true, null, null, $startMetadata);
    }
}
