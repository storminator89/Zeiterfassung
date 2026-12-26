<?php

namespace App\Http\Controllers;

use App\Accounts\IntakePolicyAccess;
use App\Auth\LocalSession;
use App\Chrono\ChronoReads;
use App\Chrono\LocalWebAccountLifecycle;
use App\Chrono\LocalWebAdminUserMutations;
use App\Chrono\LocalWebAdminUsers;
use App\Chrono\LocalWebApiManagement;
use App\Chrono\LocalWebDepartments;
use App\Chrono\LocalWebHolidayRefill;
use App\Chrono\LocalWebLdapSessionRevocations;
use App\Chrono\LocalWebLdapSync;
use App\Chrono\LocalWebPauseSettings;
use App\Http\Admin\AdminAccess;
use App\Http\Admin\AdminAccounts;
use App\Http\Admin\AdminDirectory;
use App\Http\Admin\AdminForm;
use App\Http\Admin\AdminHolidays;
use App\Http\Admin\AdminIntegrations;
use App\Http\Admin\AdminPage;
use App\View\ExistingUi\Interactions;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Throwable;

/** Stable admin.php and get_user.php endpoints. */
final class LocalWebAdminPauseSettingsController extends Controller
{
    private readonly AdminAccess $access;
    private readonly AdminPage $page;
    private readonly AdminHolidays $holidays;
    private readonly AdminAccounts $accounts;
    private readonly AdminDirectory $directory;
    private readonly AdminIntegrations $integrations;

    public function __construct(
        private ChronoReads $reads,
        private LocalWebPauseSettings $pauseSettings,
        private LocalWebDepartments $departments,
        LocalWebAdminUsers $adminUsers,
        Factory $auth,
        Interactions $interactions,
        ?IntakePolicyAccess $intake = null,
        ?LocalWebLdapSync $ldapSync = null,
        ?Repository $config = null,
        ?LocalWebAdminUserMutations $userMutations = null,
        ?LocalSession $sessions = null,
        ?LocalWebLdapSessionRevocations $ldapSessions = null,
        ?LocalWebAccountLifecycle $accountLifecycle = null,
        ?LocalWebApiManagement $apiManagement = null,
        ?LocalWebHolidayRefill $holidayRefill = null,
    ) {
        $this->access = new AdminAccess(
            $auth, $interactions, $intake, $ldapSync, $config, $userMutations,
            $sessions, $ldapSessions, $accountLifecycle, $apiManagement, $holidayRefill,
        );
        $this->page = new AdminPage($this->access, $reads);
        $this->holidays = new AdminHolidays($this->access, $this->page, $reads);
        $this->accounts = new AdminAccounts($this->access, $this->page, $adminUsers);
        $this->directory = new AdminDirectory($this->access, $this->page);
        $this->integrations = new AdminIntegrations($this->access, $this->page);
    }

    public function index(Request $request): Response
    {
        return $this->page->render($request);
    }

    /** Existing get_user.php GET, reduced to fields actually used by the original UI. */
    public function user(Request $request): JsonResponse|Response
    {
        $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
        try {
            $query = $request->query->all();
            $user = $this->reads->adminUserDetail($query['id'] ?? null);
            if ($user === []) {
                return new Response('Benutzer nicht gefunden', 404,
                    ['Content-Type' => 'text/plain; charset=UTF-8', ...$headers]);
            }

            return new JsonResponse($user, 200, $headers);
        } catch (AuthenticationException $error) {
            throw $error;
        } catch (AuthorizationException) {
            return new Response('Nicht autorisiert', 403,
                ['Content-Type' => 'text/plain; charset=UTF-8', ...$headers]);
        } catch (InvalidArgumentException $error) {
            return new Response($error->getMessage(), 400,
                ['Content-Type' => 'text/plain; charset=UTF-8', ...$headers]);
        } catch (Throwable) {
            return new Response('Datenbankfehler: Benutzerdetails nicht verfügbar.', 500,
                ['Content-Type' => 'text/plain; charset=UTF-8', ...$headers]);
        }
    }

    // Only the separately registered POST route can reach this mutation.

    public function store(#[\SensitiveParameter] Request $request): Response|RedirectResponse|JsonResponse
    {
        $actor = $this->access->adminActor();
        $form = $request->request->all();
        $action = AdminForm::action($form, $this->access->supported($this->reads), $actor->auth_source === 'local');

        return match ($action) {
            'update_pause_settings' => $this->updatePauses($request, $form),
            'add_department', 'edit_department', 'delete_department' => $this->department($request, $form, $action),
            'add_user' => $this->accounts->createUser($request, $form),
            'edit_user', 'delete_user' => $this->accounts->mutateUser($request, $form, $action),
            'change_account_lifecycle' => $this->accounts->changeAccountLifecycle($request, $form),
            'update_intake_policy' => $this->directory->intakePolicy($request, $form),
            'revoke_ldap_sessions' => $this->directory->revokeLdapSessions($request, $form),
            'sync_ldap' => $this->directory->synchronizeLdap($request, $form),
            'mcp_management' => $this->integrations->changeMcp($request, $form),
            'api_management' => $this->integrations->changeApi($request, $form),
            'load_holidays' => $this->holidays->loadAutomaticHolidays($request, $form),
            'import_holidays' => $this->holidays->importAutomaticHolidays($request, $form),
            'preview_holidays' => $this->holidays->previewHolidays($form),
            'refill_holidays' => $this->holidays->refillHolidays($request, $form),
            default => new Response('Diese Verwaltungsaktion ist in der Laravel-Ansicht noch nicht verbunden.', 400,
                ['Content-Type' => 'text/plain; charset=UTF-8']),
        };
    }

    private function updatePauses(Request $request, array $form): Response|RedirectResponse
    {
        try {
            $this->pauseSettings->apply(AdminForm::payload($form));

            // The native handler redirects after commit; no invented flash success.
            return new RedirectResponse('admin.php?section=rules#pause-settings');
        } catch (AuthenticationException|AuthorizationException $error) {
            throw $error;
        } catch (InvalidArgumentException $error) {
            return $this->page->render($request, $error->getMessage());
        } catch (Throwable) {
            return $this->page->render($request,
                'Pauseneinstellungen konnten nicht gespeichert werden. Bitte neu laden und den gespeicherten Stand prüfen.');
        }
    }

    private function department(Request $request, array $form, string $action): Response|RedirectResponse
    {
        try {
            if (! $this->departments->apply(AdminForm::payload($form))) {
                return $this->page->render($request, errorKey: 'ERROR_ALL_FIELDS_REQUIRED');
            }

            return new RedirectResponse('admin.php?section=departments#department-management');
        } catch (AuthenticationException|AuthorizationException $error) {
            throw $error;
        } catch (InvalidArgumentException|DomainException $error) {
            return $this->page->render($request, $error->getMessage());
        } catch (Throwable) {
            // Exact existing translated error prefix, never PDO/path diagnostics.
            return $this->page->render($request, errorKey: match ($action) {
                'add_department' => 'DEPARTMENT_CREATED_ERROR',
                'edit_department' => 'DEPARTMENT_UPDATED_ERROR',
                'delete_department' => 'DEPARTMENT_DELETED_ERROR',
            });
        }
    }
}
