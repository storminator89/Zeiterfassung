<?php

namespace App\Http\Admin;

use App\Chrono\AdminRuntimeObservationReads;
use App\Chrono\ChronoReads;
use App\Chrono\HolidayRefillPreviewReads;
use App\Http\AdminCredentialDocument;
use App\View\ExistingUi\AdminPauseSettingsPage;
use App\View\ExistingUi\AttendancePage;
use App\View\ExistingUi\Copy;
use App\View\ExistingUi\RuntimeObservation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

final readonly class AdminPage
{
    public function __construct(private AdminAccess $access, private ChronoReads $reads) {}

    public function render(Request $request, ?string $error = null, ?string $errorKey = null, ?string $successKey = null, ?array $createUserDraft = null, ?array $holidayRefillDraft = null): Response
    {
        $actor = $this->access->adminActor();
        $localSecurityControls = $actor->auth_source === 'local';
        $v4 = $this->access->intake?->isV4() === true;
        $v5 = $this->access->intake?->hasGenerationBoundAccountAuthority() === true;
        if (($v4 || $v5) && $this->access->config?->get('app.debug') !== false) {
            return AdminResponse::privateText('Private non-debug Admin document composition is required.', 503);
        }
        $holidayRefillReceipt = HolidaySession::receipt($request, $actor);
        $apiManagement = null; $apiManagementUnavailable = false;
        if ($localSecurityControls && $this->access->apiManagement !== null) {
            $notice = $request->session()->pull('chrono_api_notice');
            $notice = in_array($notice, ['enabled','disabled','unchanged'], true) ? $notice : null;
            $apiLanguage = $request->session()->get('lang', 'de');
            $apiLanguage = is_string($apiLanguage) && in_array($apiLanguage, ['de','en','zh'], true) ? $apiLanguage : 'de';
            try { $apiManagement = $this->access->apiManagement->status($notice, $apiLanguage); }
            catch (AuthenticationException|AuthorizationException $error) { throw $error; }
            catch (Throwable) { $apiManagementUnavailable = true; }
        }
        $diagnostics = new AdminDiagnostics($this->reads);
        $integrity = $diagnostics->departments($request, $localSecurityControls);
        if ($integrity instanceof Response) {
            return $integrity;
        }
        [$departmentIntegrityRequested, $departmentIntegrity] = $integrity;
        $runtime = $diagnostics->runtime($request, $localSecurityControls);
        if ($runtime instanceof Response) {
            return $runtime;
        }
        [$runtimeObservationRequested, $runtimeObservationSnapshot] = $runtime;

        // Business readers reload current role/source/version/generation before
        // returning rows. Sensitive local readers are not called for LDAP Admins.
        $rules = $this->reads->adminPauseSettings();
        $departments = $this->reads->adminDepartments();
        $supervisors = []; $users = []; $intakePolicy = null;
        $ldapForm = null; $ldapOutcome = null; $ldapNotice = null;
        $ldapSessionConfirmations = []; $ldapSessionNotice = null;
        $lifecycleUsers = []; $lifecycleNotice = null;
        if ($localSecurityControls) {
            $supervisors = $this->reads->adminSupervisorOptions();
            $query = $request->query->all();
            $search = $query['search'] ?? '';
            $requestedPage = $query['page'] ?? 1;
            if (! is_string($search) || ! is_scalar($requestedPage)) {
                return new Response('Ungültige Benutzersuche oder Seite.', 400,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
            }
            // Native scalar cast, including zero/negative/out-of-range pages; no new clamping.
            $users = $this->reads->adminUsersPage($search, (int) $requestedPage);
            $forms = new AccountForms($this->access);
            $userIds = array_map(static fn (array $user): int => (int) $user['id'], $users['users']);
            [$intakePolicy, $ldapForm, $ldapOutcome, $ldapNotice] = $forms->intake($request, $actor);
            [$ldapSessionConfirmations, $ldapSessionNotice] = $forms->directorySessions($request, $actor, $userIds);
            [$lifecycleUsers, $lifecycleNotice] = $forms->lifecycle($request, $actor, $userIds);
        }
        $nonce = ($v4 || $v5 || $this->access->accountLifecycleEnabled()) ? AdminCredentialDocument::nonce() : null;
        require_once dirname(__DIR__, 4).'/lib/language.php';
        $language = \valid_language($request->query('lang', $request->session()->get('lang', 'de')));
        $request->session()->put('lang', $language);
        $copy = new Copy($language);

        $runtimeObservation = null;
        if ($localSecurityControls && ($runtimeObservationRequested || $this->reads instanceof AdminRuntimeObservationReads)) {
            try { $runtimeObservation = new RuntimeObservation($runtimeObservationSnapshot, $language, $runtimeObservationRequested); }
            catch (Throwable) { $runtimeObservation = new RuntimeObservation(null, $language, $runtimeObservationRequested); }
        }

        $response = response()->view('chrono.admin-pause-settings', [
            'mcpManagement' => $localSecurityControls ? app(\App\Mcp\ManagedProfile::class)->status() : null,
            'mcpNotice' => $localSecurityControls ? $request->session()->pull('chrono_mcp_notice') : null,
            'runtimeObservation' => $runtimeObservation,
            'managedUsersEnabled' => $localSecurityControls && $this->access->userMutationsEnabled(),
            'apiManagement' => $apiManagement, 'apiManagementUnavailable' => $apiManagementUnavailable,
            'holidayAutomaticPreview' => $localSecurityControls && $this->reads instanceof HolidayRefillPreviewReads
                ? (($draft=HolidaySession::draft($request, $this->access->adminActor()))===null ? null : array_intersect_key($draft,array_flip(['year','token','preview','loaded_at']))) : null,
            'holidayRefillReceipt' => $holidayRefillReceipt,
            'holidayRefillPreviewEnabled' => $localSecurityControls && $this->access->holidayRefillEnabled() && $this->reads instanceof HolidayRefillPreviewReads,
            'holidayRefillDraft' => $localSecurityControls ? $holidayRefillDraft : null,
            'holidayRefillEnabled' => $localSecurityControls && $this->access->holidayRefillEnabled(),
            'page' => new AttendancePage(
                $copy, (int) $actor->getAuthIdentifier(), $actor->username,
                $actor->role, $this->reads->attendanceStatus(),
                interactions: $this->access->interactions, activePage: 'admin.php',
                cspNonce: $nonce,
            ),
            'adminPauseSettings' => new AdminPauseSettingsPage(
                $rules, $errorKey === null ? $error : $copy->text($errorKey),
                $this->access->interactions->adminPauseSettings, $departments, $users, $supervisors,
                $successKey === null ? null : $copy->text($successKey),
                intakePolicy: $intakePolicy,
                ldapSyncForm: $ldapForm, ldapSyncOutcome: $ldapOutcome, ldapSyncNotice: $ldapNotice,
                ldapSessionConfirmations: $ldapSessionConfirmations, ldapSessionNotice: $ldapSessionNotice,
                lifecycleUsers: $lifecycleUsers, lifecycleNotice: $lifecycleNotice,
                accountLifecycleV5: $v5,
                createUserDraft: $localSecurityControls ? $createUserDraft : null,
                localSecurityControls: $localSecurityControls,
                departmentIntegrity: $departmentIntegrity,
                departmentIntegrityRequested: $departmentIntegrityRequested,
            ),
        ], $runtimeObservationRequested && $runtimeObservation?->measurements === null ? 503 : 200, ['Cache-Control' => 'no-store']);
        if ($nonce !== null) {
            foreach (AdminCredentialDocument::headers($nonce) as $name => $value) {
                // Multiple CSPs intersect: never replace an existing stricter one.
                $response->headers->set($name, $value, $name !== 'Content-Security-Policy');
            }
        }

        return $response;
    }
}
