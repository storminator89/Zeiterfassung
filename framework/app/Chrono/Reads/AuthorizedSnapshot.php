<?php

namespace App\Chrono\Reads;

use App\Auth\AccountLifecycleWebIdentity;
use App\Auth\ExistingAccountUserProvider;
use App\Auth\LegacyUser;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\SQLiteConnection;
use LogicException;
use PDO;

/**
 * One admitted SQLite connection, one fresh actor and one transaction per read.
 * No connection, user or secret is resolved or retained during construction.
 */
final readonly class AuthorizedSnapshot
{
    public function __construct(
        private DatabaseManager $database,
        private Repository $config,
        private Factory $auth,
        private ?AccountLifecycleWebIdentity $lifecycle,
    ) {}

    public function web(Closure $read): array
    {
        return $this->run($read, requireKnownRole: true);
    }

    /** Token authentication permits only owner-scoped queries, including legacy roles. */
    public function api(Closure $read): array
    {
        return $this->run($read, requireKnownRole: false);
    }

    public function localAdmin(string $denied, Closure $read): array
    {
        return $this->web(static function (PDO $pdo, LegacyUser $actor) use ($denied, $read): array {
            if ($actor->role !== 'admin' || $actor->auth_source !== 'local') {
                throw new AuthorizationException($denied);
            }

            return $read($pdo, $actor);
        });
    }

    /** Business settings permit either supported account source. */
    public function admin(string $denied, Closure $read): array
    {
        return $this->web(static function (PDO $pdo, LegacyUser $actor) use ($denied, $read): array {
            if ($actor->role !== 'admin') {
                throw new AuthorizationException($denied);
            }

            return $read($pdo, $actor);
        });
    }

    public function team(string $denied, Closure $read): array
    {
        return $this->web(static function (PDO $pdo, LegacyUser $actor) use ($denied, $read): array {
            if (! in_array($actor->role, ['admin', 'supervisor'], true)) {
                throw new AuthorizationException($denied);
            }

            return $read($pdo, $actor);
        });
    }

    private function run(Closure $read, bool $requireKnownRole): array
    {
        // No implicit default, environment path, replica, URL, migration, or PDO
        // factory. `chrono` remains intentionally absent in shipped config.
        $configuration = $this->config->get('database.connections.chrono');
        if (! is_array($configuration)
            || ! in_array($configuration['driver'] ?? null, ['sqlite', 'chrono_fixture'], true)
            || isset($configuration['read']) || isset($configuration['write']) || isset($configuration['url'])
            || ($configuration['transaction_mode'] ?? 'DEFERRED') !== 'DEFERRED') {
            throw new LogicException('An explicitly admitted named chrono read connection is required.');
        }

        $guard = $this->auth->guard();
        $authenticated = $guard->user();
        if (! $authenticated instanceof LegacyUser || (int) $authenticated->getKey() < 1) {
            throw new AuthenticationException;
        }
        $provider = $guard instanceof SessionGuard ? $guard->getProvider() : null;
        $webContext = $provider instanceof ExistingAccountUserProvider ? $provider->context($authenticated) : null;
        $lifecycleAuthority = $this->lifecycle?->capture($authenticated);

        $connection = $this->database->connection('chrono');
        if (! $connection instanceof SQLiteConnection || $connection->transactionLevel() !== 0) {
            throw new LogicException('Reads require an idle named SQLite connection, not a writer transaction.');
        }
        $pdo = $connection->getPdo();
        if ($pdo->inTransaction()) {
            throw new LogicException('Reads cannot join a raw transaction.');
        }

        // Definitions only; never include config.php/functions.php or invoke any
        // migration, practice_connection(), raw writer or JSON output wrapper.
        require_once dirname(__DIR__, 4).'/lib/attendance.php';
        require_once dirname(__DIR__, 4).'/lib/practice.php';
        require_once dirname(__DIR__, 4).'/lib/reporting.php';
        require_once dirname(__DIR__, 4).'/lib/home_projection.php';

        return $connection->transaction(function () use ($connection, $pdo, $authenticated, $read, $requireKnownRole, $webContext, $lifecycleAuthority): array {
            if ($connection->getRawPdo() !== $pdo) {
                throw new LogicException('The read snapshot connection changed.');
            }
            // Only the guard supplies identity. Role/team are reloaded in this
            // same snapshot, never accepted from a request or cached session.
            $actor = ReadRows::account($pdo, (int) $authenticated->getKey(), $requireKnownRole);
            if ($lifecycleAuthority !== null) {
                // ACTOR only: retained history of inactive subjects stays visible
                // to an authorized active reader. Never attach secrets to a DTO.
                $current = att_one($pdo, 'SELECT id,role,auth_source,password,account_status,auth_generation FROM users WHERE id=?', [(int) $authenticated->getKey()]);
                if ($current === null || ! $lifecycleAuthority->matches($current)) {
                    throw new AuthenticationException('Unauthenticated.', ['web']);
                }
                unset($current);
            }
            if ($webContext !== null) {
                // ACTOR only, never period subjects/API. Private version data is
                // not attached to the actor model, DTO or returned projection.
                $version = att_one($pdo, 'SELECT password FROM users WHERE id=?', [(int) $authenticated->getKey()])['password'] ?? null;
                if ($actor->auth_source !== $webContext[0] || $actor->role !== $authenticated->role
                    || ! is_string($version) || ! $version
                    || ! hash_equals($webContext[1], hash('sha256', $version))) {
                    throw new AuthenticationException('Unauthenticated.', ['web']);
                }
            }
            $result = $read($pdo, $actor);
            if ($connection->getRawPdo() !== $pdo) {
                throw new LogicException('The read snapshot connection changed.');
            }

            return $result;
        }, 1);
    }
}
