<?php

namespace App\Chrono\Reads;

use App\Auth\LegacyUser;
use PDO;

final readonly class TerminalQueries
{
    public function __construct(private AuthorizedSnapshot $snapshot) {}

    public function adminTerminalDevices(): array
    {
        return $this->snapshot->localAdmin('Nur die Verwaltung darf die Terminal-Geräteliste sehen.', static function (PDO $pdo, LegacyUser $actor): array {
            require_once dirname(__DIR__, 4).'/lib/terminal_status.php';
            // One server timestamp for the complete snapshot, never a request clock.
            $now = time();
            // Do not select t.*, generation, any pairing hash/code, credentials,
            // users, grants or key sources. Only nonsecret presence is projected.
            $rows = ReadRows::all($pdo, "SELECT t.id,t.name,t.enabled,t.last_seen,s.name AS site,
                CASE WHEN t.pairing_hash IS NULL OR t.pairing_hash IN ('','0') THEN 0 ELSE 1 END AS has_pending_pairing,
                t.pairing_expires AS pairing_expiry
                FROM terminals t JOIN terminal_sites s ON s.id=t.site_id ORDER BY t.id DESC", []);
            $devices = array_map(static function (array $row) use ($now): array {
                $contact = terminal_contact_status($row['last_seen'], $now);

                return [
                    'id' => (int) $row['id'], 'name' => $row['name'], 'site' => $row['site'],
                    // Native display metadata only, never an authorization grant.
                    'permission_label' => $row['enabled'] ? 'Freigegeben'
                        : ($row['has_pending_pairing'] && $row['pairing_expiry'] > $now ? 'Kopplung offen' : 'Gesperrt / abgelaufen'),
                    'contact_state' => $contact['state'], 'contact_label' => $contact['label'],
                    'last_seen_label' => $contact['last_seen'] === null ? '—' : attendance_local($contact['last_seen']),
                ];
            }, $rows);

            // Raw pairing presence/expiry and enabled/last_seen never leave this read boundary.
            return ['devices' => $devices, 'contact_max_age' => TERMINAL_CONTACT_MAX_AGE];
        });
    }

    public function adminTerminalPairingSites(): array
    {
        return $this->snapshot->localAdmin('Nur die lokale Verwaltung darf Terminal-Standorte auswählen.', static function (PDO $pdo, LegacyUser $actor): array {
            return ReadRows::all($pdo, 'SELECT id,name FROM terminal_sites ORDER BY name', []);
        });
    }

    public function adminTerminalModuleSettings(): array
    {
        return $this->snapshot->localAdmin('Nur die lokale Verwaltung darf den Terminal-Modulstatus sehen.', static function (PDO $pdo, LegacyUser $actor): array {
            // Match attendance_enabled() and the native checkbox. The boolean
            // reveals no environment value and never authorizes a later write.
            $serverEnabled = getenv('APP_TERMINAL_ENABLED') === '1';
            $row = ReadRows::all($pdo, 'SELECT enabled FROM terminal_settings WHERE id=1', [])[0] ?? [];

            return ['server_enabled' => $serverEnabled,
                'enabled' => $serverEnabled && (int) ($row['enabled'] ?? 0) === 1];
        });
    }

    public function adminTerminalUsers(): array
    {
        return $this->snapshot->localAdmin('Lokale Administration erforderlich.', static function (PDO $pdo, LegacyUser $actor): array {
            return ReadRows::all($pdo, 'SELECT id,username FROM users ORDER BY username', []);
        });
    }

    public function adminTerminalCredentials(): array
    {
        return $this->snapshot->localAdmin('Nur die Verwaltung darf Terminal-Zugänge sehen.', static function (PDO $pdo, LegacyUser $actor): array {
            // Exact native INNER JOINs and no added sort/cap. Never select a
            // PIN/card hash, user password/token, credential ID, grant or key.
            $rows = ReadRows::all($pdo, "SELECT c.employee_code,c.enabled,
                CASE WHEN c.card_hash IS NULL OR c.card_hash='' OR c.card_hash='0' THEN 0 ELSE 1 END AS has_card,
                u.username,s.name AS site
                FROM employee_credentials c JOIN users u ON u.id=c.user_id JOIN terminal_sites s ON s.id=c.site_id", []);

            return array_map(static fn (array $row): array => [
                'username' => (string) $row['username'], 'employee_code' => (string) $row['employee_code'],
                'site' => (string) $row['site'],
                'access_label' => $row['enabled'] ? ($row['has_card'] ? 'PIN + Karte' : 'PIN') : 'Gesperrt',
            ], $rows);
        });
    }

    public function adminTerminalCredentialRevocationTargets(): array
    {
        return $this->snapshot->localAdmin('Nur die lokale Verwaltung darf Terminal-Zugänge sperren.', static function (PDO $pdo, LegacyUser $actor): array {
            // Separate form projection: preserve the original four-field reader.
            // The target and its labels come from ONE fresh snapshot, never from
            // index-matching two independently changing lists. No raw secrets.
            $rows = ReadRows::all($pdo, "SELECT c.user_id,c.employee_code,c.enabled,
                CASE WHEN c.card_hash IS NULL OR c.card_hash='' OR c.card_hash='0' THEN 0 ELSE 1 END AS has_card,
                u.username,s.name AS site
                FROM employee_credentials c JOIN users u ON u.id=c.user_id JOIN terminal_sites s ON s.id=c.site_id", []);

            return array_map(static fn (array $row): array => [
                'user_id' => (int) $row['user_id'],
                'username' => (string) $row['username'], 'employee_code' => (string) $row['employee_code'],
                'site' => (string) $row['site'],
                'access_label' => $row['enabled'] ? ($row['has_card'] ? 'PIN + Karte' : 'PIN') : 'Gesperrt',
            ], $rows);
        });
    }
}
