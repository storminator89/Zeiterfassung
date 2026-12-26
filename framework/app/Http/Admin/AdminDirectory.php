<?php

namespace App\Http\Admin;

use App\View\ExistingUi\LdapSyncOutcome;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Throwable;

final readonly class AdminDirectory
{
    public function __construct(
        private AdminAccess $access,
        private AdminPage $page,
    ) {}

    public function revokeLdapSessions(Request $request, #[\SensitiveParameter] array $form): Response|RedirectResponse
    {
        try {
            $this->access->ldapSessions->revoke(AdminForm::payload($form));
        } catch (AuthenticationException|AuthorizationException $error) {
            throw $error;
        } catch (\AttendanceError $error) {
            return AdminResponse::privateText($error->getMessage(), $error->status);
        } catch (InvalidArgumentException $error) {
            return AdminResponse::privateText($error->getMessage(), 400);
        } catch (Throwable) {
            return AdminResponse::privateText('Sitzungsänderung nicht bestätigt. Bitte den Stand prüfen; nicht automatisch wiederholen.', 503);
        }
        // Only after confirmed COMMIT. A lost response or replay cannot rotate
        // the same version twice; no retry or new ticket is issued on this POST.
        try {
            $actor = $this->access->user();
            $request->session()->flash('chrono_ldap_sessions_revoked', (int) $actor->getAuthIdentifier());
            return new RedirectResponse('admin.php?section=users#user-management', 303,
                ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        } catch (Throwable) {
            return AdminResponse::privateText('Sitzungsänderung gespeichert. Die Antwort konnte nicht abgeschlossen werden; nicht erneut senden.', 503);
        }
    }

    public function synchronizeLdap(#[\SensitiveParameter] Request $request, #[\SensitiveParameter] array $form): Response|RedirectResponse
    {
        // Never feed a secret-bearing error into a debug exception page.
        if (! $this->access->ldapHttpEnabled() || $this->access->config?->get('app.debug') !== false) {
            return AdminResponse::privateText('LDAP synchronization HTTP composition is unavailable.', 503);
        }
        try {
            $plan = $this->access->ldapSync->synchronize(AdminForm::payload($form));
        } catch (AuthenticationException $error) {
            throw $error;
        } catch (AuthorizationException) {
            return AdminResponse::privateText('LDAP synchronization is not authorized or is disabled.', 403);
        } catch (\AttendanceError $error) {
            return AdminResponse::privateText('Please sign in again.', $error->status === 401 ? 401 : 503);
        } catch (InvalidArgumentException) {
            return AdminResponse::privateText('Invalid LDAP synchronization fields or target.', 400);
        } catch (DomainException) {
            return AdminResponse::privateText('LDAP synchronization refused: reload the current policy and inspect account-name conflicts.', 409);
        } catch (Throwable) {
            return AdminResponse::privateText('LDAP synchronization could not be confirmed. Reload and inspect the stored state; do not retry automatically.', 503);
        }
        try {
            // The service has returned after COMMIT. Every subsequent failure is
            // unconfirmed, never a validation/permission failure or rollback claim.
            $outcome = LdapSyncOutcome::fromCommittedPlan($plan);
            $actor = $this->access->user();
            $id = $actor === null ? 0 : (int) $actor->getAuthIdentifier();
            if ($id < 1) { throw new \RuntimeException; }
            $request->session()->flash('chrono_ldap_sync_result', ['actor_id' => $id, 'display' => $outcome->toDisplay()]);

            return new RedirectResponse('admin.php?section=access#ldap-sync', 303, ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            return AdminResponse::privateText('LDAP synchronization could not be confirmed. Reload and inspect the stored state; do not retry automatically.', 503);
        }
    }

    public function intakePolicy(Request $request, #[\SensitiveParameter] array $form): Response|RedirectResponse
    {
        if (($form['update_intake_policy'] ?? null) !== '1') {
            return new Response('Ungültige Auswahl der Aufnahmewege.', 400,
                ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
        }
        try {
            $this->access->intake->change(AdminForm::payload($form, 'update_intake_policy'));

            return new RedirectResponse('admin.php?section=access#user-intake-policy');
        } catch (AuthenticationException|AuthorizationException $error) {
            throw $error;
        } catch (InvalidArgumentException|DomainException $error) {
            return $this->page->render($request, $error->getMessage());
        } catch (Throwable) {
            return $this->page->render($request, 'Die Aufnahmewege konnten nicht bestätigt werden. Bitte neu laden und den gespeicherten Stand prüfen.');
        }
    }
}
