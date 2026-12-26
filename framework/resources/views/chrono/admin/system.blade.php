<section class="chrono-admin-pane" data-admin-pane="system" @if($adminSection !== 'system') hidden @endif>
    @include('chrono.partials.mcp-management')
    @if (($apiManagement ?? null) !== null)
        @include('chrono.partials.api-management')
    @elseif ($apiManagementUnavailable ?? false)
        <div class="alert alert-warning" role="alert">API-Einstellungen derzeit nicht verfügbar. <x-chrono-help><p>API-Änderung unbestätigt. Bitte den Stand prüfen.</p></x-chrono-help></div>
    @endif
    @if ($holidayRefillEnabled ?? false)
        @include('chrono.partials.holiday-refill')
    @endif
    @if ($adminPauseSettings->localSecurityControls || ($runtimeObservation ?? null) !== null)
    <details class="chrono-disclosure mt-4" id="admin-diagnostics" @if ($adminPauseSettings->departmentIntegrityRequested || (($runtimeObservation ?? null) !== null && $runtimeObservation->requested)) open @endif>
        <summary>Diagnose</summary>
        <div class="mt-3">
            @if ($adminPauseSettings->localSecurityControls) @include('chrono.partials.department-integrity') @endif
            @if (($runtimeObservation ?? null) !== null)
                @include('chrono.partials.runtime-observation', ['observation' => $runtimeObservation])
            @endif
        </div>
    </details>
    @endif

</section>
