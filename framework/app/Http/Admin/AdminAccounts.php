<?php

namespace App\Http\Admin;

use App\Chrono\LocalWebAdminUsers;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Throwable;

final readonly class AdminAccounts
{
    public function __construct(
        private AdminAccess $access,
        private AdminPage $page,
        private LocalWebAdminUsers $adminUsers,
    ) {}

    public function changeAccountLifecycle(Request $request, #[\SensitiveParameter] array $form): Response|RedirectResponse
    {
        try {
            $actor = $this->access->user();
            $result = $this->access->accountLifecycle->change(AdminForm::payload($form));
        } catch (AuthenticationException|AuthorizationException $error) {
            throw $error;
        } catch (\AttendanceError $error) {
            return AdminResponse::privateText($error->getMessage(), $error->status);
        } catch (InvalidArgumentException $error) {
            return AdminResponse::privateText($error->getMessage(), 400);
        } catch (Throwable) {
            // Outcome may be unknown; do not issue another form or retry.
            try { $this->access->sessions->logout($request); } catch (Throwable) {}
            return AdminResponse::privateText('Kontostatusänderung nicht bestätigt. Nicht automatisch wiederholen. Bitte neu anmelden und den gespeicherten Stand prüfen.', 503);
        }
        if ($actor === null || $result->target === (int) $actor->getAuthIdentifier()) {
            try { $this->access->sessions->logout($request); }
            catch (Throwable) {
                return AdminResponse::privateText('Kontostatus gespeichert; Abmeldung nicht vollständig bestätigt. Bitte erneut anmelden.', 503);
            }
            return (new RedirectResponse('login.php', 303))->header('Cache-Control', 'no-store');
        }
        try {
            // Minimal confirmed receipt, no confirmation token, hash or reason.
            $request->session()->put('chrono_account_lifecycle_saved', [
                'actor' => (int) $actor->getAuthIdentifier(), 'target' => $result->target,
                'status' => $result->status,
            ]);
        } catch (Throwable) {
            return AdminResponse::privateText('Kontostatus gespeichert. Bitte neu laden und den gespeicherten Stand prüfen; nicht erneut senden.', 200);
        }
        return (new RedirectResponse('admin.php?section=users#user-management', 303))->header('Cache-Control', 'no-store');
    }

    public function mutateUser(#[\SensitiveParameter] Request $request,
        #[\SensitiveParameter] array $form, string $action): Response|RedirectResponse
    {
        if (! $this->access->userMutationsEnabled()) {
            return AdminResponse::privateText('Benutzerverwaltung ist in diesem Profil nicht verfügbar.', 503);
        }
        try {
            $result = $this->access->userMutations->apply(AdminForm::payload($form));
        } catch (AuthenticationException|AuthorizationException $error) {
            throw $error;
        } catch (\AttendanceError $error) {
            return AdminResponse::privateText($error->getMessage(), $error->status);
        } catch (InvalidArgumentException $error) {
            return $this->page->render($request, $error->getMessage());
        } catch (Throwable) {
            return AdminResponse::privateText('Benutzeränderung nicht bestätigt. Bitte neu laden und den gespeicherten Stand prüfen; nicht automatisch wiederholen.', 503);
        }

        // The service returned only after COMMIT. Never put logout or a later
        // privileged page read inside the mutation-failure catch above.
        if ($result->reauthenticate) {
            try {
                if ($this->access->sessions === null) { throw new \LogicException; }
                $this->access->sessions->logout($request);
            } catch (Throwable) {
                return AdminResponse::privateText('Änderung gespeichert. Abmeldung konnte nicht bestätigt werden. Bitte erneut anmelden.', 503);
            }

            return new RedirectResponse('login.php', 303, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        }
        try {
            return $this->page->render($request, successKey: $action === 'delete_user' ? 'USER_DELETED_SUCCESS' : 'USER_UPDATED_SUCCESS');
        } catch (Throwable) {
            return AdminResponse::privateText('Änderung gespeichert. Die Verwaltungsansicht konnte nicht neu geladen werden. Bitte neu laden oder erneut anmelden.', 503);
        }
    }

    public function createUser(Request $request, #[\SensitiveParameter] array $form): Response
    {
        try {
            if (! $this->adminUsers->create(AdminForm::payload($form))) {
                // Contracted required-field FALSE is before any user mutation.
                // Do not infer a safe rejection from an exception/unknown outcome.
                require_once dirname(__DIR__, 4).'/lib/admin_create_user_draft.php';
                return $this->page->render($request, errorKey: 'ERROR_ALL_FIELDS_REQUIRED',
                    createUserDraft: \admin_create_user_rejected_draft(AdminForm::payload($form)));
            }

            // Native create renders after commit; no redirect/retry/credential echo.
            return $this->page->render($request, successKey: 'USER_CREATED_SUCCESS');
        } catch (AuthenticationException|AuthorizationException $error) {
            throw $error;
        } catch (InvalidArgumentException|DomainException $error) {
            return $this->page->render($request, $error->getMessage());
        } catch (Throwable) {
            // Never expose PDO/constraint/account/path details or claim rollback.
            return $this->page->render($request,
                'Benutzer konnte nicht bestätigt werden. Bitte neu laden und den gespeicherten Stand prüfen.');
        }
    }
}
