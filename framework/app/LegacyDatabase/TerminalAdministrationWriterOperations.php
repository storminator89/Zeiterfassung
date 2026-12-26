<?php

namespace App\LegacyDatabase;

use App\Accounts\AccountLifecycleAuthority;
use App\Terminal\TerminalForm;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;

trait TerminalAdministrationWriterOperations
{
    /** Existing site-create only; never module settings, pairing, keys or credentials. */
    public function createTerminalSite(int $user, mixed $name,
        ?AccountLifecycleAuthority $lifecycleAuthority = null): void
    {
        require_once dirname(__DIR__, 3).'/lib/terminal_configuration.php';
        $this->executeLocked(function () use ($user, $name, $lifecycleAuthority): void {
            $this->assertAdminOperationAuthorityLocked($user, $lifecycleAuthority);
            $actor = att_one($this->pdo, 'SELECT role,auth_source FROM users WHERE id=?', [$user]);
            if ($user < 1 || $actor === null || $actor['role'] !== 'admin' || $actor['auth_source'] !== 'local') {
                throw new AuthorizationException('Nur die Verwaltung darf Terminal-Standorte anlegen.');
            }
            $name = TerminalForm::name($name);
            if ($name === null) {
                throw new \AttendanceError('Standortnamen prüfen.', 400);
            }
            \terminal_create_site_locked($this->pdo, $name);
        }, fn (Closure $transaction): mixed => $this->context->run('web:'.$user, 'terminals.php', $transaction),
            lifecycleReady: $this->hasGenerationBoundAccountAuthority() && $lifecycleAuthority !== null);
    }

    public function saveTerminalCredential(int $admin, #[\SensitiveParameter] string $version,
        #[\SensitiveParameter] array $command, ?AccountLifecycleAuthority $authority = null): void
    {
        foreach (['user_id', 'site_id', 'employee_code', 'pin', 'card'] as $field) {
            if (!is_string($command[$field] ?? null)) throw new \InvalidArgumentException('Zugangsdaten prüfen.');
        }
        $user = filter_var($command['user_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $site = filter_var($command['site_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $code = trim($command['employee_code']); $card = trim($command['card']);
        if (!$user || !$site || !preg_match('/^[a-zA-Z0-9_-]{2,32}$/D', $code)
            || !preg_match('/^[0-9]{8}$/D', $command['pin']) || strlen($card)>128) {
            throw new \InvalidArgumentException('Person, Standort, Personalcode und achtstellige PIN prüfen.');
        }
        $pinHash = password_hash($command['pin'], PASSWORD_DEFAULT);
        $cardHash = $card === '' ? null : hash_hmac('sha256', strtoupper($card), app(\App\Terminal\AdmittedTerminalKeys::class)->cardSecret());
        unset($command, $card);
        $this->terminalAdmin($admin, $version, $authority, function () use ($user, $site, $code, $pinHash, $cardHash): void {
            attendance_require_enabled($this->pdo);
            if (!att_one($this->pdo, 'SELECT id FROM users WHERE id=?', [$user])
                || !att_one($this->pdo, 'SELECT id FROM terminal_sites WHERE id=?', [$site])) {
                throw new \AttendanceError('Person und Standort prüfen.', 400);
            }
            $statement=$this->pdo->prepare('INSERT INTO employee_credentials(user_id,site_id,employee_code,pin_hash,card_hash,enabled) VALUES(?,?,?,?,?,1) ON CONFLICT(user_id) DO UPDATE SET site_id=excluded.site_id,employee_code=excluded.employee_code,pin_hash=excluded.pin_hash,card_hash=excluded.card_hash,enabled=1');
            $statement->execute([$user,$site,$code,$pinHash,$cardHash]); $statement->closeCursor();
        });
    }

    /** Existing revoke_credential only; no secrets, device/module changes or grant rewrites. */
    public function revokeTerminalCredential(int $admin, #[\SensitiveParameter] string $expectedWebVersion,
        mixed $userId,
        ?AccountLifecycleAuthority $lifecycleAuthority = null): void
    {
        // A normal hidden form field is a canonical positive decimal ID. Refuse
        // arrays/coercions/overflow instead of native accidental casts to zero.
        $target = TerminalForm::identifier($userId);
        if ($target === null) {
            throw new \InvalidArgumentException('Ungültiger Terminal-Zugang.');
        }
        $this->terminalAdmin($admin, $expectedWebVersion, $lifecycleAuthority, function () use ($target): void {
            $statement = $this->pdo->prepare('UPDATE employee_credentials SET enabled=0 WHERE user_id=?');
            $statement->execute([$target]);
            $statement->closeCursor();
            // Exact native UPDATE, including zero-row/already-disabled behavior.
            // The existing terminal protocol checks enabled on identify/grant use.
            // No PIN/card value, user field, work row or grant is read or changed.
        });
    }

    /** Existing revoke_device only; no key reads, pairing creation or credential/module changes. */
    public function revokeTerminalDevice(int $admin, #[\SensitiveParameter] string $expectedWebVersion,
        mixed $deviceId,
        ?AccountLifecycleAuthority $lifecycleAuthority = null): void
    {
        $target = TerminalForm::identifier($deviceId);
        if ($target === null) {
            throw new \InvalidArgumentException('Ungültiges Terminal-Gerät.');
        }
        $this->terminalAdmin($admin, $expectedWebVersion, $lifecycleAuthority, function () use ($target): void {
            $statement = $this->pdo->prepare('UPDATE terminals SET enabled=0,generation=?,pairing_hash=NULL,pairing_expires=NULL WHERE id=?');
            $statement->execute([bin2hex(random_bytes(16)), $target]);
            $statement->closeCursor();
            // Exact native replacement generation, including repeated/zero-row
            // behavior. No existing generation, secret or pairing hash is read.
        });
    }

    /** Native module toggle only; server permission is re-read, never written. */
    public function saveTerminalModuleSettings(int $admin, #[\SensitiveParameter] string $expectedWebVersion,
        bool $enabled,
        ?AccountLifecycleAuthority $lifecycleAuthority = null): void
    {
        require_once dirname(__DIR__, 3).'/lib/terminal_configuration.php';
        $this->terminalAdmin($admin, $expectedWebVersion, $lifecycleAuthority, function () use ($enabled): void {
            // Exact native gates on this same IMMEDIATE-locked PDO. Do not trust
            // the displayed status or permit changing APP_TERMINAL_ENABLED here.
            if ($enabled && getenv('APP_TERMINAL_ENABLED') !== '1') {
                throw new \AttendanceError('Zuerst APP_TERMINAL_ENABLED=1 auf dem Server setzen.');
            }
            if (! $enabled && att_one($this->pdo, 'SELECT id FROM work_sessions WHERE ended_at IS NULL LIMIT 1')) {
                throw new \AttendanceError('Zuerst offene Arbeitszeiten beenden.');
            }
            if ($enabled && ! attendance_enabled($this->pdo)
                && att_one($this->pdo, 'SELECT id FROM zeiterfassung WHERE endzeit IS NULL LIMIT 1')) {
                throw new \AttendanceError('Zuerst vorhandene offene Arbeitszeiten im bisherigen System beenden.');
            }
            \terminal_save_module_settings_locked($this->pdo, $enabled);
        });
    }

    /** Native new-device enrollment only; no signing-key source or protocol response. */
    public function createTerminalDevicePairing(int $admin, #[\SensitiveParameter] string $expectedWebVersion,
        mixed $name, mixed $siteId,
        ?AccountLifecycleAuthority $lifecycleAuthority = null): \App\Chrono\TerminalDevicePairing
    {
        $name = TerminalForm::name($name);
        $site = TerminalForm::identifier($siteId);
        if ($name === null || $site === null) {
            throw new \InvalidArgumentException('Name und Standort prüfen.');
        }

        return $this->terminalAdmin($admin, $expectedWebVersion, $lifecycleAuthority, function () use ($name, $site): \App\Chrono\TerminalDevicePairing {
            attendance_require_enabled($this->pdo);
            if (att_one($this->pdo, 'SELECT id FROM terminal_sites WHERE id=?', [$site]) === null) {
                throw new \AttendanceError('Name und Standort prüfen.', 400);
            }
            // Match native entropy/hash/600-second validity. These are enrollment
            // code and invalidation generation, not installation/device signing keys.
            $code = bin2hex(random_bytes(24));
            $expires = time() + 600;
            $statement = $this->pdo->prepare('INSERT INTO terminals(site_id,name,generation,pairing_hash,pairing_expires) VALUES(?,?,?,?,?)');
            $statement->execute([$site, $name, bin2hex(random_bytes(16)), hash('sha256', $code), $expires]);
            $statement->closeCursor();

            return new \App\Chrono\TerminalDevicePairing((int) $this->pdo->lastInsertId(), $code, $expires);
        });
    }

    /** Check the credential version and role under the same lock as the mutation. */
    private function terminalAdmin(
        int $admin,
        #[\SensitiveParameter] string $version,
        ?AccountLifecycleAuthority $authority,
        #[\SensitiveParameter] Closure $mutation,
    ): mixed {
        return $this->executeLocked(function () use ($admin, $version, $authority, $mutation): mixed {
            $this->assertExpectedWebPrincipal($admin, 'local', $version, 'admin', $authority);

            return $mutation();
        }, fn (Closure $transaction): mixed => $this->context->run('web:'.$admin, 'terminals.php', $transaction),
            lifecycleReady: $this->hasGenerationBoundAccountAuthority() && $authority !== null);
    }
}
