<?php

namespace App\Http;

use App\Accounts\LocalWebRecoveryEligibility;
use App\Http\Controllers\LocalWebAdminPauseSettingsController;
use App\Http\Controllers\LocalWebAttendanceController;
use App\Http\Controllers\LocalWebCorrectionsController;
use App\Http\Controllers\LocalWebCsvExportController;
use App\Http\Controllers\LocalWebStoredValuesExportController;
use App\Http\Controllers\LocalWebDatabaseSnapshotController;
use App\Http\Controllers\LocalWebDashboardController;
use App\Http\Controllers\LocalWebContractTimePreviewController;
use App\Http\Controllers\LocalWebContractAccountController;
use App\Http\Controllers\LocalWebHomeController;
use App\Http\Controllers\LocalWebLatestRecordController;
use App\Http\Controllers\LocalWebLegacyMutationDeniedController;
use App\Http\Controllers\LocalWebHistoryController;
use App\Http\Controllers\LocalWebSessionController;
use App\Http\Controllers\LocalWebRegistrationController;
use App\Http\Controllers\LocalWebFirstAdminSetupController;
use App\Http\Controllers\LocalWebSettingsController;
use App\Http\Controllers\LocalWebSupervisorController;
use App\Http\Controllers\LocalWebTerminalDevicesController;
use App\Http\Controllers\LocalWebWorkModelsController;
use App\Http\Controllers\LocalWebVacationController;
use App\Http\Controllers\LocalWebReviewDelegationController;
use App\Vacation\VacationWeb;
use App\Http\Middleware\LegacyFormCsrf;
use App\Http\Middleware\LdapSyncThrottle;
use App\LegacyDatabase\AttendanceWriter;
use App\Http\Middleware\RefreshLocalAccount;
use App\LegacyDatabase\RuntimeDatabase;
use App\Providers\SharedLoginBudgetServiceProvider;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cache\FileStore;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/** Explicit opt-in registrar. Never called by bootstrap/providers/default routes. */
final class LocalWebRoutes
{
    public static function register(Application $app, bool $includeHistory = false, bool $includeSupervisor = false, bool $includeDashboard = false, bool $includeCsv = false, bool $includeSettings = false, bool $includeAdminPauseSettings = false, bool $includeTerminalDevices = false, bool $includeDatabaseSnapshot = false, bool $includeRegistration = false, bool $includeSetup = false, bool $includeLdapSync = false, bool $useSharedLoginBudget = false, bool $includeTerminalSites = false, bool $includeTerminalCredentialRevocations = false, bool $includeCorrectionWithdrawals = false, bool $includeTerminalDeviceRevocations = false, bool $includeLdapSessionRevocations = false, bool $includeTerminalModuleSettings = false, bool $includeTerminalDevicePairings = false, bool $includeTerminalCredentialCreation = false): void
    {
        $vacationEnabled=$app->bound(RuntimeDatabase::class) && $app->make(RuntimeDatabase::class)->isVacationWorkflowV7();
        $planningEnabled = $vacationEnabled && $app->make(RuntimeDatabase::class)->supportsVacationPlanning();
        $contractEnabled = $planningEnabled && $app->make(RuntimeDatabase::class)->supportsContractAccount();
        if ($vacationEnabled) {
            if (!$app->bound(AttendanceWriter::class)) { throw new LogicException('Vacation routes require their admitted writer.'); }
            $app->scoped(VacationWeb::class,fn($app)=>new VacationWeb($app->make('auth'),$app->make('db'),
                $app->make(RuntimeDatabase::class),$app->make(\App\Auth\AccountLifecycleWebIdentity::class),
                fn():AttendanceWriter=>$app->make(AttendanceWriter::class)));
        }
        if ($app->bound(RuntimeDatabase::class)
            && ($runtime = $app->make(RuntimeDatabase::class))->hasGenerationBoundAccountAuthority()) {
            // Exact physical Runtime admission and retained local recovery,
            // not an alternate opener or profile alias. V4 receives no extra read.
            LocalWebRecoveryEligibility::requireReadSnapshot(
                $runtime->readConnection($app->make('config')->get('database.connections.chrono', []), 'chrono'),
                $includeSetup,
            );
        }
        if ($useSharedLoginBudget !== SharedLoginBudgetServiceProvider::selected($app)) {
            throw new LogicException('Login route and shared budget selection must agree.');
        }
        if ($includeTerminalCredentialCreation && (!$includeTerminalDevices || !$includeTerminalDevicePairings
            || $app->make('config')->get('app.debug') !== false || !$app->bound(AttendanceWriter::class))) {
            throw new LogicException('Terminal credential creation requires its authenticated page, non-debug mode and admitted writer.');
        }
        if ($includeTerminalSites && ! $includeTerminalDevices) {
            throw new LogicException('Terminal site creation requires its existing device page.');
        }
        if ($includeTerminalCredentialRevocations && (! $includeTerminalDevices
            || $app->make('config')->get('app.debug') !== false || ! $app->bound(AttendanceWriter::class))) {
            throw new LogicException('Terminal credential revocation requires its existing page, non-debug mode and an admitted writer.');
        }
        if ($includeTerminalDeviceRevocations && (! $includeTerminalDevices
            || $app->make('config')->get('app.debug') !== false || ! $app->bound(AttendanceWriter::class))) {
            throw new LogicException('Terminal device revocation requires its existing page, non-debug mode and an admitted writer.');
        }
        if ($includeTerminalModuleSettings && (! $includeTerminalDevices
            || $app->make('config')->get('app.debug') !== false || ! $app->bound(AttendanceWriter::class))) {
            throw new LogicException('Terminal module settings require their existing page, non-debug mode and an admitted writer.');
        }
        if ($includeTerminalDevicePairings && (! $includeTerminalDevices
            || $app->make('config')->get('app.debug') !== false || ! $app->bound(AttendanceWriter::class))) {
            throw new LogicException('Terminal device enrollment requires its existing page, non-debug mode and an admitted writer.');
        }
        if ($includeCorrectionWithdrawals && ($app->make('config')->get('app.debug') !== false
            || ! $app->bound(RuntimeDatabase::class)
            || (! $app->make(RuntimeDatabase::class)->isIntakePolicyV4()
                && ! $app->make(RuntimeDatabase::class)->hasGenerationBoundAccountAuthority())
            || ! $app->bound(AttendanceWriter::class))) {
            throw new LogicException('Correction withdrawal requires explicit non-debug writable V4 or V5 composition.');
        }
        if ($includeLdapSessionRevocations && (! $includeAdminPauseSettings
            || $app->make('config')->get('app.debug') !== false
            || ! $app->bound(RuntimeDatabase::class)
            || (! $app->make(RuntimeDatabase::class)->isIntakePolicyV4()
                && ! $app->make(RuntimeDatabase::class)->hasGenerationBoundAccountAuthority())
            || ! $app->bound(AttendanceWriter::class)
            || $app->bound(\App\Chrono\LocalWebLdapSessionRevocations::class))) {
            throw new LogicException('LDAP session revocation requires its explicit non-debug writable V4 or V5 Admin composition.');
        }
        $app->make('config')->set('chrono_ldap_sessions.http_enabled', $includeLdapSessionRevocations);
        if ($includeLdapSessionRevocations) {
            // Pure/lazy factory. No directory, account, writer or key file at registration.
            $app->scoped(\App\Chrono\LocalWebLdapSessionRevocations::class,
                fn ($app) => new \App\Chrono\LegacyLocalWebLdapSessionRevocations(
                    $app->make('auth'), $app->make('db'), $app->make(\Illuminate\Contracts\Encryption\Encrypter::class),
                    fn (): AttendanceWriter => $app->make(AttendanceWriter::class),
                    $app->make(\App\Auth\AccountLifecycleWebIdentity::class),
                ));
        }
        $app->make('config')->set('chrono_corrections.withdrawals_enabled', $includeCorrectionWithdrawals);
        // A server route capability, never inferred from display flags or input.
        $app->make('config')->set('chrono_terminal_admin.credential_revocations_enabled', $includeTerminalCredentialRevocations);
        $app->make('config')->set('chrono_terminal_admin.site_creation_enabled', $includeTerminalSites);
        $app->make('config')->set('chrono_terminal_admin.device_revocations_enabled', $includeTerminalDeviceRevocations);
        $app->make('config')->set('chrono_terminal_admin.module_settings_enabled', $includeTerminalModuleSettings);
        $app->make('config')->set('chrono_terminal_admin.device_pairings_enabled', $includeTerminalDevicePairings);
        $app->make('config')->set('chrono_terminal_admin.credential_creation_enabled', $includeTerminalCredentialCreation);
        // No opt-in page may be registered against missing or replaced chart bytes.
        if ($includeSupervisor) {
            PublicAssets::requireSupervisor(dirname(__DIR__, 2).'/public');
        }
        if ($includeDashboard) {
            PublicAssets::requireDashboard(dirname(__DIR__, 2).'/public');
        }
        if ($includeDatabaseSnapshot && ! $app->bound(RuntimeDatabase::class)) {
            throw new LogicException('Database snapshots require a separately admitted runtime source.');
        }
        if ($includeRegistration && $app->make('config')->get('chrono_registration.enabled', false) !== true) {
            throw new LogicException('Registration requires an explicit trusted profile.');
        }
        if ($includeSetup) {
            $app->make(\App\Auth\FirstAdminSetup::class)->assertConfigured();
            if (! $app->bound(\App\LegacyDatabase\AttendanceWriter::class)) {
                throw new LogicException('First-admin setup requires an explicitly admitted writer.');
            }
        }
        if ($includeLdapSync && (! $includeAdminPauseSettings
            || $app->make('config')->get('app.debug') !== false
            || ! $app->bound(RuntimeDatabase::class)
            || (! $app->make(RuntimeDatabase::class)->isIntakePolicyV4()
                && ! $app->make(RuntimeDatabase::class)->hasGenerationBoundAccountAuthority())
            || ! $app->bound(AttendanceWriter::class)
            || ! $app->make(CacheFactory::class)->store('file')->getStore() instanceof FileStore)) {
            throw new LogicException('LDAP HTTP sync requires explicit writable V4 or V5, non-debug Admin composition and persistent file cache.');
        }
        $app->make('config')->set('chrono_ldap_sync.http_enabled', $includeLdapSync);
        self::requireSessionBlocking($app);
        $router = $app->make(Router::class);
        // Keep Laravel's middleware sorter from moving identity ahead of CSRF.
        $kernel = $app->make(Kernel::class);
        $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, LegacyFormCsrf::class);
        $kernel->addToMiddlewarePriorityBefore(AuthenticatesRequests::class, RefreshLocalAccount::class);

        // Native attendance/correction/model fields were never globally trimmed/coerced.
        // " 1 " must not become either a confirmation or a cancellation flag.
        $nativeFormPath = fn (Request $request): bool => in_array($request->path(), ['/', 'index.php', 'attendance.php', 'adjustments.php', 'get_time_records.php', 'save.php', 'vacation.php', 'work_models.php', 'get_latest_record.php', 'delete.php', 'import.php'], true)
            || ($includeDashboard && $request->path() === 'contract_time_preview.php')
            || ($contractEnabled && $request->path() === 'contract_account.php')
            || ($planningEnabled && in_array($request->path(), ['vacation_delegations.php', 'coverage.php'], true))
            || ($includeSettings && $request->path() === 'settings.php')
            || ($includeAdminPauseSettings && $request->path() === 'admin.php')
            || ($includeRegistration && $request->path() === 'register.php')
            || ($includeSetup && $request->path() === 'setup.php')
            || (($includeTerminalSites || $includeTerminalCredentialRevocations || $includeTerminalDeviceRevocations || $includeTerminalModuleSettings || $includeTerminalDevicePairings) && $request->path() === 'terminals.php');
        TrimStrings::skipWhen($nativeFormPath);
        ConvertEmptyStringsToNull::skipWhen($nativeFormPath);

        $app->make(ExceptionHandler::class)->renderable(function (AuthenticationException $error, Request $request) use ($contractEnabled, $planningEnabled, $includeHistory, $includeSupervisor, $includeDashboard, $includeCsv, $includeSettings, $includeAdminPauseSettings, $includeTerminalDevices, $includeDatabaseSnapshot, $includeTerminalSites, $includeTerminalCredentialRevocations, $includeTerminalDeviceRevocations, $includeTerminalModuleSettings, $includeTerminalDevicePairings) {
            if ($request->path() === 'get_latest_record.php') {
                // Explicit unauthorized transport, not the native accidental200.
                return new Response('Nicht angemeldet.', 401,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
            }
            // Native compatibility denials are text endpoints, not login pages.
            // Preserve distinct anonymous delete401 and import403 contracts.
            if (in_array($request->path(), ['delete.php', 'import.php'], true)) {
                return new Response($request->path() === 'delete.php' ? 'Nicht angemeldet.' : 'Administrator access required.',
                    $request->path() === 'delete.php' ? 401 : 403,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
            }
            if ($includeCsv && $request->path() === 'export_stored_values.php') {
                return new Response('Please sign in again.',401,['Content-Type'=>'text/plain; charset=UTF-8','Cache-Control'=>'no-store','X-Content-Type-Options'=>'nosniff']);
            }
            if ($includeDatabaseSnapshot && $request->path() === 'download.php') {
                return new Response('Please sign in again.', 401,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
            }
            if ($includeAdminPauseSettings && $request->path() === 'get_user.php') {
                return new Response('Please sign in again.', 401,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
            }
            if (($includeSettings && $request->path() === 'settings.php')
                || ($includeDashboard && $request->path() === 'contract_time_preview.php')
                || ($contractEnabled && $request->path() === 'contract_account.php')
                || ($planningEnabled && in_array($request->path(), ['vacation_delegations.php', 'coverage.php'], true))
                || ($includeAdminPauseSettings && $request->path() === 'admin.php')) {
                return $request->isMethod('POST')
                    ? new Response('Please sign in again.', 401, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store'])
                    : new RedirectResponse('login.php');
            }

            if (($includeTerminalSites || $includeTerminalCredentialRevocations || $includeTerminalDeviceRevocations || $includeTerminalModuleSettings || $includeTerminalDevicePairings) && $request->path() === 'terminals.php' && $request->isMethod('POST')) {
                return new Response('Please sign in again.', 401,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
            }

            // These opt-in reports are full pages, never status/form transports.
            if (($includeHistory && $request->path() === 'history.php')
                || ($includeSupervisor && $request->path() === 'supervisor.php')
                || ($includeDashboard && $request->path() === 'dashboard.php')
                || ($includeCsv && $request->path() === 'export_csv.php')
                || ($includeTerminalDevices && $request->path() === 'terminals.php')) {
                return new RedirectResponse('login.php');
            }

            if (in_array($request->path(), ['/', 'index.php', 'attendance.php', 'adjustments.php', 'get_time_records.php', 'save.php', 'work_models.php', 'logout.php'], true)) {
                if ($request->path() !== 'logout.php'
                    && ($request->path() === 'get_time_records.php' || $request->isMethod('POST') || $request->query('format') === 'status')) {
                    return new Response('Please sign in again.', 401, ['Content-Type' => 'text/plain; charset=UTF-8']);
                }

                return new RedirectResponse('login.php');
            }
        });

        // Stock web stack, with LegacyFormCsrf IN PLACE OF PreventRequestForgery.
        $router->group(['middleware' => [
            EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class,
            ShareErrorsFromSession::class, LegacyFormCsrf::class, SubstituteBindings::class,
        ]], function () use ($router, $vacationEnabled, $planningEnabled, $contractEnabled, $includeHistory, $includeSupervisor, $includeDashboard, $includeCsv, $includeSettings, $includeAdminPauseSettings, $includeTerminalDevices, $includeDatabaseSnapshot, $includeRegistration, $includeSetup, $includeLdapSync, $useSharedLoginBudget, $includeTerminalSites, $includeTerminalCredentialRevocations, $includeTerminalDeviceRevocations, $includeTerminalModuleSettings, $includeTerminalDevicePairings): void {
            $router->get('login.php', [LocalWebSessionController::class, 'create'])->name('login');
            $login = $router->post('login.php', [LocalWebSessionController::class, 'store']);
            if (! $useSharedLoginBudget) {
                $login->middleware('throttle:chrono-web-login');
            }
            if ($includeSetup) {
                $router->get('setup.php', [LocalWebFirstAdminSetupController::class, 'create'])->name('chrono.first-admin-setup');
                $router->post('setup.php', [LocalWebFirstAdminSetupController::class, 'store'])->middleware('throttle:chrono-web-setup');
            }
            if ($includeRegistration) {
                $router->get('register.php', [LocalWebRegistrationController::class, 'create']);
                $router->post('register.php', [LocalWebRegistrationController::class, 'store'])->middleware('throttle:chrono-web-register');
            }
            $router->group(['middleware' => [RefreshLocalAccount::class, 'auth:web', 'auth.session']], function () use ($router, $vacationEnabled, $planningEnabled, $contractEnabled, $includeHistory, $includeSupervisor, $includeDashboard, $includeCsv, $includeSettings, $includeAdminPauseSettings, $includeTerminalDevices, $includeDatabaseSnapshot, $includeLdapSync, $includeTerminalSites, $includeTerminalCredentialRevocations, $includeTerminalDeviceRevocations, $includeTerminalModuleSettings, $includeTerminalDevicePairings): void {
                foreach (['/', 'index.php', 'attendance.php'] as $path) {
                    $router->get($path, [LocalWebAttendanceController::class, 'page']);
                    $router->post($path, [LocalWebAttendanceController::class, 'transition']);
                }
                $router->get('adjustments.php', [LocalWebCorrectionsController::class, 'index']);
                $router->post('adjustments.php', [LocalWebCorrectionsController::class, 'store']);
                $router->get('get_time_records.php', [LocalWebHomeController::class, 'records']);
                // Native fragment has no method guard; unsafe methods retain CSRF.
                $router->match(array_values(array_unique([...Router::$verbs, 'TRACE', 'CONNECT'])),
                    'get_latest_record.php', [LocalWebLatestRecordController::class, 'latest']);
                $router->post('save.php', [LocalWebHomeController::class, 'absence']);
                if ($vacationEnabled) {
                    $router->get('vacation.php',[LocalWebVacationController::class,'index'])->name('chrono.vacation');
                    $router->post('vacation.php',[LocalWebVacationController::class,'store']);
                }
                if ($planningEnabled) {
                    $router->get('vacation_delegations.php', [LocalWebReviewDelegationController::class, 'index'])->name('chrono.vacation-delegations');
                    $router->post('vacation_delegations.php', [LocalWebReviewDelegationController::class, 'store']);
                    $router->get('coverage.php',[\App\Http\Controllers\LocalWebTeamCoverageController::class,'index'])->name('chrono.coverage');
                    $router->post('coverage.php',[\App\Http\Controllers\LocalWebTeamCoverageController::class,'update']);
                    $router->get('leave_account.php',[\App\Http\Controllers\LocalWebLeaveAccountController::class,'index'])->name('chrono.leave-account');
                    $router->post('leave_account.php',[\App\Http\Controllers\LocalWebLeaveAccountController::class,'store']);
                }
                // Native stubs have no method guard. Include standard TRACE/CONNECT
                // as well as router verbs; unsafe methods still require CSRF.
                $denialMethods = array_values(array_unique([...Router::$verbs, 'TRACE', 'CONNECT']));
                $router->match($denialMethods, 'delete.php', [LocalWebLegacyMutationDeniedController::class, 'delete']);
                $router->match($denialMethods, 'import.php', [LocalWebLegacyMutationDeniedController::class, 'import']);
                $router->get('work_models.php', [LocalWebWorkModelsController::class, 'index']);
                $router->post('work_models.php', [LocalWebWorkModelsController::class, 'store']);
                if ($includeHistory) {
                    $router->get('history.php', [LocalWebHistoryController::class, 'index']);
                }
                if ($includeSupervisor) {
                    $router->get('supervisor.php', [LocalWebSupervisorController::class, 'index']);
                }
                if ($includeDashboard) {
                    $router->get('dashboard.php', [LocalWebDashboardController::class, 'index']);
                    $router->match(['GET', 'POST'], 'contract_time_preview.php', LocalWebContractTimePreviewController::class)
                        ->name('chrono.contract-preview');
                }
                if ($contractEnabled) {
                    $router->get('contract_account.php', [LocalWebContractAccountController::class, 'index'])->name('chrono.contract-account');
                    $router->post('contract_account.php', [LocalWebContractAccountController::class, 'store']);
                }
                if ($includeCsv) {
                    $router->get('export_csv.php', [LocalWebCsvExportController::class, 'index'])->name('chrono.export-csv');
                    $router->get('export_stored_values.php', [LocalWebStoredValuesExportController::class, 'index'])->name('chrono.export-stored-values');
                }
                if ($includeSettings) {
                    $router->get('settings.php', [LocalWebSettingsController::class, 'index']);
                    $router->post('settings.php', [LocalWebSettingsController::class, 'store']);
                }
                if ($includeAdminPauseSettings) {
                    $router->get('admin.php', [LocalWebAdminPauseSettingsController::class, 'index']);
                    $adminPost = $router->post('admin.php', [LocalWebAdminPauseSettingsController::class, 'store']);
                    if ($includeLdapSync) { $adminPost->middleware(LdapSyncThrottle::class); }
                    $router->get('get_user.php', [LocalWebAdminPauseSettingsController::class, 'user']);
                }
                if ($includeTerminalDevices) {
                    $router->get('terminals.php', [LocalWebTerminalDevicesController::class, 'index']);
                }
                if ($includeTerminalSites || $includeTerminalCredentialRevocations || $includeTerminalDeviceRevocations || $includeTerminalModuleSettings || $includeTerminalDevicePairings) {
                    $router->post('terminals.php', [LocalWebTerminalDevicesController::class, 'store']);
                }
                if ($includeDatabaseSnapshot) {
                    $router->get('download.php', [LocalWebDatabaseSnapshotController::class, 'index'])->name('chrono.database-snapshot');
                }
                $router->post('logout.php', [LocalWebSessionController::class, 'destroy']);
            });
        });

        // This registrar can run AFTER the normal provider boot callbacks.
        // Rebuild Laravel's standard late-route indexes so auth.session can
        // resolve its named login redirect before our exception renderer runs.
        $router->getRoutes()->refreshNameLookups();
        $router->getRoutes()->refreshActionLookups();
    }

    /** Admit the whole opt-in stack, including reads, before registering any route. */
    private static function requireSessionBlocking(Application $app): void
    {
        $config = $app->make('config');
        $store = $config->get('session.block_store');
        if ($config->get('session.block') !== true || ! is_string($store) || $store === ''
            || $config->get('session.driver') === 'cookie'
            || $config->get('cache.stores.'.$store.'.driver') !== 'file') {
            throw new LogicException('The opt-in local web stack requires explicit persistent Laravel session blocking.');
        }
        $v5 = $app->bound(RuntimeDatabase::class) && $app->make(RuntimeDatabase::class)->hasGenerationBoundAccountAuthority();
        $lock = $config->get('session.block_lock_seconds');
        $wait = $config->get('session.block_wait_seconds');
        if (! is_int($lock) || ($v5 ? $lock !== 0 : $lock < 1) || ! is_int($wait) || $wait < 1) {
            throw new LogicException('The selected session lease and positive wait durations are required.');
        }
        $backend = $app->make(CacheFactory::class)->store($store)->getStore();
        if (! $backend instanceof FileStore || ! $backend instanceof LockProvider
            || ($v5 && get_class($backend) !== FileStore::class)) {
            // FileLock overrides acquire with atomic FileStore::add even for zero.
            // A generic CacheLock zero fallback does not provide this contract.
            throw new LogicException('A stock Laravel FileStore LockProvider is required for local web sessions.');
        }
    }
}
