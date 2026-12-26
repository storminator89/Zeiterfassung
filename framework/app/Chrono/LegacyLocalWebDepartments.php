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

/** Current business Admin first; the fixed writer rechecks under its own lock. */
final class LegacyLocalWebDepartments implements LocalWebDepartments
{
    /** @param Closure(): AttendanceWriter $writer Trusted operation-scope resolver. */
    public function __construct(private readonly Factory $auth, private readonly Closure $writer,
        private readonly ?AccountLifecycleWebIdentity $lifecycle = null) {}

    public function apply(array $command): bool
    {
        [$actor, $provider] = WebWriteIdentity::forProfile($this->auth);
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Nur die Verwaltung darf Abteilungen ändern.');
        }

        $actions = [];
        foreach (self::COMMAND_FIELDS as $flag => $fields) {
            if (isset($command[$flag])) {
                $actions[] = $flag;
            }
        }
        if (count($actions) !== 1
            || array_diff(array_keys($command), self::COMMAND_FIELDS[$actions[0]]) !== []) {
            throw new InvalidArgumentException('Diese Verwaltungsaktion ist in der Laravel-Ansicht noch nicht verbunden.');
        }

        // Never resolve a writer for a nonadmin or an unsupported/mixed command.
        $context = $provider?->context($actor);
        $authority = $this->lifecycle?->capture($actor);
        $writer = OperationWriter::resolve($this->writer);
        $operation = match ($actions[0]) {
            'add_department' => 'create',
            'edit_department' => 'rename',
            'delete_department' => 'delete',
        };

        try {
            return $writer->department(
                (int) $actor->getKey(), $operation,
                $command['department_id'] ?? null, $command['department_name'] ?? null, $authority, $context,
            );
        } catch (\AttendanceError $error) {
            if ($authority !== null && $error->status === 401) { throw new AuthenticationException('Unauthenticated.', ['web']); }
            throw $error;
        }
    }
}
