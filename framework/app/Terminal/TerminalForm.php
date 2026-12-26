<?php

namespace App\Terminal;

/** Shared input rules at both the web and locked administration boundaries. */
final class TerminalForm
{
    /** A canonical positive decimal form field, never an array, cast, sign or overflow. */
    public static function identifier(mixed $value): ?int
    {
        if (! is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    /** Preserve native whitespace handling and the 100-byte storage limit. */
    public static function name(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $name = trim($value);

        return $name === '' || strlen($name) > 100 ? null : $name;
    }
}
