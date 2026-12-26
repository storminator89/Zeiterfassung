<?php

namespace App\Chrono\Reads;

use App\Auth\LegacyUser;
use App\Chrono\AdminRuntimeObservationReads;
use App\Chrono\DepartmentIntegrityReads;
use App\Chrono\HolidayRefillPreviewReads;
use PDO;

final readonly class AdminQueries implements
    HolidayRefillPreviewReads,
    DepartmentIntegrityReads,
    AdminRuntimeObservationReads
{
    public function __construct(private AuthorizedSnapshot $snapshot) {}

    public function adminPauseSettings(): array
    {
        return $this->snapshot->admin('Nur die Verwaltung darf Pauseneinstellungen ändern.', static function (PDO $pdo, LegacyUser $actor): array {
            // Native current configuration only; no default insertion or user/LDAP/token data.
            return ReadRows::all($pdo, 'SELECT * FROM pause_settings ORDER BY hours_threshold ASC', []);
        });
    }

    public function adminDepartments(): array
    {
        return $this->snapshot->admin('Nur die Verwaltung darf Abteilungen ändern.', static function (PDO $pdo, LegacyUser $actor): array {
            // Native query/order: no user fields, LDAP data, sorting or list cap.
            return ReadRows::all($pdo, 'SELECT id, name FROM departments', []);
        });
    }

    public function adminUsersPage(string $search = '', int $page = 1): array
    {
        return $this->snapshot->localAdmin('Nur die Verwaltung darf Benutzer einsehen.', static function (PDO $pdo, LegacyUser $actor) use ($search, $page): array {
            // Native scope/LIKE/order/paging; explicitly select only current table fields.
            $perPage = 10;
            $searchParam = "%$search%";
            $offset = ($page - 1) * $perPage;
            $statement = $pdo->prepare('SELECT users.id, users.username, users.email, users.role,
                departments.name AS department_name, supervisors.username AS supervisor_name,
                users.regelarbeitszeit, users.ueberstunden,
                users.department_id AS reference_department_id, departments.id AS reference_department_match,
                users.supervisor_id AS reference_supervisor_id, supervisors.id AS reference_supervisor_match,
                EXISTS (SELECT 1 FROM audit_log WHERE audit_log.user_id = users.id) AS has_audit_history
                FROM users
                LEFT JOIN departments ON users.department_id = departments.id
                LEFT JOIN users AS supervisors ON users.supervisor_id = supervisors.id
                WHERE users.username LIKE :search OR users.email LIKE :search
                ORDER BY users.username LIMIT :offset, :perPage');
            $statement->bindValue(':search', $searchParam, PDO::PARAM_STR);
            $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
            $statement->bindValue(':perPage', $perPage, PDO::PARAM_INT);
            $statement->execute();
            $users = $statement->fetchAll(PDO::FETCH_ASSOC);
            $statement->closeCursor();
            // Same authorized row/JOIN only. Do not expose the extra lookup IDs.
            require_once dirname(__DIR__, 4).'/lib/admin_reference_status.php';
            $users = array_map(static function (array $user): array {
                $user['has_audit_history'] = (int) $user['has_audit_history'] === 1;
                $user['department_reference_status'] = \admin_reference_status(
                    $user['reference_department_id'], $user['reference_department_match']);
                $user['supervisor_reference_status'] = \admin_reference_status(
                    $user['reference_supervisor_id'], $user['reference_supervisor_match']);
                unset($user['reference_department_id'], $user['reference_department_match'],
                    $user['reference_supervisor_id'], $user['reference_supervisor_match']);

                return $user;
            }, $users);
            $total = (int) ReadRows::all($pdo,
                'SELECT COUNT(*) AS total FROM users WHERE username LIKE :search OR email LIKE :search',
                ['search' => $searchParam],
            )[0]['total'];

            return ['users' => $users, 'search' => $search, 'page' => $page,
                'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / $perPage)];
        });
    }

    public function adminUserDetail(mixed $identifier): array
    {
        return $this->snapshot->localAdmin('Nur die Verwaltung darf Benutzer einsehen.', static function (PDO $pdo, LegacyUser $actor) use ($identifier): array {
            if ($identifier === null) {
                throw new \InvalidArgumentException('Benutzer-ID nicht angegeben');
            }
            if (! is_scalar($identifier)) {
                throw new \InvalidArgumentException('Ungültige Benutzer-ID.');
            }

            // No SELECT *, model serialization, password, token or auth_source.
            // Identifier stays a bound scalar, preserving native SQLite lookup coercion.
            return ReadRows::all($pdo, 'SELECT users.id, CAST(users.id AS TEXT) AS id_string, users.username, users.email, users.role,
                users.department_id, CAST(users.department_id AS TEXT) AS department_id_string,
                users.supervisor_id, CAST(users.supervisor_id AS TEXT) AS supervisor_id_string, users.regelarbeitszeit, users.ueberstunden,
                departments.name AS department_name, supervisors.username AS supervisor_name
                FROM users
                LEFT JOIN departments ON users.department_id = departments.id
                LEFT JOIN users AS supervisors ON users.supervisor_id = supervisors.id
                WHERE users.id = ?', [$identifier])[0] ?? [];
        });
    }

    public function adminSupervisorOptions(): array
    {
        return $this->snapshot->localAdmin('Nur die Verwaltung darf Benutzer einsehen.', static function (PDO $pdo, LegacyUser $actor): array {
            // Independent of the search/page; only native select-option fields.
            return ReadRows::all($pdo, "SELECT id,username FROM users WHERE role IN ('supervisor', 'admin') ORDER BY username", []);
        });
    }

    public function adminRuntimeObservation(bool $includeTerminal): array
    {
        return $this->snapshot->localAdmin('Nur lokale Administration darf Betriebsbeobachtungen lesen.', static function (PDO $pdo, LegacyUser $actor) use ($includeTerminal): array {
            require_once dirname(__DIR__, 4).'/lib/runtime_observation.php';

            return \admin_runtime_observation_snapshot($pdo, time(), $includeTerminal);
        });
    }

    public function departmentIntegrity(mixed $after = null): array
    {
        return $this->snapshot->localAdmin('Nur lokale Administration darf Benutzerzuordnungen prüfen.', static function (PDO $pdo, LegacyUser $actor) use ($after): array {
            require_once dirname(__DIR__, 4).'/lib/department_integrity.php';

            return \department_integrity_snapshot($pdo, $after);
        });
    }

    /** Fresh local Admin and calendar data share the unchanged authorized web snapshot. */
    public function holidayRefillPreview(mixed $year, mixed $region, #[\SensitiveParameter] mixed $json): array
    {
        return $this->snapshot->localAdmin('Nur lokale Verwaltung darf Feiertage vorab prüfen.', static function (PDO $pdo, LegacyUser $actor) use ($year, $region, $json): array {
            require_once dirname(__DIR__, 4).'/lib/holiday_refill_preview.php';

            return \chrono_holiday_refill_preview_snapshot($pdo, $year, $region, $json);
        });
    }
}
