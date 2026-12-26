<?php

namespace App\Http\Admin;

use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Throwable;

final readonly class AdminIntegrations
{
    public function __construct(
        private AdminAccess $access,
        private AdminPage $page,
    ) {}

    public function changeMcp(Request $request, #[\SensitiveParameter] array $form): Response|RedirectResponse
    {
        $actor = $this->access->adminActor();
        if ($actor->auth_source !== 'local' || $this->access->config?->get('app.debug') !== false
            || ! app()->bound(\App\FreshWeb\FreshWebConfiguration::class)) {
            throw new AuthorizationException('MCP-Verwaltung erfordert lokale Administration.');
        }
        try {
            app(\App\Api\Management\ApiAdminBudget::class)->consume((int) $actor->getKey(), (string) $request->server('REMOTE_ADDR', 'local'));
            $password = $form['current_password'] ?? null;
            if (! is_string($password) || $password === '' || strlen($password) > 4096
                || ! app(\Illuminate\Contracts\Hashing\Hasher::class)->check($password, $actor->getAuthPassword())) {
                throw new InvalidArgumentException('Aktuelles Passwort prüfen.');
            }
            app(\App\Mcp\ManagedProfile::class)->change($form);
        } catch (HttpResponseException $error) { throw $error; }
        catch (InvalidArgumentException $error) { return $this->page->render($request, error: $error->getMessage())->setStatusCode(400); }
        catch (DomainException $error) { return $this->page->render($request, error: $error->getMessage())->setStatusCode(409); }
        catch (Throwable) { return $this->page->render($request, error: 'MCP-Einstellungen nicht bestätigt. Bitte neu laden.')->setStatusCode(503); }
        $request->session()->flash('chrono_mcp_notice', 'MCP-Einstellungen gespeichert. Die Freigabe gilt für jeden neuen HTTP-Aufruf.');
        return (new RedirectResponse('admin.php?section=system#mcp-management', 303))->header('Cache-Control', 'no-store');
    }

    public function changeApi(Request $request, #[\SensitiveParameter] array $form): Response|RedirectResponse
    {
        if ($this->access->apiManagement === null) { throw new AuthorizationException('API-Verwaltung nicht zugelassen.'); }
        // A new attempt must not inherit a previous confirmed-state display receipt.
        $request->session()->forget('chrono_api_notice');
        try {
            $state = $this->access->apiManagement->change($form, (string) ($request->server('REMOTE_ADDR') ?? 'local'));
        } catch (AuthenticationException|AuthorizationException|HttpResponseException $error) { throw $error; }
        catch (InvalidArgumentException $error) { return $this->page->render($request, error: $error->getMessage())->setStatusCode(400); }
        catch (DomainException $error) { return $this->page->render($request, error: $error->getMessage())->setStatusCode(409); }
        catch (Throwable) {
            return AdminResponse::privateText('API-Ergebnis nicht bestätigt. Schlüssel oder Freigabe können bereits gespeichert sein. Stand neu laden, nicht automatisch wiederholen oder Dateien zurücksetzen.', 503);
        }
        // No raw form/password, key metadata or secret is flashed or echoed.
        $request->session()->flash('chrono_api_notice', $state->enabled ? 'enabled' : 'disabled');
        return (new RedirectResponse('admin.php?section=system#api-management', 303))->header('Cache-Control', 'no-store');
    }
}
