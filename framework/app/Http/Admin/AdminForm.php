<?php

namespace App\Http\Admin;

use Illuminate\Auth\Access\AuthorizationException;
use SensitiveParameter;

/** Explicit legacy form actions. A post may select precisely one enabled operation. */
final class AdminForm
{
    /** @param array<string, list<string>> $supported */
    public static function action(#[SensitiveParameter] array $form, array $supported, bool $local): ?string
    {
        $selected = null;
        foreach ($supported as $flag => $fields) {
            if (!isset($form[$flag])) {
                continue;
            }
            if ($selected !== null || array_diff(array_keys($form), [...$fields, '_token', 'csrf_token']) !== []) {
                return null;
            }
            $selected = $flag;
        }

        // A directory administrator may maintain ordinary business settings.
        if ($selected !== null && !$local && !in_array($selected, [
            'update_pause_settings', 'add_department', 'edit_department', 'delete_department',
        ], true)) {
            throw new AuthorizationException('Diese Sicherheitsverwaltung erfordert lokale Administration.');
        }

        return $selected;
    }

    /** Retain the action flag when the domain command expects it. */
    public static function payload(#[SensitiveParameter] array $form, ?string $remove = null): array
    {
        unset($form['_token'], $form['csrf_token']);
        if ($remove !== null) {
            unset($form[$remove]);
        }

        return $form;
    }
}
