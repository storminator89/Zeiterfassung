@extends('chrono.layouts.app')

@section('content')
@php
    $contractPreviewCopy = app('router')->has('chrono.contract-preview') ? require lang_path($page->copy->language.'/contract-time-preview.php') : null;
    $dashboardRequestedTab = request()->query('view');
    $dashboardDefaultTab = request()->has('absence_year') || request()->has('holiday_year') || request()->query('holiday_inventory') === '1' ? 'absences' : 'calendar';
    $dashboardTab = in_array($dashboardRequestedTab, ['calendar', 'analysis', 'absences'], true) ? $dashboardRequestedTab : $dashboardDefaultTab;
    $dashboardTabQuery = ['calendar_date' => $dashboard->range['start']->format('Y-m-d')];
    if (isset($absenceYearData['year']) && is_string($absenceYearData['year']) && preg_match('/\A[0-9]{4}\z/D', $absenceYearData['year']) && (int) $absenceYearData['year'] >= 1) {
        $dashboardTabQuery['absence_year'] = (string) $absenceYearData['year'];
    }
    if (isset($holidayInventory['year']) && is_int($holidayInventory['year']) && $holidayInventory['year'] >= 1 && $holidayInventory['year'] <= 9999) {
        $dashboardTabQuery['holiday_year'] = (string) $holidayInventory['year'];
    }
@endphp
{{-- Pinned official FullCalendar Standard assets, local to the public webroot. --}}
<link rel="stylesheet" href="{{ \App\Http\PublicAssets::CALENDAR }}skeleton.css" />
<link rel="stylesheet" href="{{ \App\Http\PublicAssets::CALENDAR }}themes/classic/theme.css" />
<link rel="stylesheet" href="{{ \App\Http\PublicAssets::CALENDAR }}themes/classic/palette.css" />
    <div class="container mx-auto chrono-dashboard">
        <header class="chrono-page-intro chrono-page-banner chrono-banner-time">
            <div class="d-flex align-items-center gap-2">
                <h1 class="page-title"><x-chrono-icon name="chart-bar" size="24" /> Übersicht</h1>
                <x-chrono-help label="Berechnung der Auswertung"><p>{{ $page->copy->text('DASHBOARD_PERIOD_BASIS') }}</p></x-chrono-help>
            </div>
            <x-chrono-page-art name="time" />
        </header>
        <div class="chrono-metric-grid chrono-dashboard-metrics mb-4" @if($dashboardTab !== 'calendar') hidden @endif>
            <section @class(['chrono-metric', 'chrono-metric-featured' => $dashboard->presentation('all') === 'current'])>
                <div class="chrono-metric-heading">
                    <h2 class="chrono-metric-label"><x-chrono-icon name="clock" size="18" /> {{ $contractPreviewCopy['booked_balance'] ?? 'Saldo' }}</h2>
                    <x-chrono-help label="Berechnung des Saldos"><p>{{ $page->copy->text('DASHBOARD_OVERTIME_INFO') }}</p>
                    @if (isset($dashboard->statistics['recorded_as_of_day']) && array_key_exists('recorded_as_of_overtime', $dashboard->statistics))
                    <p data-report-period="all" data-report-presentation="{{ $dashboard->presentation('all') }}">{{ sprintf($page->copy->text('DASHBOARD_RECORDED_AS_OF'), \App\View\ExistingUi\HumanTime::day($dashboard->statistics['recorded_as_of_day']), $dashboard->value('recorded_as_of_overtime', 'all')) }}</p>
                    @endif
                    <p data-report-period="year" data-report-presentation="{{ $dashboard->presentation('year') }}">{{ sprintf($page->copy->text('DASHBOARD_OVER_HOURS_YEAR'), $dashboard->value('year_overtime', 'year')) }}</p>
                    <p>Regelarbeitszeit: {{ $dashboard->statistics['regular_hours'] }}. Wochen mit Buchungen: {{ $dashboard->value('weeks_count', 'all') }}.</p>
                    </x-chrono-help>
                </div>
                <div data-report-period="all" data-report-presentation="{{ $dashboard->presentation('all') }}" class="chrono-metric-value">{{ $dashboard->value('total_overtime', 'all') }}</div>
                @if ($contractPreviewCopy !== null && $dashboardTab === 'calendar')
                    <a class="chrono-metric-link" href="contract_time_preview.php">{{ $contractPreviewCopy['title'] }} <x-chrono-icon name="arrow-right" size="16" /></a>
                @endif
            </section>
            <section class="chrono-metric">
                <h2 class="chrono-metric-label"><x-chrono-icon name="calendar-stats" size="18" /> Diese Woche</h2>
                <div data-report-period="week" data-report-presentation="{{ $dashboard->presentation('week') }}" class="chrono-metric-value">{{ $dashboard->value('week_hours', 'week') }}</div>
            </section>
            <section class="chrono-metric">
                <h2 class="chrono-metric-label"><x-chrono-icon name="calendar" size="18" /> Diesen Monat</h2>
                <div data-report-period="month" data-report-presentation="{{ $dashboard->presentation('month') }}" class="chrono-metric-value">{{ $dashboard->value('month_hours', 'month') }}</div>
            </section>
        </div>

        @if ($contractPreviewCopy !== null && $dashboardTab !== 'calendar')
            <p class="mb-3"><a class="btn btn-outline-primary" href="contract_time_preview.php">{{ $contractPreviewCopy['title'] }}</a></p>
        @endif
        <nav class="nav nav-tabs chrono-dashboard-tabs mb-4" aria-label="Ansicht der Übersicht">
            <a class="nav-link {{ $dashboardTab === 'calendar' ? 'active' : '' }}" href="{{ 'dashboard.php?'.http_build_query(['view'=>'calendar', ...$dashboardTabQuery]) }}" @if ($dashboardTab === 'calendar') aria-current="page" @endif><x-chrono-icon name="calendar" size="20" /> Kalender</a>
            <a class="nav-link {{ $dashboardTab === 'analysis' ? 'active' : '' }}" href="{{ 'dashboard.php?'.http_build_query(['view'=>'analysis', ...$dashboardTabQuery]) }}" @if ($dashboardTab === 'analysis') aria-current="page" @endif><x-chrono-icon name="chart-bar" size="20" /> Auswertung</a>
            <a class="nav-link {{ $dashboardTab === 'absences' ? 'active' : '' }}" href="{{ 'dashboard.php?'.http_build_query(['view'=>'absences', ...$dashboardTabQuery]) }}" @if ($dashboardTab === 'absences') aria-current="page" @endif><x-chrono-icon name="calendar-check" size="20" /> Abwesenheiten</a>
        </nav>
        <div id="dashboard-calendar" data-dashboard-pane="calendar" @if ($dashboardTab !== 'calendar') hidden @endif>
        <!-- Calendar Section -->
        <section class="card mb-4">
            <div class="card-header">
                <form method="get" action="dashboard.php#dashboard-calendar" class="chrono-week-jump">
                    <label class="sr-only" for="week-jump">Woche mit Datum öffnen</label>
                    <input type="date" id="week-jump" class="form-control" name="calendar_date" value="{{ $dashboard->range['start']->format('Y-m-d') }}" min="0001-01-01" max="9999-12-31" required>
                    <button class="btn btn-outline-secondary" type="submit">Zur Woche</button>
                </form>
                <div class="card-actions chrono-calendar-toolbar">
                    <a id="prevWeekBtn" href="{{ $dashboard->link($dashboard->range['previous']) }}" class="btn btn-outline-secondary btn-sm" aria-label="{{ $page->copy->text('BUTTON_PREV_WEEK') }}" title="{{ $page->copy->text('BUTTON_PREV_WEEK') }}"><x-chrono-icon name="arrow-left" size="19" /></a>
                    <a id="todayBtn" href="{{ $dashboard->link($dashboard->range['today']) }}" class="btn btn-outline-secondary btn-sm">{{ $page->copy->text('BUTTON_TODAY') }}</a>
                    <a id="nextWeekBtn" href="{{ $dashboard->link($dashboard->range['next']) }}" class="btn btn-outline-secondary btn-sm" aria-label="{{ $page->copy->text('BUTTON_NEXT_WEEK') }}" title="{{ $page->copy->text('BUTTON_NEXT_WEEK') }}"><x-chrono-icon name="arrow-right" size="19" /></a>
                </div>
            </div>
            <div class="card-body">
                @if (isset($weekOverview))
                    @include('chrono.partials.week-overview')
                @endif
                <p id="calendarLoadStatus" class="text-sm opacity-70 mb-3" role="status"><span id="calendarLoadStatusText">{{ $page->copy->text('DASHBOARD_CALENDAR_LOADING') }}</span> <a class="link" href="attendance.php">{{ $page->copy->text('DASHBOARD_CALENDAR_FALLBACK') }}</a></p>
                <noscript><p class="text-sm opacity-70 mb-3">{{ $page->copy->text('DASHBOARD_CALENDAR_NO_SCRIPT') }}</p></noscript>
                <div class="chrono-calendar-frame"><div id="calendar" class="calendar-container"></div></div>
            </div>
        </section>
        </div>
        <div id="dashboard-analysis" data-dashboard-pane="analysis" @if ($dashboardTab !== 'analysis') hidden @endif>
            <section class="card">
                <div class="table-responsive"><table class="table table-vcenter mb-0 chrono-data-table chrono-analysis-table">
                    <thead><tr><th>Zeitraum <x-chrono-help label="Was wird angerechnet?"><p>Arbeitszeit und Gutschrift im Verhältnis zum Soll.</p><p>{{ $page->copy->text('DASHBOARD_WEEKLY_PRODUCTIVITY_INFO') }}</p><p>{{ $page->copy->text('DASHBOARD_PRODUCTIVITY_SCORE_INFO') }}</p></x-chrono-help></th><th>Woche <span class="d-block fw-normal text-secondary">{{ \App\View\ExistingUi\HumanTime::day($dashboard->statistics['week_from']) }} bis {{ \App\View\ExistingUi\HumanTime::day($dashboard->statistics['week_to']) }}</span></th><th>Monat <span class="d-block fw-normal text-secondary">{{ \App\View\ExistingUi\HumanTime::day($dashboard->statistics['month_from']) }} bis {{ \App\View\ExistingUi\HumanTime::day($dashboard->statistics['month_to']) }}</span></th></tr></thead>
                    <tbody>
                        <tr class="chrono-row-primary"><th scope="row">Angerechnet</th><td class="chrono-table-value" data-report-period="week" data-report-presentation="{{ $dashboard->presentation('week') }}">{{ $dashboard->value('week_hours', 'week') }}</td><td class="chrono-table-value" data-report-period="month" data-report-presentation="{{ $dashboard->presentation('month') }}">{{ $dashboard->value('month_hours', 'month') }}</td></tr>
                        <tr><th scope="row" class="fw-normal">Davon Arbeit</th><td data-report-period="week" data-report-presentation="{{ $dashboard->presentation('week') }}"><span data-report-component="work">{{ $dashboard->value('week_work_hours', 'week') }}</span></td><td data-report-period="month" data-report-presentation="{{ $dashboard->presentation('month') }}"><span data-report-component="work">{{ $dashboard->value('month_work_hours', 'month') }}</span></td></tr>
                        <tr><th scope="row" class="fw-normal">Davon Abwesenheit</th><td data-report-period="week" data-report-presentation="{{ $dashboard->presentation('week') }}"><span data-report-component="absence">{{ $dashboard->value('week_absence_hours', 'week') }}</span></td><td data-report-period="month" data-report-presentation="{{ $dashboard->presentation('month') }}"><span data-report-component="absence">{{ $dashboard->value('month_absence_hours', 'month') }}</span></td></tr>
                        <tr><th scope="row" class="fw-normal">Anteil am Soll</th><td data-report-period="week" data-report-presentation="{{ $dashboard->presentation('week') }}">{{ $dashboard->value('weekly_productivity', 'week') }}</td><td data-report-period="month" data-report-presentation="{{ $dashboard->presentation('month') }}">{{ $dashboard->value('monthly_productivity', 'month') }}</td></tr>
                    </tbody>
                </table></div>
                <dl class="chrono-metric-grid chrono-analysis-metrics card-body mb-0">
                    <div class="chrono-metric"><dt class="chrono-metric-label">Monatssoll</dt><dd class="chrono-metric-value" data-report-period="month" data-report-presentation="{{ $dashboard->presentation('month') }}">{{ $dashboard->value('planned_month', 'month') }}</dd></div>
                    <div class="chrono-metric"><dt class="chrono-metric-label">Rest zur gesamten Woche</dt><dd class="chrono-metric-value" data-report-period="week" data-report-presentation="{{ $dashboard->presentation('week') }}">{{ $dashboard->value('remaining_week', 'week') }}</dd></div>
                    <div class="chrono-metric"><dt class="chrono-metric-label">Ø pro Tag im Monat</dt><dd class="chrono-metric-value" data-report-period="month" data-report-presentation="{{ $dashboard->presentation('month') }}">{{ $dashboard->value('average_daily_hours', 'month') }}</dd></div>
                    <div class="chrono-metric"><dt class="chrono-metric-label">Buchungstage im Monat</dt><dd class="chrono-metric-value" data-report-period="month" data-report-presentation="{{ $dashboard->presentation('month') }}">{{ $dashboard->value('worked_days', 'month') }}</dd></div>
                </dl>
            </section>
        </div>
        <div id="dashboard-absences" data-dashboard-pane="absences" @if ($dashboardTab !== 'absences') hidden @endif>
        @if ($absenceYearSupported ?? false)
            @include('chrono.partials.own-absence-year')
        @endif

        @if ($holidayInventoryUnavailable ?? false)
        <section id="holiday-inventory" class="card mb-4"><div class="card-header"><h2 class="card-title">Feiertage</h2></div><div class="card-body"><p role="status">Feiertage derzeit nicht verfügbar. Bitte später erneut laden.</p></div></section>
        @elseif (($holidayInventory ?? null) !== null)
        <section id="holiday-inventory" class="card mb-4">
            <div class="card-header d-flex flex-wrap align-items-end gap-3">
                <h2 class="card-title"><x-chrono-icon name="calendar-check" size="20" /> Feiertage {{ $holidayInventory['year'] }}</h2>
                <x-chrono-help label="Hinweise zu den Feiertagen"><p>{{ $page->copy->text('HOLIDAY_INVENTORY_ACTION') }}</p><p>{{ $page->copy->text('HOLIDAY_INVENTORY_LIMIT') }}</p><p>{{ $page->copy->text('HOLIDAY_INVENTORY_UNVERIFIED') }}</p></x-chrono-help>
                <form method="get" action="dashboard.php#holiday-inventory" class="d-flex flex-wrap align-items-end gap-2 ms-auto">
                    <input type="hidden" name="calendar_date" value="{{ $dashboard->range['start']->format('Y-m-d') }}">
                    @if(isset($dashboardTabQuery['absence_year']))<input type="hidden" name="absence_year" value="{{ $dashboardTabQuery['absence_year'] }}">@endif
                    <div><label for="holiday-year" class="form-label">Jahr</label><input id="holiday-year" name="holiday_year" type="number" min="1" max="9999" step="1" required value="{{ $holidayInventory['year'] }}" class="form-control"></div>
                    <button type="submit" class="btn btn-outline-secondary">Anzeigen</button>
                </form>
            </div>
            <div class="card-body">
                @if ($holidayInventory['selection_invalid'])<p class="text-warning mb-3" role="status">Ungültiges Jahr. Bitte 1 bis 9999 wählen.</p>@endif
                @if ($holidayInventory['truncated'] || $holidayInventory['invalid_dates'])<div class="text-warning mb-3" role="status">Feiertagsdaten bitte prüfen. <x-chrono-help><p>{{ $page->copy->text('HOLIDAY_INVENTORY_DATA_ISSUE') }}</p></x-chrono-help></div>@endif
                @if (($holidayInventory['unassigned_year_rows'] ?? 0) > 0)<div class="text-warning mb-3" role="status">{{ $holidayInventory['unassigned_year_rows'] }} Einträge ohne gültiges Jahr. <x-chrono-help><p>{{ sprintf($page->copy->text('HOLIDAY_INVENTORY_UNASSIGNED_ROWS'), $holidayInventory['unassigned_year_rows']) }}</p></x-chrono-help></div>@endif
                @if ($holidayInventory['rows'] === [])<div class="d-flex align-items-center gap-3 text-secondary"><x-chrono-icon name="calendar-off" size="28" /><p class="mb-0">Für dieses Jahr sind keine Feiertage gespeichert.</p></div>@else
                <div class="table-responsive"><table class="table table-vcenter mb-0 chrono-data-table" aria-label="{{ $page->copy->text('HOLIDAY_INVENTORY_TITLE') }}"><thead><tr><th>Datum</th><th>Feiertag</th></tr></thead><tbody>
                    @foreach ($holidayInventory['rows'] as $holiday)<tr><td>{{ \App\View\ExistingUi\HumanTime::day($holiday['datum']) }}</td><td>{{ $holiday['name'] }}</td></tr>@endforeach
                </tbody></table></div>
                @endif
                @if (array_key_exists('stored_years', $holidayInventory))
                <details class="mt-3"><summary>Andere Jahre</summary><div class="mt-2 d-flex flex-wrap align-items-center gap-3">
                    @foreach ($holidayInventory['stored_years'] as $storedYear)<a class="link" href="{{ 'dashboard.php?'.http_build_query([...$dashboardTabQuery,'view'=>'absences','holiday_year'=>$storedYear['year']]).'#holiday-inventory' }}">{{ $storedYear['year'] }} ({{ $storedYear['count'] }})</a>@endforeach
                    @if ($holidayInventory['stored_years'] === [])<span class="text-secondary">Keine weiteren Jahre gespeichert.</span>@endif
                    <x-chrono-help><p>{{ $page->copy->text('HOLIDAY_INVENTORY_YEARS_NOTE') }}</p>@if ($holidayInventory['stored_years_truncated'])<p>{{ $page->copy->text('HOLIDAY_INVENTORY_YEARS_LIMITED') }}</p>@endif</x-chrono-help>
                </div></details>
                @endif
            </div>
        </section>
        @endif

        </div>
    </div>

    <!-- Schedule Modal -->
    <dialog class="chrono-home-dialog chrono-calendar-details" id="scheduleModal" aria-labelledby="scheduleModalLabel">
        <header class="chrono-home-dialog-header"><h2 id="scheduleModalLabel"><x-chrono-icon name="clock" size="22" /><span id="eventTitle">Buchungsdetails</span></h2><button type="button" class="btn btn-icon btn-ghost-secondary" data-calendar-close aria-label="Details schließen">×</button></header>
        <dl class="chrono-calendar-detail-grid">
            <div><dt>{{ $page->copy->text('FORM_START') }}</dt><dd id="startTime"></dd></div>
            <div><dt>{{ $page->copy->text('FORM_END') }}</dt><dd id="endTime"></dd></div>
            <div id="eventDurationRow"><dt>Dauer</dt><dd id="eventDuration"></dd></div>
            <div id="eventPauseRow"><dt>Pause</dt><dd id="eventPause"></dd></div>
            <div><dt>Arbeitsort</dt><dd id="eventLocation"></dd></div>
            <div class="chrono-calendar-note"><dt>Notiz</dt><dd id="eventDescription"></dd></div>
        </dl>
        <footer class="chrono-dialog-footer"><a class="btn btn-outline-secondary" id="eventCorrection" hidden>Korrektur beantragen</a><button class="btn btn-primary" type="button" data-calendar-close>{{ $page->copy->text('BUTTON_CLOSE') }}</button></footer>
    </dialog>

    <script src="{{ \App\Http\PublicAssets::CALENDAR }}all/global.js"></script>
    <script src="{{ \App\Http\PublicAssets::CALENDAR }}themes/classic/global.js"></script>
    <script src="{{ \App\Http\PublicAssets::CALENDAR }}locales/de/global.js"></script>
    <script src="{{ \App\Http\PublicAssets::CALENDAR }}locales/zh-tw/global.js"></script>
    <script src="{{ \App\Http\PublicAssets::versioned('assets/js/chrono-calendar.js') }}"></script>
    <script>
        (function () {
        const calendarRoot = document.getElementById('calendar');
        const calendarStatus = document.getElementById('calendarLoadStatus');
        const calendarStatusText = document.getElementById('calendarLoadStatusText');
        try {
        if (!window.ChronoCalendar || typeof window.ChronoCalendar.mount !== 'function') {
            throw new Error('Calendar renderer unavailable.');
        }
        window.ChronoCalendar.mount(document.getElementById('calendar'), {
            weekStart: {!! \Illuminate\Support\Js::from($dashboard->range['start']->format('Y-m-d')) !!},
            language: {!! \Illuminate\Support\Js::from($page->copy->language === 'zh' ? 'zh-tw' : $page->copy->language) !!},
            theme: {!! \Illuminate\Support\Js::from($page->theme) !!},
            events: {!! \Illuminate\Support\Js::from($dashboard->calendarEvents()) !!},
            missingEndLabel: {!! \Illuminate\Support\Js::from($page->copy->text('DASHBOARD_CALENDAR_MISSING_END')) !!},
        });
        if (calendarStatus) { calendarStatus.hidden = true; }
        } catch {
            try { if (calendarRoot) { calendarRoot.replaceChildren(); } } catch {}
            if (calendarStatusText) { calendarStatusText.textContent = {!! \Illuminate\Support\Js::from($page->copy->text('DASHBOARD_CALENDAR_UNAVAILABLE')) !!}; }
            if (calendarStatus) { calendarStatus.hidden = false; }
        }
        }());
    </script>

@endsection
