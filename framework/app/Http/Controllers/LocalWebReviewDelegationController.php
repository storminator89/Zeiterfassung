<?php

namespace App\Http\Controllers;

use App\Accounts\AccountLifecycleAuthority;
use App\Auth\AccountLifecycleWebIdentity;
use App\Auth\LegacyUser;
use App\Chrono\ChronoReads;
use App\LegacyDatabase\AttendanceWriter;
use App\LegacyDatabase\RuntimeDatabase;
use App\Vacation\ReviewDelegation;
use App\View\ExistingUi\AttendancePage;
use App\View\ExistingUi\Copy;
use App\View\ExistingUi\Interactions;
use AttendanceError;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;
use Throwable;

/** Authenticated administration only. Writes use the admitted generation-bound vacation writer. */
final class LocalWebReviewDelegationController extends Controller
{
    public function __construct(
        private RuntimeDatabase $runtime,
        private Factory $auth,
        private AccountLifecycleWebIdentity $identity,
        private DatabaseManager $database,
        private ChronoReads $reads,
        private Interactions $interactions,
    ) {}

    public function index(Request $request)
    {
        return $this->page($request, ...$this->administrator());
    }

    public function store(Request $request, AttendanceWriter $writer)
    {
        [$user, $actor] = $this->administrator();
        try {
            $page = $this->pageNumber($request);
            $input = array_diff_key($request->request->all(), array_flip(['_token', 'csrf_token']));
            $writer->saveVacationReviewDelegation($actor, $input);
            return new RedirectResponse('vacation_delegations.php?page='.$page.'&saved=1', 303);
        } catch (AttendanceError $error) {
            if ($error->status === 401) { throw new AuthenticationException; }
            return $this->page($request, $user, $actor, $error->getMessage(), $error->status);
        } catch (InvalidArgumentException $error) {
            return $this->page($request, $user, $actor, $error->getMessage(), 400);
        } catch (Throwable) {
            return $this->page($request, $user, $actor, 'Die Änderung ist nicht bestätigt. Bitte prüfen Sie den aktuellen Stand.', 503);
        }
    }

    private function administrator(): array
    {
        if (!$this->runtime->supportsVacationPlanning() || !$this->identity->requiresGeneration()) {
            throw new LogicException('Delegation requires the admitted planning profile.');
        }
        $user = $this->auth->guard('web')->user();
        $authority = $user instanceof LegacyUser ? $this->identity->capture($user) : null;
        if ($authority === null) { throw new AuthenticationException; }
        if ($authority->role !== 'admin') { throw new AuthorizationException('Nur die Verwaltung darf Urlaubsvertretungen vergeben.'); }
        return [$user, $authority];
    }

    private function page(Request $request, LegacyUser $user, AccountLifecycleAuthority $actor, ?string $error = null, int $status = 200)
    {
        $number = 1;
        try { $number = $this->pageNumber($request); }
        catch (InvalidArgumentException $failure) { $error = $failure->getMessage(); $status = 400; }
        $snapshot = null;
        try {
            $connection = $this->database->connection('chrono');
            if (!$connection instanceof SQLiteConnection || $connection->transactionLevel() !== 0) { throw new LogicException; }
            $pdo = $connection->getPdo();
            if ($pdo->inTransaction()) { throw new LogicException; }
            $snapshot = $connection->transaction(function () use ($connection, $pdo, $actor, $number): array {
                if ($connection->getRawPdo() !== $pdo) { throw new LogicException; }
                return ReviewDelegation::administrationLocked($pdo, $actor, $number);
            }, 1);
        } catch (AttendanceError $failure) {
            if ($failure->status === 401) { throw new AuthenticationException; }
            if ($failure->status === 403) { throw new AuthorizationException; }
            throw $failure;
        } catch (Throwable) {
            $error = 'Urlaubsvertretungen konnten nicht geladen werden.';
            $status = 503;
        }
        $language = $request->session()->get('lang', 'de');
        $language = is_string($language) && in_array($language, ['de', 'en', 'zh'], true) ? $language : 'de';
        return response()->view('chrono.vacation-delegations', [
            'page' => new AttendancePage(new Copy($language), $actor->id, $user->username, $actor->role,
                $this->reads->attendanceStatus(), interactions: $this->interactions),
            'delegations' => $snapshot,
            'copy' => require dirname(__DIR__, 3).'/lang/'.$language.'/vacation_delegations.php',
            'delegationError' => $error,
        ], $status);
    }

    private function pageNumber(Request $request): int
    {
        $page = $request->query('page', '1');
        if (!is_string($page) || preg_match('/\A[1-9][0-9]{0,6}\z/D', $page) !== 1 || (int)$page > 1000000) {
            throw new InvalidArgumentException('Ungültige Seite.');
        }
        return (int)$page;
    }
}
