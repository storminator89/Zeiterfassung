<?php

namespace App\LegacyDatabase;

use Closure;

trait TimeRecordWriterOperations
{
    public function transition(int $user, string $source, string $eventId, string $action, bool $confirm = false, ?int $expectedRecord = null, bool $requireExpectedRecord = false, ?string $expectedWebSource = null, #[\SensitiveParameter] ?string $expectedWebVersion = null, ?array $startMetadata = null): array
    {
        return $this->executeLocked(
            function () use ($user, $source, $eventId, $action, $confirm, $expectedRecord, $requireExpectedRecord, $expectedWebSource, $expectedWebVersion, $startMetadata): array {
                $this->assertExpectedWebPrincipal($user, $expectedWebSource, $expectedWebVersion);

                return attendance_transition_locked($this->pdo, $user, $source, $eventId, $action, $confirm, $expectedRecord, null, $requireExpectedRecord, $startMetadata);
            },
            fn (Closure $transaction): mixed => $this->context->run($source.':user:'.$user, 'Stempelereignis '.$action.' / '.$eventId, $transaction),
        );
    }

    /** Trusted server identity/role only; never supplied by correction command data. */
    public function correction(int $user, string $role, array $command, ?string $expectedWebSource = null, #[\SensitiveParameter] ?string $expectedWebVersion = null): void
    {
        require_once dirname(__DIR__, 3).'/lib/corrections.php';

        $this->executeLocked(function () use ($user, $role, $command, $expectedWebSource, $expectedWebVersion): void {
            // New-profile correction privileges use the same-lock role, never a
            // pre-demotion admin role. Null/null retains the exact old path.
            $this->assertExpectedWebPrincipal($user, $expectedWebSource, $expectedWebVersion, $role);
            correction_apply_locked($this->pdo, $user, $role, $command,
                fn (string $reason, Closure $operation): mixed => $this->context->run('web:'.$user, $reason, $operation),
            );
        });
    }

    /** Fixed owner-only terminal transition; uses the existing single-attempt lifecycle. */
    public function withdrawCorrection(int $user, string $role, #[\SensitiveParameter] string $version, mixed $id, mixed $reason, string $expectedWebSource = 'local'): void
    {
        require_once dirname(__DIR__, 3).'/lib/correction_withdrawal.php';
        $this->executeLocked(function () use ($user, $role, $version, $id, $reason, $expectedWebSource): void {
            $this->assertExpectedWebPrincipal($user, $expectedWebSource, $version, $role);
            correction_withdraw_locked($this->pdo, $user, $role, $version, $id, $reason,
                fn (string $auditReason, Closure $operation): mixed => $this->context->run('web:'.$user, $auditReason, $operation), $expectedWebSource);
        });
    }

    /** Trusted own-user identity only; no caller-supplied audit actor/reason. */
    public function absence(int $user, string $start, string $end, string $kind, ?string $expectedWebSource = null, #[\SensitiveParameter] ?string $expectedWebVersion = null): array
    {
        require_once dirname(__DIR__, 3).'/lib/practice.php';

        // Match native date/type refusal before BEGIN. The core also validates
        // under lock through this same parser; no caller can bypass the rules.
        practice_absence_range($start, $end, $kind);

        return $this->executeLocked(function () use ($user, $start, $end, $kind, $expectedWebSource, $expectedWebVersion): array {
            $this->assertExpectedWebPrincipal($user, $expectedWebSource, $expectedWebVersion);

            return practice_absence_apply_locked(
                $this->pdo, $user, $start, $end, $kind,
                fn (string $reason, Closure $operation): mixed => $this->context->run('web:'.$user, $reason, $operation),
            );
        });
    }
}
