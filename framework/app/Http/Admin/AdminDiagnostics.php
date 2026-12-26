<?php

namespace App\Http\Admin;

use App\Chrono\AdminRuntimeObservationReads;
use App\Chrono\ChronoReads;
use App\Chrono\DepartmentIntegrityReads;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use Throwable;

final readonly class AdminDiagnostics
{
    public function __construct(private ChronoReads $reads) {}

    /** @return array{bool, ?array}|Response */
    public function departments(Request $request, bool $localSecurityControls): array|Response
    {
        $departmentIntegrity = null;
        $departmentIntegrityRequested = false;
        $query = $request->query->all();
        if ($request->isMethod('GET') && (array_key_exists('department_integrity', $query)
            || array_key_exists('department_after', $query))) {
            if (! $localSecurityControls) {
                throw new AuthorizationException('Nur lokale Administration darf Benutzerzuordnungen prüfen.');
            }
            if (($query['department_integrity'] ?? null) !== '1'
                || (array_key_exists('department_after', $query) && ! is_string($query['department_after']))) {
                return new Response('Ungültige Prüfseite.', 400,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
            }
            $departmentIntegrityRequested = true;
            try {
                if ($this->reads instanceof DepartmentIntegrityReads) {
                    $departmentIntegrity = $this->reads->departmentIntegrity($query['department_after'] ?? null);
                }
            } catch (AuthenticationException|AuthorizationException $error) {
                throw $error;
            } catch (InvalidArgumentException) {
                return new Response('Ungültige Prüfseite.', 400,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
            } catch (Throwable) {
                // Unavailable is not an empty or healthy inventory; no raw diagnostics.
                $departmentIntegrity = null;
            }
        }

        return [$departmentIntegrityRequested, $departmentIntegrity];
    }

    /** @return array{bool, ?array}|Response */
    public function runtime(Request $request, bool $localSecurityControls): array|Response
    {
        $runtimeObservationSnapshot = null;
        $runtimeObservationRequested = false;
        // Preserve the exact explicit selector, not middleware-trimmed request values.
        parse_str((string) $request->server->get('QUERY_STRING', ''), $runtimeQuery);
        if ($request->isMethod('GET') && (array_key_exists('runtime_observation', $runtimeQuery)
            || array_key_exists('runtime_terminal', $runtimeQuery))) {
            if (! $localSecurityControls) {
                throw new AuthorizationException('Nur lokale Administration darf Betriebsbeobachtungen lesen.');
            }
            if (($runtimeQuery['runtime_observation'] ?? null) !== '1'
                || (array_key_exists('runtime_terminal', $runtimeQuery) && $runtimeQuery['runtime_terminal'] !== '1')) {
                return new Response('Ungültige Beobachtungsauswahl.', 400,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
            }
            $runtimeObservationRequested = true;
            try {
                if ($this->reads instanceof AdminRuntimeObservationReads) {
                    $runtimeObservationSnapshot = $this->reads->adminRuntimeObservation(
                        array_key_exists('runtime_terminal', $runtimeQuery));
                }
            } catch (AuthenticationException|AuthorizationException $error) {
                throw $error; // Never show observations after losing current local-Admin authority.
            } catch (Throwable) {
                $runtimeObservationSnapshot = null; // Unknown, never an empty or healthy result.
            }
        }

        return [$runtimeObservationRequested, $runtimeObservationSnapshot];
    }
}
