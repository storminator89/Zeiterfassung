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

/** Current own business Admin only, before writer resolution; fixed writer checks again. */
final class LegacyLocalWebCarryIn implements LocalWebCarryIn
{
    /** @param Closure(): AttendanceWriter $writer Trusted operation-scope resolver. */
    public function __construct(private readonly Factory $auth, private readonly Closure $writer,
        private readonly ?AccountLifecycleWebIdentity $lifecycle = null) {}

    public function replace(mixed $raw): string
    {
        [$actor, $provider] = WebWriteIdentity::forProfile($this->auth);
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Nur die Verwaltung darf den eigenen Überstunden-Übertrag ändern.');
        }
        require_once dirname(__DIR__, 3).'/lib/settings_carry_in.php';
        \settings_carry_in_value($raw);

        $context = $provider?->context($actor);
        $authority = $this->lifecycle?->capture($actor);
        $writer = OperationWriter::resolve($this->writer);

        try {
            return $writer->ownCarryIn((int) $actor->getKey(), $raw, $authority, $context);
        } catch (\AttendanceError $error) {
            if ($authority !== null && $error->status === 401) { throw new AuthenticationException('Unauthenticated.', ['web']); }
            throw $error;
        }
    }
}
