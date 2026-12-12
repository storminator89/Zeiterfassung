<dialog id="quick-navigation" class="chrono-finder" aria-labelledby="finder-title">
    <h2 id="finder-title" class="sr-only">Schnellzugriff</h2>
    <div class="chrono-finder-input">
        <x-chrono-icon name="search" size="24" />
        <input id="finder-query" type="search" placeholder="Seite oder Aktion suchen" aria-label="Seite oder Aktion suchen"
               aria-controls="finder-results" autocomplete="off" spellcheck="false" autofocus>
        <form method="dialog"><button class="btn btn-ghost-secondary btn-sm" aria-label="Schließen" type="submit">Esc</button></form>
    </div>
    <div id="finder-results">
        @php
            $shortcuts = [];
            if ($page->interactions->home) {
                $shortcuts[] = ['attendance.php#record-search', 'Buchungen suchen', 'search', 'einträge suchen zeiten filter arbeitszeiten'];
                $shortcuts[] = ['attendance.php?panel=reports#home-reports', 'Berichte & Export', 'file-export', 'csv exportieren zeitraum monat herunterladen'];
            }
            if ($page->interactions->corrections) {
                $shortcuts[] = ['adjustments.php?intent=new', 'Buchung nachtragen', 'plus', 'vergessen nachtrag zeit stempeln'];
                $shortcuts[] = ['adjustments.php?own_requests=1&request_status=all', 'Meine Korrekturanträge', 'pencil', 'status entscheidungen änderungen'];
            }
            if ($page->interactions->absences) {
                $shortcuts[] = ['attendance.php?panel=absence#home-absence', $vacationNavigation ? 'Krankheit melden' : 'Abwesenheit erfassen', 'calendar-off', 'krankmeldung abwesenheit'];
            }
            if ($page->interactions->dashboard) {
                $shortcuts[] = ['dashboard.php#dashboard-calendar', 'Meine Woche', 'calendar', 'kalender tag sollzeit wochenübersicht'];
                $shortcuts[] = ['dashboard.php?view=analysis', 'Auswertung', 'chart-bar', 'stunden überstunden statistik'];
                $shortcuts[] = ['dashboard.php?view=absences', 'Abwesenheiten & Feiertage', 'calendar', 'urlaub jahresübersicht'];
            }
            if (app('router')->has('chrono.leave-account')) {
                $shortcuts[] = ['leave_account.php', 'Urlaubskonto', 'plane', 'resturlaub anspruch'];
            }
            if (app('router')->has('chrono.contract-preview')) {
                $shortcuts[] = ['contract_time_preview.php', 'Vertragszeitkonto', 'briefcase', 'saldo soll ist zeitkonto'];
            }
        @endphp
        @foreach ($shortcuts as [$url, $label, $icon, $keywords])
            <a href="{{ $url }}" data-finder-keywords="{{ $keywords }}"><x-chrono-icon :name="$icon" /><span>{{ $label }}</span></a>
        @endforeach
        <p hidden role="status">Kein Treffer. Probier einen anderen Begriff.</p>
    </div>
</dialog>
