<section class="chrono-admin-pane" data-admin-pane="access" @if($adminSection !== 'access') hidden @endif>
    @if ($adminPauseSettings->localSecurityControls && $adminPauseSettings->intakePolicy !== null)
    <div id="user-intake-policy" class="card mb-4">
        <div class="card-header"><h2 class="card-title">Neue Konten</h2>
            <div class="card-actions"><x-chrono-help label="Welche Aufnahmewege sind erlaubt?"><p>Aufnahmewege getrennt schalten. LDAP braucht einen zugelassenen Connector.</p><p>Stand: Revision {{ $adminPauseSettings->intakePolicy['revision'] }}. Veraltete Formulare überschreiben keine neuere Auswahl. Alle Wege dürfen aus sein; lokale Administration kann die Auswahl trotzdem wieder ändern.</p></x-chrono-help></div>
        </div>
        <div class="card-body">
            <form method="post">
                @csrf
                <input type="hidden" name="update_intake_policy" value="1">
                <input type="hidden" name="revision" value="{{ $adminPauseSettings->intakePolicy['revision'] }}">
                <fieldset @disabled(! $adminPauseSettings->enabled)>
                    <div class="table-responsive"><table class="table table-vcenter mb-3"><tbody>
                    @foreach (['manual_enabled' => 'Direkt anlegen', 'ldap_sync_enabled' => 'LDAP-Abgleich', 'registration_enabled' => 'Selbst registrieren'] as $field => $label)
                        <tr><th scope="row"><label class="form-label mb-0" for="intake-{{ $field }}">{{ $label }}</label></th><td>
                            <select class="select select-bordered form-select" id="intake-{{ $field }}" name="{{ $field }}">
                                <option value="0" @selected(! $adminPauseSettings->intakePolicy[$field])>Deaktiviert</option>
                                <option value="1" @selected($adminPauseSettings->intakePolicy[$field])>Erlaubt</option>
                            </select>
                        </td></tr>
                    @endforeach
                    </tbody></table></div>
                    <button type="submit" class="btn btn-primary">Speichern</button>
                </fieldset>
            </form>
        </div>
    </div>
    @endif
    @if ($adminPauseSettings->localSecurityControls && $adminPauseSettings->intakePolicy !== null)
        @include('chrono.partials.ldap-sync', ['ldap' => $adminPauseSettings])
    @endif

</section>
