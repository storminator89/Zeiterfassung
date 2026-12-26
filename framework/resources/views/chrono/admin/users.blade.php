<section class="chrono-admin-pane" data-admin-pane="users" @if($adminSection !== 'users') hidden @endif>
    @if ($adminPauseSettings->localSecurityControls)
    <div id="user-management" class="card chrono-people-card mb-4">
        <div class="card-header chrono-person-header">
            <div class="chrono-person-heading"><h2 class="card-title mb-0">Personen
                <span id="account-lifecycle-help">
                    <button type="button" id="account-lifecycle-trigger" class="btn btn-ghost btn-sm" aria-label="Hinweis zu Kontosperren" aria-describedby="account-lifecycle-tooltip" aria-controls="account-lifecycle-tooltip" aria-expanded="false">ⓘ</button>
                    <span id="account-lifecycle-tooltip" role="tooltip" hidden>@if ($adminPauseSettings->lifecycleUsers !== [])Kontostatus und Terminal-/LDAP-Sitzungssperren sind getrennte Aktionen. Gesperrte Konten bleiben mit ihrer Historie erhalten.@else Eine zentrale Kontosperre fehlt noch. Lokale Passwortänderungen sperren weder erneute LDAP-Anmeldungen noch Terminal-Zugänge.@endif</span>
                </span>
            </h2></div>
            <div class="chrono-person-toolbar">
            <form action="" method="GET" class="chrono-person-search">
                <div class="chrono-field"><div class="input-group">
                    <input type="text" name="search" id="userSearch" aria-label="Benutzer suchen" class="input input-bordered form-control" placeholder="{{ $page->copy->text('SEARCH_USERS') }}" value="{{ $adminPauseSettings->users['search'] ?? '' }}">
                    <button class="btn btn-outline-secondary" type="submit" aria-label="Suchen"><i class="fas fa-search" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="10" cy="10" r="6"/><path d="m15 15 5 5"/></svg></i></button>
                </div></div>
            </form>
            <button type="button" class="btn btn-primary" id="toggleUserForm" aria-controls="userForm"
                    aria-expanded="{{ $adminPauseSettings->createUserDraft === null ? 'false' : 'true' }}" @disabled($adminPauseSettings->departments === [] || ! $adminPauseSettings->enabled || ($adminPauseSettings->intakePolicy !== null && ! $adminPauseSettings->intakePolicy['manual_enabled']))><i class="fas fa-plus mr-2" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v16M4 12h16"/></svg></i>{{ $page->copy->text('BUTTON_CREATE_USER') }}</button>
            @if ($adminPauseSettings->departments === [])<a class="link-secondary chrono-person-prerequisite" href="admin.php?section=departments">Zuerst eine Abteilung anlegen</a>@endif
            </div>
        </div>
        <div class="card-body">

            @if ($adminPauseSettings->intakePolicy !== null && ! $adminPauseSettings->intakePolicy['manual_enabled'])<p class="alert alert-info mb-4" role="note">Manuelle Benutzeraufnahme ist durch die gespeicherte Auswahl deaktiviert.</p>@endif
            @if ($adminPauseSettings->ldapSessionNotice !== null)
            <p class="alert alert-info mb-4" role="status">{{ $adminPauseSettings->ldapSessionNotice }}</p>
            @endif
            @if ($page->interactions->ldapSessionRevocations)
            <x-chrono-help><p class="text-sm opacity-70 mb-4" id="ldap-session-revocation-help">Beendet bestehende LDAP-Sitzungen und API-Tokens. Erneute Anmeldung bleibt möglich.</p></x-chrono-help>
            @endif
            @if ($adminPauseSettings->lifecycleNotice !== null)
            <p class="alert alert-info mb-4" role="status">{{ $adminPauseSettings->lifecycleNotice }}</p>
            @endif
            @unless ($managedUsersEnabled)
            <div id="user-mutations-hold" class="alert alert-info mb-4" role="note">Bestehende Benutzer bleiben nur lesend: Ändern, Löschen und Passwortänderungen sind nicht verbunden.</div>
            @endunless
            @php($createUserDraft = $adminPauseSettings->createUserDraft)
            <div id="userForm" class="{{ $createUserDraft === null ? 'hidden ' : '' }}mb-6">
                <form method="post" class="space-y-4">
                    @if ($createUserDraft !== null)<p class="text-sm opacity-70" role="status">Eingaben übernommen. Rolle, Zuordnung und Passwort erneut bestätigen.</p>@endif
                    @csrf
                    <input type="hidden" name="add_user" value="1">
                    <fieldset @disabled(! $adminPauseSettings->enabled || ($adminPauseSettings->intakePolicy !== null && ! $adminPauseSettings->intakePolicy['manual_enabled'])) class="chrono-user-create-grid">
                    <div class="chrono-field">
                        <label class="label" for="username"><span class="label-text">{{ $page->copy->text('FORM_USERNAME') }}</span></label>
                        <input type="text" id="username" name="username"@if ($createUserDraft !== null) value="{{ $createUserDraft['username'] ?? '' }}"@endif class="input input-bordered form-control" required>
                    </div>
                    <div class="chrono-field">
                        <label class="label" for="password"><span class="label-text">{{ $page->copy->text('FORM_PASSWORD') }}</span></label>
                        <input type="password" id="password" name="password" class="input input-bordered form-control" required>
                    </div>
                    <div class="chrono-field">
                        <label class="label" for="email"><span class="label-text">{{ $page->copy->text('FORM_EMAIL') }}</span></label>
                        <input type="email" id="email" name="email"@if ($createUserDraft !== null) value="{{ $createUserDraft['email'] ?? '' }}"@endif class="input input-bordered form-control" required>
                    </div>
                    <div class="chrono-field">
                        <label class="label" for="role"><span class="label-text">{{ $page->copy->text('FORM_ROLE') }}</span></label>
                        <select id="role" name="role" class="select select-bordered form-select" required>
                            @if ($createUserDraft !== null)<option value="" disabled selected>Rolle erneut wählen</option>@endif
                            <option value="user">{{ $page->copy->text('FORM_ROLE_USER') }}</option>
                            <option value="admin">{{ $page->copy->text('FORM_ROLE_ADMIN') }}</option>
                            <option value="supervisor">{{ $page->copy->text('FORM_ROLE_SUPERVISOR') }}</option>
                        </select>
                    </div>
                    <div class="chrono-field">
                        <label class="label" for="department"><span class="label-text">{{ $page->copy->text('FORM_DEPARTMENT') }}</span></label>
                        <select id="department" name="department" class="select select-bordered form-select" required>
                            @if ($createUserDraft !== null)<option value="" disabled selected>Abteilung erneut wählen</option>@endif
                            @foreach ($adminPauseSettings->departments as $department)
                            <option value="{{ $department['id'] }}">{{ $department['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="chrono-field">
                        <label class="label" for="supervisor"><span class="label-text">{{ $page->copy->text('FORM_SUPERVISOR') }}</span></label>
                        <select id="supervisor" name="supervisor" class="select select-bordered form-select">
                            @if ($createUserDraft !== null)<option value="" disabled selected>Vorgesetzten oder ausdrücklich keinen erneut wählen</option>@endif
                            <option value="">{{ $page->copy->text('FORM_NO_SUPERVISOR') }}</option>
                            @foreach ($adminPauseSettings->supervisors as $supervisor)
                            <option value="{{ $supervisor['id'] }}">{{ $supervisor['username'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="chrono-field">
                        <label class="label" for="regelarbeitszeit"><span class="label-text">{{ $page->copy->text('FORM_REGULAR_WORKING_HOURS') }}</span></label>
                        <input type="number" id="regelarbeitszeit" name="regelarbeitszeit" value="{{ $createUserDraft['regelarbeitszeit'] ?? '8' }}" class="input input-bordered form-control" step="0.01" required>
                    </div>
                    <div class="chrono-field">
                        <label class="label" for="ueberstunden"><span class="label-text">{{ $page->copy->text('UI_CARRY_IN') }}</span></label>
                        <input type="number" id="ueberstunden" name="ueberstunden" class="input input-bordered form-control" step="0.01" value="{{ $createUserDraft === null ? '0' : ($createUserDraft['ueberstunden'] ?? '') }}">
                    </div>
                    <button type="submit" class="btn btn-primary"><x-chrono-icon name="user" size="18" />{{ $page->copy->text('BUTTON_CREATE_USER') }}</button>
                    </fieldset>
                </form>
            </div>
            <div id="user-detail-error" class="alert alert-error mb-4 hidden" role="alert"></div>


            <div class="chrono-person-table-wrap">
                <table class="table table-vcenter chrono-person-table mb-0">
                    <thead><tr><th>Person</th><th>Team</th><th>Arbeitszeit</th><th class="text-end">Aktionen</th></tr></thead>
                    <tbody>
                    @foreach (($adminPauseSettings->users['users'] ?? []) as $user)
                        <tr>
                            <td data-label="Person"><div class="chrono-person-identity"><strong>{{ $user['username'] }}</strong><span class="chrono-person-role">{{ ['user'=>'Mitarbeitende','admin'=>'Administration','supervisor'=>'Teamleitung'][$user['role']] ?? $user['role'] }}</span>@if(isset($adminPauseSettings->lifecycleUsers[$user['id']]))<span class="badge bg-secondary-lt">{{ ['active'=>'Aktiv','inactive'=>'Deaktiviert','departed'=>'Ausgetreten'][$adminPauseSettings->lifecycleUsers[$user['id']]['status']] ?? '—' }}</span>@endif</div><span class="chrono-user-email">{{ $user['email'] }}</span></td>
                            <td data-label="Team"><span>{{ ($user['department_name'] ?? '') ?: '—' }}</span>
                                @if (($user['department_reference_status'] ?? null) === 'missing')<small class="d-block text-warning">Abteilung fehlt. Bitte Zuordnung prüfen.</small>@elseif (in_array($user['department_reference_status'] ?? null, ['invalid', 'unknown'], true))<small class="d-block text-warning">Abteilungszuordnung bitte prüfen.</small>@endif
                                @if (!empty($user['supervisor_name']))<small class="d-block text-secondary">Teamleitung: {{ $user['supervisor_name'] }}</small>@endif
                                @if (($user['supervisor_reference_status'] ?? null) === 'missing')<small class="d-block text-warning">Teamleitung fehlt. Bitte Zuordnung prüfen.</small>@elseif (in_array($user['supervisor_reference_status'] ?? null, ['invalid', 'unknown'], true))<small class="d-block text-warning">Zuordnung der Teamleitung bitte prüfen.</small>@endif
                            </td>
                            <td data-label="Arbeitszeit"><span class="d-block">{{ number_format((float)$user['regelarbeitszeit'], 2, ',', '') }} h / Tag</span><small class="d-block text-secondary">Übertrag {{ number_format((float)$user['ueberstunden'], 2, ',', '') }} h</small></td>
                            <td data-label="Aktionen" class="chrono-person-actions"><div class="chrono-person-action-bar">
                                <button type="button" class="btn btn-ghost btn-sm" data-read-user="{{ $user['id'] }}" title="{{ $page->copy->text('BUTTON_EDIT') }}" aria-label="{{ $page->copy->text('BUTTON_EDIT') }}"><span>Bearbeiten</span></button>
                                <details class="chrono-person-menu"><summary class="btn btn-ghost btn-sm" aria-label="Weitere Aktionen für {{ $user['username'] }}"><span aria-hidden="true">⋯</span></summary><div class="chrono-person-menu-panel">

                                @if (isset($adminPauseSettings->lifecycleUsers[$user['id']]))
                                    <div class="chrono-person-lifecycle">@include('chrono.partials.account-lifecycle-actions', ['lifecycleUser' => $adminPauseSettings->lifecycleUsers[$user['id']], 'lifecycleId' => $user['id']])</div>
                                @endif
                                @if (isset($adminPauseSettings->ldapSessionConfirmations[$user['id']]))
                                <form method="post" class="inline" data-revoke-ldap-sessions aria-describedby="ldap-session-revocation-help">
                                    @csrf
                                    <input type="hidden" name="revoke_ldap_sessions" value="1">
                                    <input type="hidden" name="user_id" value="{{ $user['id'] }}">
                                    <input type="hidden" name="confirmation" value="{{ $adminPauseSettings->ldapSessionConfirmations[$user['id']] }}">
                                    <label class="form-check d-flex align-items-start gap-2 mb-2"><input type="checkbox" class="checkbox checkbox-sm form-check-input" name="confirm" value="1" required><span class="form-check-label">Sitzungen für {{ $user['username'] }} beenden</span></label>
                                    <button type="submit" class="btn btn-ghost btn-sm">LDAP-Sitzungen beenden</button>
                                </form>
                                @endif

                                @if (($user['has_audit_history'] ?? false) === true)
                                <span class="chrono-person-menu-note">{{ $page->copy->text('ADMIN_USER_DELETE_HISTORY_LOCKED') }}</span>
                                @elseif ($managedUsersEnabled)
                                <form method="post" class="inline" data-delete-managed-user>
                                    @csrf
                                    <input type="hidden" name="delete_user" value="1">
                                    <input type="hidden" name="user_id" value="{{ $user['id'] }}">
                                    <button type="submit" class="btn btn-ghost btn-sm chrono-person-delete" title="{{ $page->copy->text('BUTTON_DELETE') }}"><i class="fas fa-trash-alt" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg></i><span>Löschen</span></button>
                                </form>
                                @else
                                <button type="button" class="btn btn-ghost btn-sm chrono-person-delete" title="{{ $page->copy->text('BUTTON_DELETE') }}" disabled aria-describedby="user-mutations-hold"><i class="fas fa-trash-alt" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg></i><span>Löschen</span></button>
                                @endif
                                </div></details>
                            </div></td>
                        </tr>
                    @endforeach
                    @if (($adminPauseSettings->users['users'] ?? []) === [])<tr><td colspan="4" class="text-secondary py-4">Keine Personen gefunden.</td></tr>@endif
                    </tbody>
                </table>
            </div>
            @if (($adminPauseSettings->users['total_pages'] ?? 0) > 1)
            <div class="btn-group mt-4">
            @for ($i = 1; $i <= ($adminPauseSettings->users['total_pages'] ?? 0); $i++)
                <a href="?page={{ $i }}&amp;search={{ urlencode($adminPauseSettings->users['search']) }}" class="btn {{ $i === $adminPauseSettings->users['page'] ? 'btn-active' : '' }}">{{ $i }}</a>
            @endfor
            </div>
            @endif
        </div>
    </div>
    @endif

</section>
