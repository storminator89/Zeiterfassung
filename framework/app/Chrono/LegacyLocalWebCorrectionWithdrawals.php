<?php

namespace App\Chrono;

use App\Auth\AccountLifecycleWebIdentity;
use App\Auth\WebWriteIdentity;
use App\LegacyDatabase\AttendanceWriter;
use App\LegacyDatabase\OperationWriter;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use InvalidArgumentException;

/** Lazy fixed own-request operation; no credentials or requested actor are accepted. */
final class LegacyLocalWebCorrectionWithdrawals implements LocalWebCorrectionWithdrawals
{
    /** @param Closure(): AttendanceWriter $writer Trusted operation-scope resolver. */
    public function __construct(private readonly Factory $auth, private readonly Closure $writer,
        private readonly ?AccountLifecycleWebIdentity $lifecycle = null) {}

    public function withdraw(array $command): void
    {
        [$actor, $provider] = WebWriteIdentity::forProfile($this->auth, requirePassword: true);
        if (($command['action'] ?? null) !== 'withdraw'
            || array_diff(array_keys($command), self::COMMAND_FIELDS) !== []) {
            throw new InvalidArgumentException('Ungültige Rücknahmeaktion.');
        }
        $context = $provider?->context($actor);
        $user = (int) $actor->getKey();
        $role = $actor->role;
        $version = hash('sha256', $actor->getAuthPassword());
        $authority = $this->lifecycle?->capture($actor);
        $writer = OperationWriter::resolve($this->writer,
            'An admitted operation-scoped correction withdrawal writer is required.');
        try {
            if ($authority !== null) {
                $writer->withdrawCorrectionWeb($authority, $version, $command['id'] ?? null, $command['withdraw_reason'] ?? null);
            } else {
                $writer->withdrawCorrection($user, $role, $version, $command['id'] ?? null, $command['withdraw_reason'] ?? null, $context[0] ?? 'local');
            }
        } catch (\AttendanceError $error) {
            if ($error->status === 401) { throw new AuthenticationException('Unauthenticated.', ['web']); }
            throw $error;
        }
    }
}
