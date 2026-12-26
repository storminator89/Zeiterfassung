<?php

namespace App\Providers;

use App\Auth\AccountLifecycleWebIdentity;
use App\LegacyDatabase\AttendanceWriter;
use Closure;
use Illuminate\Contracts\Container\Container;
use LogicException;

/** Register lazy operations without implicitly constructing a database or writer. */
final class OperationBindings
{
    /** @return Closure(): AttendanceWriter */
    public static function writer(
        Container $app,
        string $missing = 'No admitted operation-scoped attendance writer is configured.',
    ): Closure {
        return static function () use ($app, $missing): AttendanceWriter {
            // Admission is checked on every invocation, after the operation's
            // own authentication and validation. Never cache or autowire a writer.
            if (! $app->bound(AttendanceWriter::class)) {
                throw new LogicException($missing);
            }

            return $app->make(AttendanceWriter::class);
        };
    }

    /**
     * Only for web actions with the same guard, writer and lifecycle contract.
     *
     * @template T of object
     * @param class-string<T> $contract
     * @param class-string<T> $implementation
     */
    public static function web(
        Container $app,
        string $contract,
        string $implementation,
        string $operation = 'attendance',
    ): void {
        $app->scoped($contract, static fn (Container $app) => new $implementation(
            $app->make('auth'),
            self::writer($app, "No admitted operation-scoped {$operation} writer is configured."),
            $app->make(AccountLifecycleWebIdentity::class),
        ));
    }
}
