<?php

namespace App\Http\Controllers;

use App\Accounts\AccountLifecycleAuthority;
use App\Auth\AccountLifecycleWebIdentity;
use App\Auth\LegacyUser;
use App\Chrono\ChronoReads;
use App\LegacyDatabase\AttendanceWriter;
use App\LegacyDatabase\RuntimeDatabase;
use App\Vacation\TeamCoverage;
use App\Vacation\VacationCommand;
use App\View\ExistingUi\AttendancePage;
use App\View\ExistingUi\Copy;
use App\View\ExistingUi\Interactions;
use AttendanceError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class LocalWebTeamCoverageController extends Controller
{
    public function __construct(
        private Factory $auth,
        private AccountLifecycleWebIdentity $identity,
        private DatabaseManager $database,
        private RuntimeDatabase $runtime,
        private ChronoReads $reads,
        private Interactions $interactions,
    ) {}

    public function index(Request $request)
    {
        return $this->page($request);
    }

    public function update(Request $request)
    {
        [$actor, $authority] = $this->principal();
        if ($actor->role !== 'admin') { throw new AuthorizationException; }
        try {
            [$department, $date] = $this->selection($request);
            $input = array_diff_key($request->request->all(), array_flip(['_token','csrf_token']));
            $target = VacationCommand::positiveInteger($input['department_id'] ?? null);
            if ($department !== $target) { throw new InvalidArgumentException('Eingaben für das ausgewählte Team prüfen.'); }
            app(AttendanceWriter::class)->changeTeamCoverage($authority, $input);
            $request->session()->flash('chrono_coverage_saved', true);
            return redirect()->to('coverage.php?'.http_build_query(['team' => $target, 'date' => $date]), 303)
                ->header('Cache-Control', 'no-store');
        } catch (AuthenticationException|AuthorizationException $failure) { throw $failure; }
        catch (InvalidArgumentException|AttendanceError $failure) {
            return $this->page($request, $failure->getMessage(), $failure instanceof AttendanceError ? $failure->status : 400);
        } catch (Throwable) {
            return $this->page($request, 'Die Änderung ist nicht bestätigt. Bitte den gespeicherten Stand prüfen.', 503);
        }
    }

    private function page(Request $request, ?string $error = null, int $status = 200)
    {
        [$actor, $authority] = $this->principal();
        $language = $request->session()->get('lang', 'de');
        $language = is_string($language) && in_array($language, ['de','en','zh'], true) ? $language : 'de';
        $labels = require lang_path($language.'/team-coverage.php');
        $week = null;
        try {
            [$department, $date] = $this->selection($request);
            $connection = $this->database->connection('chrono');
            if (!$connection instanceof SQLiteConnection || $connection->transactionLevel() !== 0) { throw new LogicException; }
            $pdo = $connection->getPdo();
            if ($pdo->inTransaction()) { throw new LogicException; }
            $week = $connection->transaction(function () use ($connection, $pdo, $authority, $department, $date): array {
                if ($connection->getRawPdo() !== $pdo) { throw new LogicException; }
                return TeamCoverage::weekLocked($pdo, $authority, $department, $date);
            }, 1);
        } catch (InvalidArgumentException|AttendanceError $failure) {
            $error = $failure->getMessage();
            $status = $failure instanceof AttendanceError ? $failure->status : 400;
        } catch (Throwable) {
            $error = $labels['unavailable'];
            $status = 503;
        }
        return response()->view('chrono.team-coverage', [
            'page' => new AttendancePage(new Copy($language), (int) $actor->getKey(), $actor->username, $actor->role,
                $this->reads->attendanceStatus(), interactions: $this->interactions),
            'coverage' => $week, 'coverageLabels' => $labels, 'coverageError' => $error,
            'coverageSaved' => $request->session()->get('chrono_coverage_saved') === true && $status === 200 && $actor->role === 'admin',
        ], $status)->header('Cache-Control', 'no-store');
    }

    /** Exact selectors; no actor or user ID can be supplied by the form. */
    private function selection(Request $request): array
    {
        $query = $request->query();
        $team = $query['team'] ?? null;
        $date = $query['date'] ?? null;
        if ($date !== null) {
            if (!is_string($date) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date) !== 1
                || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                throw new InvalidArgumentException('Gültigen Kalendertag auswählen.');
            }
        }
        return [$team === null ? null : VacationCommand::positiveInteger($team), $date];
    }

    /** @return array{LegacyUser,AccountLifecycleAuthority} */
    private function principal(): array
    {
        if (!$this->runtime->supportsVacationPlanning()) { abort(404); }
        $actor = $this->auth->guard('web')->user();
        if (!$actor instanceof LegacyUser || ($authority = $this->identity->capture($actor)) === null) {
            throw new AuthenticationException;
        }
        return [$actor, $authority];
    }
}
