@extends('chrono.layouts.app')

@section('content')
{{-- Native Settings UI; only ordinary session preferences are connected. --}}

<main class="container mx-auto px-4 py-8 chrono-settings chrono-form-panel">
    <header class="chrono-page-intro chrono-page-banner">
        <h1 class="page-title">{{ $page->copy->text('SETTINGS_TITLE') }}</h1>
        <x-chrono-page-art name="settings" />
    </header>

    @if ($settings->error)
        <div id="settings-error" class="alert alert-danger chrono-settings-feedback mb-3" role="alert" tabindex="-1">
            <x-chrono-icon name="info-circle" size="20" /><span>{{ $settings->error }}</span>
        </div>
    @elseif ($settings->saved)
        <div id="successModal" class="alert alert-success chrono-settings-feedback mb-3" role="status" tabindex="-1">
            <x-chrono-icon name="check" size="20" /><span>{{ $page->copy->text('SETTINGS_SAVE_SUCCESS_MESSAGE') }}</span>
        </div>
    @endif

    <section class="card mb-4" aria-labelledby="preferences-title">
        <div class="card-body">
            <h2 id="preferences-title" class="card-title mb-3">{{ ['de'=>'Sprache und Darstellung','en'=>'Language and appearance','zh'=>'语言和外观'][$page->copy->language] }}</h2>
            <form method="post" class="space-y-4" aria-label="Persönliche Einstellungen">
                @csrf
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div class="chrono-field">
                        <label class="label" for="lang">
                            <span class="label-text">{{ ['de'=>'Sprache','en'=>'Language','zh'=>'语言'][$page->copy->language] ?? 'Sprache' }}</span>
                        </label>
                        <select name="lang" id="lang" class="select select-bordered w-full form-select">
                            <option value="de" @selected($page->copy->language === 'de')>Deutsch</option>
                            <option value="en" @selected($page->copy->language === 'en')>English</option>
                            <option value="zh" @selected($page->copy->language === 'zh')>中文</option>
                        </select>
                    </div>

                    <div class="chrono-field">
                        <label class="label" for="theme_mode">
                            <span class="label-text">{{ ['de'=>'Darstellung','en'=>'Appearance','zh'=>'外观'][$page->copy->language] ?? 'Darstellung' }}</span>
                        </label>
                        <select name="theme_mode" id="theme_mode" class="select select-bordered w-full form-select">
                            <option value="light" @selected($settings->themeMode === 'light')>{{ $page->copy->text('SETTINGS_THEME_LIGHT') }}</option>
                            <option value="dark" @selected($settings->themeMode === 'dark')>{{ $page->copy->text('SETTINGS_THEME_DARK') }}</option>
                            <option value="system" @selected($settings->themeMode === 'system')>{{ $page->copy->text('SETTINGS_THEME_SYSTEM') }}</option>
                        </select>
                    </div>
                </div>

                <details class="chrono-disclosure mt-4" @if($settings->error && request()->has('ueberstunden')) open @endif><summary><x-chrono-icon name="briefcase" size="20" /> Arbeitszeit und Übertrag</summary><div class="grid grid-cols-1 md:grid-cols-2 gap-6 mt-3">                    <div class="chrono-field">
                        <label class="label" for="regelarbeitszeit">
                            <span class="label-text">{{ $page->copy->text('SETTINGS_REGULAR_WORKING_HOURS') }}</span>
                        </label>
                        <input type="number" step="0.1" id="regelarbeitszeit" disabled name="regelarbeitszeit" value="{{ $settings->regularHours }}" min="0" max="24" class="input input-bordered w-full form-control"><a class="link text-sm mt-2" href="work_models.php">Arbeitszeitmodell ansehen</a>
                    </div>

                    @if ($page->role === 'admin')
                        <div class="chrono-field">
                            <label class="label" for="ueberstunden">
                                <span class="label-text">Früherer Überstundenübertrag (Stunden)</span>
                            </label>
                            <input type="number" step="any" id="ueberstunden" name="ueberstunden" value="{{ $settings->carryInHours }}" class="input input-bordered w-full form-control" aria-describedby="carry-in-contract">
                            <x-chrono-help><p id="carry-in-contract" class="text-sm opacity-70 mt-2">Eigener Übertrag in Stunden als Dezimalzahl, z. B. −2.5.</p></x-chrono-help>
                        </div>
                    @endif

</div></details>
                <div class="mt-6">
                    <button type="submit" class="btn btn-primary">{{ $page->copy->text('BUTTON_SAVE_CHANGES') }}</button>
                </div>
            </form>
        </div>
    </section>

    <details class="chrono-disclosure mt-4"><summary><x-chrono-icon name="user" size="20" /> Mein Profil und Arbeitszeitmodell</summary>
                @include('chrono.partials.settings-profile')
            </details>

            @if ($settings->passwordAvailable)
                <details class="chrono-disclosure mt-4" @if ($settings->error && (request()->has('password_action') || request()->has('session_action'))) open @endif>
                    <summary><x-chrono-icon name="shield-lock" size="20" /> Sicherheit</summary>
                    <h2 id="own-password-title" class="h3 mt-4 mb-3">Passwort ändern</h2>
                    <section aria-labelledby="own-password-title" class="mt-4">
                    <x-chrono-help><p id="own-password-contract" class="text-sm opacity-70 mb-4">{{ $settings->passwordText('contract') }}</p></x-chrono-help>
                    <form method="post" action="settings.php" class="space-y-4" aria-describedby="own-password-contract">
                        @csrf
                        <input type="hidden" name="password_action" value="change">
                        <div class="chrono-field"><label class="label" for="current_password">{{ $settings->passwordText('current') }}</label><input class="input input-bordered w-full form-control" type="password" id="current_password" name="current_password" autocomplete="current-password" maxlength="4096" required></div>
                        <div class="chrono-field"><label class="label" for="own_new_password">{{ $settings->passwordText('new') }}</label><input class="input input-bordered w-full form-control" type="password" id="own_new_password" name="password" autocomplete="new-password" maxlength="72" required></div>
                        <div class="chrono-field"><label class="label" for="own_password_confirmation">{{ $settings->passwordText('confirm') }}</label><input class="input input-bordered w-full form-control" type="password" id="own_password_confirmation" name="password_confirmation" autocomplete="new-password" maxlength="72" required></div>
                        <button type="submit" class="btn btn-primary">{{ $settings->passwordText('submit') }}</button>
                    </form>
                    </section>
                    <h2 id="own-sessions-title" class="h3 mt-4 mb-3">Alle Anmeldungen beenden</h2>
                    <section aria-labelledby="own-sessions-title" class="mt-4">
                    <x-chrono-help><p id="own-sessions-contract" class="text-sm opacity-70 mb-4">{{ $settings->passwordText('sessions_contract') }}</p></x-chrono-help>
                    <form method="post" action="settings.php" class="space-y-4" aria-describedby="own-sessions-contract">
                        @csrf
                        <input type="hidden" name="session_action" value="revoke_web_api">
                        <div class="chrono-field"><label class="label" for="sessions_current_password">{{ $settings->passwordText('current') }}</label><input class="input input-bordered w-full form-control" type="password" id="sessions_current_password" name="current_password" autocomplete="current-password" maxlength="72" required></div>
                        <label class="flex items-start gap-3"><input type="checkbox" name="session_confirmation" value="1" class="checkbox checkbox-primary form-check-input" required><span>{{ $settings->passwordText('sessions_confirm') }}</span></label>
                        <button type="submit" class="btn btn-outline-secondary">{{ $settings->passwordText('sessions_submit') }}</button>
                    </form>
                    </section>
                </details>
            @endif

            @if ($page->role === 'admin')
                <details class="chrono-disclosure mt-4"><summary><x-chrono-icon name="shield-lock" size="20" /> Sicherung und Wiederherstellung</summary>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <section class="mt-4">
                        <div>
                            <h3 class="card-title">{{ $page->copy->text('SETTINGS_BACKUP_RESTORE_TITLE') }}</h3>
                            <p>{{ $page->copy->text('SETTINGS_BACKUP_IMPORT_DISABLED') }}</p>
                            <x-chrono-help><p>{{ $page->copy->text('SETTINGS_BACKUP_RESTORE_INSTRUCTIONS') }}</p>
<p>{{ $page->copy->text('SETTINGS_BACKUP_RESTORE_GUIDE') }} <code>docs/TERMINAL.md</code></p></x-chrono-help>
                        </div>
                    </section>
                    <section class="mt-4">
                        <div>
                            <h3 class="card-title">{{ $page->copy->text('SETTINGS_BACKUP_SNAPSHOT_TITLE') }}</h3>
                            <x-chrono-help><p class="mb-4">{{ $page->copy->text('SETTINGS_BACKUP_SNAPSHOT_DESCRIPTION') }}</p></x-chrono-help>
                            @if (\Illuminate\Support\Facades\Route::has('chrono.database-snapshot'))
                                <a href="download.php" class="btn btn-outline-secondary" aria-describedby="snapshot-sensitive">{{ $page->copy->text('SETTINGS_BACKUP_SNAPSHOT_DOWNLOAD') }}</a>
                                <x-chrono-help><p id="snapshot-sensitive" class="text-sm opacity-70 mt-2">Datenbanksnapshot mit Personaldaten. Vertraulich ablegen.</p></x-chrono-help>
                            @else
                                <button type="button" class="btn btn-outline-secondary" disabled aria-describedby="snapshot-hold">{{ $page->copy->text('SETTINGS_BACKUP_SNAPSHOT_DOWNLOAD') }}</button>
                                <p id="snapshot-hold" class="text-sm opacity-70 mt-2">Hier nicht verfügbar.</p>
                            @endif
                        </div>
                    </section>
                </div>
                </details>
            @endif
    <h2 class="h3 mt-5 mb-3">Integrationen</h2>
    @include('chrono.partials.mcp-connection')
</main>

<script>
    document.getElementById('theme_mode')?.addEventListener('change', event => setTheme(event.target.value));
    const settingsFeedback = document.querySelector('#settings-error, #successModal');
    settingsFeedback?.focus();
</script>
@endsection
