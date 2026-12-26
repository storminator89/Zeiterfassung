<?php

namespace App\Http\Admin;

use App\Auth\LegacyUser;
use App\View\ExistingUi\LdapSyncForm;
use App\View\ExistingUi\LdapSyncOutcome;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Throwable;

final readonly class AccountForms
{
    public function __construct(private AdminAccess $access) {}

    public function intake(Request $request, LegacyUser $actor): array
    {
        $policy = $this->access->intake?->current();
        $ldapForm = null;
        $ldapOutcome = null;
        $ldapNotice = null;
        if ($policy !== null) {
            if (! $policy->ldapSyncEnabled) {
                $ldapNotice = 'disabled'; // All-off Admin recovery must remain reachable, no factory call.
            } elseif (! $this->access->ldapHttpEnabled()) {
                $ldapNotice = 'not_ready';
            } else {
                try {
                    $ldapForm = LdapSyncForm::fromTarget($this->access->ldapSync->targetForForm());
                } catch (AuthenticationException $error) {
                    throw $error;
                } catch (AuthorizationException $error) {
                    // Distinguish a policy-off race from lost Admin authority.
                    $policy = $this->access->intake->current();
                    if ($policy === null || $policy->ldapSyncEnabled) { throw $error; }
                    $ldapNotice = 'disabled';
                } catch (Throwable) {
                    $ldapNotice = 'not_ready'; // Fixed text, no private resolver diagnostics.
                }
            }
        }
        $intakePolicy = $policy === null ? null : [
            'revision' => $policy->revision, 'manual_enabled' => $policy->manualEnabled,
            'ldap_sync_enabled' => $policy->ldapSyncEnabled, 'registration_enabled' => $policy->registrationEnabled,
        ];
        if ($this->access->hasIntakePolicy()) {
            $result = $request->session()->pull('chrono_ldap_sync_result');
            if (is_array($result) && count($result) === 2 && ($result['actor_id'] ?? null) === (int) $actor->getAuthIdentifier()
                && is_array($result['display'] ?? null)) {
                try { $ldapOutcome = LdapSyncOutcome::fromDisplay($result['display']); }
                catch (Throwable) { $ldapNotice = 'unconfirmed'; }
            }
        }

        return [$intakePolicy, $ldapForm, $ldapOutcome, $ldapNotice];
    }

    public function directorySessions(Request $request, LegacyUser $actor, array $userIds): array
    {
        $ldapSessionConfirmations = [];
        $ldapSessionNotice = null;
        if ($this->access->ldapSessionsEnabled()) {
            // Preserve a known committed outcome even if a new form cannot be issued.
            if ($request->session()->pull('chrono_ldap_sessions_revoked') === (int) $actor->getAuthIdentifier()) {
                $ldapSessionNotice = 'Sitzungswiderruf gespeichert. Bestehende Sitzungen werden beim nächsten autoritativen Check abgewiesen. Erneute LDAP-Anmeldung bleibt möglich; Terminal-Zugänge bleiben unverändert.';
            }
            try {
                // Only server-projected ten-row IDs, never extra request fields.
                $ldapSessionConfirmations = $this->access->ldapSessions->confirmations($userIds);
            } catch (AuthenticationException|AuthorizationException $error) {
                throw $error;
            } catch (Throwable) {
                $ldapSessionNotice = ($ldapSessionNotice === null ? '' : $ldapSessionNotice.' ')
                    .'Neue Bestätigungsformulare sind derzeit nicht verfügbar. Bitte den gespeicherten Stand prüfen; nicht erneut senden.';
            }
        }

        return [$ldapSessionConfirmations, $ldapSessionNotice];
    }

    public function lifecycle(Request $request, LegacyUser $actor, array $userIds): array
    {
        $lifecycleUsers = [];
        $lifecycleNotice = null;
        if ($this->access->accountLifecycleEnabled()) {
            $receipt = $request->session()->pull('chrono_account_lifecycle_saved');
            if (is_array($receipt) && array_keys($receipt) === ['actor', 'target', 'status']
                && $receipt['actor'] === (int) $actor->getAuthIdentifier() && is_int($receipt['target'])
                && in_array($receipt['status'], ['active', 'inactive', 'departed'], true)) {
                $lifecycleNotice = 'Kontostatus gespeichert. Der unten angezeigte Stand wird neu gelesen; Historie und offene Arbeitszeiten bleiben erhalten.';
            }
            try {
                $lifecycleUsers = $this->access->accountLifecycle->forUsers($userIds);
            } catch (AuthenticationException|AuthorizationException $error) {
                throw $error;
            } catch (Throwable) {
                $lifecycleNotice = ($lifecycleNotice === null ? '' : $lifecycleNotice.' ')
                    .'Neue Kontostatusformulare sind nicht verfügbar. Bitte den gespeicherten Stand prüfen; nicht erneut senden.';
            }
        }

        return [$lifecycleUsers, $lifecycleNotice];
    }
}
