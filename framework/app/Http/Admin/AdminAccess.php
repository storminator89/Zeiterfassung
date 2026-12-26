<?php

namespace App\Http\Admin;

use App\Accounts\IntakePolicyAccess;
use App\Api\Management\ApiPolicyChange;
use App\Auth\LegacyUser;
use App\Auth\LocalSession;
use App\Chrono\ChronoReads;
use App\Chrono\HolidayRefillPreviewReads;
use App\Chrono\LocalWebAccountLifecycle;
use App\Chrono\LocalWebAdminUserMutations;
use App\Chrono\LocalWebAdminUsers;
use App\Chrono\LocalWebApiManagement;
use App\Chrono\LocalWebDepartments;
use App\Chrono\LocalWebHolidayRefill;
use App\Chrono\LocalWebLdapSessionRevocations;
use App\Chrono\LocalWebLdapSync;
use App\Chrono\LocalWebPauseSettings;
use App\View\ExistingUi\Interactions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;

final readonly class AdminAccess
{
    /** Feature presence is independent of the current actor's permission. */
    public function __construct(
        private Factory $auth,
        public Interactions $interactions,
        public ?IntakePolicyAccess $intake = null,
        public ?LocalWebLdapSync $ldapSync = null,
        public ?Repository $config = null,
        public ?LocalWebAdminUserMutations $userMutations = null,
        public ?LocalSession $sessions = null,
        public ?LocalWebLdapSessionRevocations $ldapSessions = null,
        public ?LocalWebAccountLifecycle $accountLifecycle = null,
        public ?LocalWebApiManagement $apiManagement = null,
        public ?LocalWebHolidayRefill $holidayRefill = null,
    ) {}

    public function user(): ?Authenticatable
    {
        return $this->auth->guard('web')->user();
    }

    public function adminActor(): LegacyUser
    {
        $actor = $this->user();
        if (! $actor instanceof LegacyUser || ! in_array($actor->auth_source, ['local', 'ldap'], true)) {
            throw new AuthenticationException('Unauthenticated.', ['web']);
        }
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Nur die aktuelle Verwaltung darf diese Ansicht verwenden.');
        }
        return $actor;
    }

    public function hasIntakePolicy(): bool
    {
        return $this->intake?->isV4() === true || $this->intake?->hasGenerationBoundAccountAuthority() === true;
    }

    public function holidayRefillEnabled(): bool
    {
        return $this->holidayRefill !== null && $this->interactions->adminPauseSettings;
    }

    /** Prepared FreshWeb V5 binding follows its unchanged Runtime/route gate; no default binding. */
    public function accountLifecycleEnabled(): bool
    {
        return $this->accountLifecycle !== null && $this->sessions !== null
            && $this->config?->get('app.debug') === false && $this->interactions->adminPauseSettings;
    }

    public function ldapSessionsEnabled(): bool
    {
        return $this->hasIntakePolicy() && $this->config?->get('app.debug') === false
            && $this->config?->get('chrono_ldap_sessions.http_enabled', false) === true
            && $this->interactions->adminPauseSettings && $this->interactions->ldapSessionRevocations
            && $this->ldapSessions !== null;
    }

    public function ldapHttpEnabled(): bool
    {
        return $this->hasIntakePolicy() && $this->ldapSync !== null
            && $this->config?->get('chrono_ldap_sync.http_enabled', false) === true;
    }

    /** Only the admitted private credential-document branch may expose password editing. */
    public function userMutationsEnabled(): bool
    {
        return $this->hasIntakePolicy()
            && $this->config?->get('app.debug') === false
            && $this->interactions->adminPauseSettings && $this->userMutations !== null;
    }

    /** @return array<string, list<string>> */
    public function supported(ChronoReads $reads): array
    {
        $supported = ['update_pause_settings' => LocalWebPauseSettings::COMMAND_FIELDS,
            ...LocalWebDepartments::COMMAND_FIELDS, ...LocalWebAdminUsers::COMMAND_FIELDS];
        if ($this->userMutationsEnabled()) {
            $supported += LocalWebAdminUserMutations::COMMAND_FIELDS;
        }
        if ($this->hasIntakePolicy()) {
            $supported['update_intake_policy'] = ['update_intake_policy', 'revision', 'manual_enabled', 'ldap_sync_enabled', 'registration_enabled'];
            if ($this->ldapHttpEnabled()) { $supported['sync_ldap'] = LocalWebLdapSync::COMMAND_FIELDS; }
        }
        if ($this->ldapSessionsEnabled()) {
            $supported['revoke_ldap_sessions'] = LocalWebLdapSessionRevocations::COMMAND_FIELDS;
        }
        if ($this->accountLifecycleEnabled()) {
            $supported['change_account_lifecycle'] = LocalWebAccountLifecycle::COMMAND_FIELDS;
        }
        $supported['mcp_management'] = \App\Mcp\ManagedProfile::FIELDS;
        if ($this->apiManagement !== null) { $supported['api_management'] = ApiPolicyChange::FIELDS; }
        if ($this->holidayRefillEnabled()) {
            $supported['refill_holidays'] = LocalWebHolidayRefill::COMMAND_FIELDS;
            if ($reads instanceof HolidayRefillPreviewReads) {
                $supported['preview_holidays'] = HolidayRefillPreviewReads::COMMAND_FIELDS;
                $supported['load_holidays'] = ['load_holidays','holiday_year'];
                $supported['import_holidays'] = ['import_holidays','holiday_import_token','confirm_bw_source'];
            }
        }

        return $supported;
    }
}
