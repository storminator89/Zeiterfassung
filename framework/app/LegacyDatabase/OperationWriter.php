<?php

namespace App\LegacyDatabase;

use Closure;
use LogicException;

/** Type-check a trusted per-operation factory, including adapters constructed outside the container. */
final class OperationWriter
{
    /** @param Closure(): AttendanceWriter $factory */
    public static function resolve(
        Closure $factory,
        string $failure = 'A trusted admitted operation-scoped attendance writer is required.',
    ): AttendanceWriter {
        $writer = $factory();
        if (! $writer instanceof AttendanceWriter) {
            throw new LogicException($failure);
        }

        return $writer;
    }
}
