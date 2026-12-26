<?php

namespace App\Auth;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory;

/** Resolve only the web guard's identity. Each command still authorizes its own action. */
final class WebWriteIdentity
{
    /**
     * The existing-account provider checks its own source/version after input
     * validation. In every other profile only local accounts are eligible.
     *
     * @return array{LegacyUser, ?ExistingAccountUserProvider}
     */
    public static function forProfile(Factory $auth, bool $requirePassword = false): array
    {
        $guard = $auth->guard('web');
        $actor = $guard->user();
        $provider = $guard instanceof SessionGuard ? $guard->getProvider() : null;
        $existing = $provider instanceof ExistingAccountUserProvider ? $provider : null;
        if (! $actor instanceof LegacyUser || (int) $actor->getKey() < 1
            || ($existing === null && $actor->auth_source !== 'local')
            || ! self::knownRole($actor)) {
            throw new AuthenticationException('Unauthenticated.', ['web']);
        }
        if ($requirePassword) {
            self::requirePassword($actor);
        }

        return [$actor, $existing];
    }

    public static function local(Factory $auth): LegacyUser
    {
        $actor = self::localAccount($auth);
        if (! self::knownRole($actor)) {
            throw new AuthenticationException('Unauthenticated.', ['web']);
        }

        return $actor;
    }

    /** Password-bound operations check the required role separately, preserving 401 vs 403. */
    public static function localWithPassword(Factory $auth): LegacyUser
    {
        $actor = self::localAccount($auth);
        self::requirePassword($actor);

        return $actor;
    }

    private static function localAccount(Factory $auth): LegacyUser
    {
        $actor = $auth->guard('web')->user();
        if (! $actor instanceof LegacyUser || (int) $actor->getKey() < 1 || $actor->auth_source !== 'local') {
            throw new AuthenticationException('Unauthenticated.', ['web']);
        }

        return $actor;
    }

    private static function knownRole(#[\SensitiveParameter] LegacyUser $actor): bool
    {
        return in_array($actor->role, ['user', 'supervisor', 'admin'], true);
    }

    private static function requirePassword(#[\SensitiveParameter] LegacyUser $actor): void
    {
        if (! is_string($actor->getAuthPassword()) || $actor->getAuthPassword() === '') {
            throw new AuthenticationException('Unauthenticated.', ['web']);
        }
    }
}
