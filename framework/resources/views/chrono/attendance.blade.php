@extends('chrono.layouts.app')

@section('content')
<main class="container mx-auto chrono-page chrono-today">
    <header class="chrono-today-heading">
        <div><h1>Heute</h1>@if (isset($today))<time datetime="{{ $today }}">{{ \App\View\ExistingUi\HumanTime::day($today) }}</time>@endif</div>
        @if ($page->interactions->dashboard)
            <a class="chrono-week-shortcut" href="dashboard.php#dashboard-calendar"><x-chrono-icon name="calendar" size="18" />Meine Woche<x-chrono-icon name="arrow-right" size="16" /></a>
        @endif
    </header>
    <div class="chrono-clock-layout chrono-today-workspace">
        <div class="min-w-0 chrono-clock-main">
            <section class="card bg-base-100 shadow-xl">
                <div class="card-body p-4 sm:p-6">

                    <header class="flex items-center gap-2">
                        <span class="chrono-clock-label"><x-chrono-icon name="clock" size="20" /> Zeiterfassung</span>
                        <x-chrono-help label="Arbeitszeit und Pausen"><p>Buchungen verwenden Serverzeit und tatsächlich erfasste Pausen.</p></x-chrono-help>
                    </header>
                    <div id="status" data-attendance-status class="text-2xl font-bold" role="status">{{ $page->statusLabel() }}</div>
                    <img class="chrono-clock-illustration" data-live-session-image src="assets/illustrations/{{ ['working'=>'focus-work.png','paused'=>'calm-break.png','absent'=>'day-complete.png'][$page->state] }}" alt="" width="160" height="130">
                    <div class="chrono-live-session" data-live-session @if ($page->state === 'absent') hidden @endif>
                        <span class="chrono-live-session-label">Arbeitszeit <span class="text-secondary">(ohne Pausen)</span></span>
                        <span class="chrono-live-session-value" data-live-session-value role="timer" aria-live="off" aria-label="Laufende Arbeitszeit ohne Pausen">—</span>
                    </div>
                    <p id="message" class="text-sm" role="status" aria-live="polite"></p>
                    <div id="actions" data-state="{{ $page->state }}" class="flex flex-wrap gap-3" aria-label="Arbeitszeit buchen">
                        <button type="button" disabled data-action="start" class="btn btn-primary" @if ($page->state !== 'absent') hidden @endif><i class="fas fa-sign-in-alt" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3h7v18h-7M3 12h14M11 6l6 6-6 6"/></svg></i>Kommen</button>
                        <button type="button" disabled data-action="pause_start" class="btn btn-outline-secondary" @if ($page->state !== 'working') hidden @endif><i class="fas fa-pause" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M8 5v14M16 5v14"/></svg></i>Pause beginnen</button>
                        <button type="button" disabled data-action="pause_end" class="btn btn-primary" @if ($page->state !== 'paused') hidden @endif><i class="fas fa-play" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m7 4 14 8-14 8z"/></svg></i>Pause beenden</button>
                        <button type="button" disabled data-action="end" class="btn btn-primary" @if ($page->state === 'absent') hidden @endif><i class="fas fa-sign-out-alt" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M9 3H3v18h6M8 12h13M16 7l5 5-5 5"/></svg></i>Gehen</button>
                    </div>
                    <div class="chrono-metadata"><fieldset data-start-metadata class="grid sm:grid-cols-2 gap-3" disabled>
                        <legend class="sr-only">Optionale Angaben zur Buchung</legend>
                        <div><label for="attendance-location" class="block text-sm mb-1">Arbeitsort</label><select id="attendance-location" class="select select-bordered w-full form-select"><option value="office">Büro</option><option value="home_office">Home Office</option><option value="business_trip">Dienstreise</option></select></div>
                        <div><label for="attendance-note" class="block text-sm mb-1">Notiz (optional)</label><input id="attendance-note" type="text" maxlength="1000" class="input input-bordered w-full form-control"></div>

                    </fieldset></div>


                    @php($vacationAvailable=app()->bound('router') && app('router')->has('chrono.vacation'))
                    @if ($vacationAvailable)@php($vacationCopy=new \App\View\ExistingUi\VacationCopy($page->copy->language))@endif

                </div>
            </section>
        </div>
        <aside class="min-w-0 chrono-balance-strip" aria-label="Tag und Zeitkonto">
            <section class="chrono-today-account">
                <div class="card-body p-4 sm:p-6">
                    <header class="chrono-account-heading"><span class="chrono-account-symbol"><x-chrono-icon name="clock" size="20" /></span><span>Dein Tag</span><x-chrono-help label="Berechnung des Saldos"><p>{{ $page->copy->text('DASHBOARD_OVERTIME_INFO') }}</p><p>Heute zählt das volle Tagessoll.</p><p>{{ $page->currentMonthName }}: {{ $page->workingDaysThisMonth }} Arbeitstage.</p></x-chrono-help></header>
                    <section class="chrono-today-progress" aria-label="Tagesfortschritt" data-today-progress>
                        <span class="chrono-account-caption" data-today-label>Heute gearbeitet</span>
                        <strong class="chrono-account-value" data-today-value>—</strong>
                        <p class="text-secondary small mb-2" data-today-credit hidden></p>
                    <div class="chrono-account-goal"><x-chrono-icon name="briefcase" size="18" /><span>Soll heute</span><strong>{{ $page->dailyHoursFormatted ?? '—' }}<small> h</small></strong></div>
                        <progress class="w-full" data-today-meter max="1" value="0" aria-label="Fortschritt zum Tagesziel" hidden></progress>
                        <p class="text-secondary small mt-2" data-today-remaining>Wird geladen …</p>
                    </section>
                    <div class="chrono-account-balance chrono-account-recorded"><span class="chrono-account-caption">Zeitkonto gebuchter Tage</span><div data-home-balance aria-label="{{ $page->copy->text('UI_RECORDED_BALANCE') }}" data-report-period="all" data-report-presentation="{{ $page->overtimePresentation() }}" class="chrono-account-value {{ $page->reportUnresolved || $page->reportInvalidCount > 0 || $page->positiveOvertime === null || $page->overtimeLabel() === '00:00' ? '' : ($page->positiveOvertime ? 'text-success' : '') }}">{{ $page->overtimeLabel() }}</div><span class="chrono-account-unit">Stunden</span></div>
                    <a href="dashboard.php" class="chrono-account-link"><span>Zeitkonto öffnen</span><x-chrono-icon name="arrow-right" size="18" /></a>
                </div>
            </section>
        </aside>
    </div>
    @php($recentDecision = $ownCorrectionDecisions->result['recent'][0] ?? null)
    @if (($ownOpenReview['count'] ?? 0) > 0 || $recentDecision)
        <nav class="chrono-attention" aria-label="Meine Hinweise">
            @if (($ownOpenReview['count'] ?? 0) > 0)
                <a href="attendance.php?panel=reports#home-reports" data-home-dialog="home-reports">
                    <x-chrono-icon name="clock" size="18" />
                    {{ $ownOpenReview['count'] }} {{ $ownOpenReview['count'] === 1 ? 'ältere Buchung offen' : 'ältere Buchungen offen' }}
                    <x-chrono-icon name="arrow-right" size="16" />
                </a>
            @endif
            @if ($recentDecision)
                <a href="{{ $recentDecision['url'] }}">
                    <x-chrono-icon name="pencil" size="18" />
                    <span>Korrektur #{{ $recentDecision['request_id'] }} · {{ $ownCorrectionDecisions->text('status_'.$recentDecision['status']) }}</span>
                    <time datetime="{{ $recentDecision['datetime'] }}">{{ \App\View\ExistingUi\HumanTime::full($recentDecision['datetime']) }}</time>
                    <x-chrono-icon name="arrow-right" size="16" />
                </a>
            @endif
        </nav>
    @endif
    <nav class="chrono-today-shortcuts" aria-label="Weitere Aufgaben">
        @if ($vacationAvailable)<a href="vacation.php"><span class="chrono-shortcut-icon"><x-chrono-icon name="plane" size="20" /></span><span>Urlaub beantragen</span></a>@endif
        <a href="attendance.php?panel=absence#home-absence" data-home-dialog="home-absence"><span class="chrono-shortcut-icon"><x-chrono-icon name="calendar-off" size="20" /></span><span>{{ $vacationAvailable ? 'Krankheit melden' : 'Abwesenheit erfassen' }}</span></a>
        <a href="adjustments.php"><span class="chrono-shortcut-icon"><x-chrono-icon name="pencil" size="20" /></span><span>Zeit korrigieren</span></a>
        <a href="attendance.php?panel=reports#home-reports" data-home-dialog="home-reports"><span class="chrono-shortcut-icon"><x-chrono-icon name="chart-bar" size="20" /></span><span>Berichte &amp; Export</span></a>
    </nav>

    @if ($page->interactions->home)
    @include('chrono.partials.record-filters')
    <div id="time-records-feedback" class="chrono-ledger-feedback mt-8" hidden>
        <p id="time-records-message" role="status"></p>
        <button id="time-records-retry" type="button" class="btn btn-primary">Erneut laden</button>
    </div>
    <section id="timeRecordsContainer" class="mt-8" aria-label="Erfasste Arbeitszeiten">
        <p data-records-loading role="status">Arbeitszeiten werden geladen …</p>
    </section>
    @else
    <section class="mt-8" aria-label="Erfasste Arbeitszeiten"><p role="status">Arbeitszeitliste in diesem Profil nicht verfügbar.</p></section>
    @endif
<div class="chrono-tools">
                    @if ($page->holidaysThisWeek !== [])<details class="chrono-holiday-note"><summary>{{ $page->copy->text('HOLIDAYS_THIS_WEEK') }}</summary><div>@foreach ($page->holidaysThisWeek as $holiday)<p class="text-sm">{{ $holiday['date'] }} {{ $holiday['name'] }}</p>@endforeach</div></details>@endif
                    <dialog id="home-absence" class="chrono-home-dialog" aria-labelledby="home-absence-title" @if(request()->query('panel') === 'absence') open data-open-home-dialog @endif>
                    <header class="chrono-home-dialog-header"><h2 id="home-absence-title"><x-chrono-icon name="calendar-check" size="22" /> {{ $vacationAvailable ? 'Krankheit melden' : 'Abwesenheit erfassen' }}</h2><a href="attendance.php" data-close-home-dialog class="btn btn-icon btn-ghost-secondary" aria-label="Dialog schließen">×</a></header>
                    <form id="absence-form" method="post" action="save.php" class="chrono-absence-form">
                        @csrf
                        <fieldset disabled @if ($page->interactions->absences) data-local-absence-enabled="1" @endif class="chrono-absence-fields">
                            <legend class="sr-only">Abwesenheit</legend>
                            <fieldset class="chrono-absence-kind"><legend class="sr-only">Art der Abwesenheit</legend>
                                @if(!$vacationAvailable)<label><input type="radio" name="beschreibung" value="Urlaub" class="form-check-input" @if(!$vacationAvailable) checked @endif required><x-chrono-icon name="plane" size="18" />{{ $page->copy->text('EVENT_VACATION') }}</label>@endif
                                <label><input type="radio" name="beschreibung" value="Krankheit" class="form-check-input" @if($vacationAvailable) checked @endif required><x-chrono-icon name="calendar-off" size="18" />{{ $page->copy->text('EVENT_SICK') }}</label>
                            </fieldset>
                            <div class="chrono-form-pair">
                                <div><label for="urlaubStart" class="form-label">Von</label><input type="date" id="urlaubStart" name="urlaubStart" class="form-control" required></div>
                                <div><label for="urlaubEnde" class="form-label">Bis</label><input type="date" id="urlaubEnde" name="urlaubEnde" class="form-control" required></div>
                            </div>

                            <p id="absence-message" class="text-sm" role="status" aria-live="polite"></p>
                            <footer class="chrono-dialog-footer">
                                <x-chrono-help label="Abwesenheiten und Feiertage"><p>Gutschrift nach Tagessoll. Freie Tage und Feiertage bleiben frei.</p>@if($vacationAvailable)<p>{{ $vacationCopy->text('home_note') }} <a href="vacation.php">{{ $vacationCopy->text('open') }}</a></p>@endif @if($page->interactions->dashboard)<p><a href="dashboard.php?holiday_inventory=1#holiday-inventory" target="_blank" rel="noopener noreferrer">{{ $page->copy->text('HOLIDAY_INVENTORY_ABSENCE_LINK') }}</a></p>@endif</x-chrono-help>
                                <a href="attendance.php" data-close-home-dialog class="btn btn-outline-secondary">Abbrechen</a>
                                <button type="submit" class="btn btn-primary">{{ $vacationAvailable ? 'Krankheit melden' : 'Abwesenheit erfassen' }}</button>
                            </footer>
                        </fieldset>
                    </form>
                    </dialog>
    <dialog id="home-reports" class="chrono-home-dialog chrono-secondary-tools" aria-labelledby="home-reports-title" @if (request()->query('panel') === 'reports' || ($ownMonthReview->requested ?? false) || ($ownPeriodComparison->requested ?? false) || request()->has('export_from')) open data-open-home-dialog @endif>
    <header class="chrono-home-dialog-header"><h2 id="home-reports-title"><x-chrono-icon name="chart-bar" size="22" /> Berichte &amp; Export</h2><a href="attendance.php" data-close-home-dialog class="btn btn-icon btn-ghost-secondary" aria-label="Dialog schließen">×</a></header>
    @if ($ownOpenReviewUnavailable ?? false)
    <p class="text-sm opacity-70 mt-6" role="status">{{ $page->copy->text('OWN_OPEN_REVIEW_UNAVAILABLE') }}</p>
    @elseif (($ownOpenReview ?? null) !== null && $ownOpenReview['count'] > 0)
    <section class="card bg-base-100 shadow-xl mt-6" aria-labelledby="ownOpenReviewTitle">
        <div class="card-body p-4 sm:p-6">
            <h2 id="ownOpenReviewTitle" class="card-title">{{ $page->copy->text('OWN_OPEN_REVIEW_TITLE') }}</h2>
            <p class="text-sm">{{ sprintf($page->copy->text('OWN_OPEN_REVIEW_COUNT'), $ownOpenReview['count'], \App\View\ExistingUi\HumanTime::day($ownOpenReview['cutoff_day'])) }}</p>
            <x-chrono-help><p class="text-sm opacity-70">{{ $page->copy->text('OWN_OPEN_REVIEW_NOTE') }}</p></x-chrono-help>
            <p class="text-sm opacity-70">{{ $page->copy->text('OWN_OPEN_REVIEW_ACTION') }}</p>
            <x-chrono-help><p class="text-xs opacity-70">{{ $page->copy->text('OWN_OPEN_REVIEW_SNAPSHOT') }} <time datetime="{{ $ownOpenReview['loaded_at'] }}">{{ \App\View\ExistingUi\HumanTime::full($ownOpenReview['loaded_at']) }}</time></p></x-chrono-help>
            <ul class="space-y-2 my-3">
            @foreach ($ownOpenReview['rows'] as $row)
                <li class="text-sm">{{ $row['start_label'] ?? $page->copy->text('OWN_OPEN_REVIEW_UNKNOWN_START') }} · #{{ $row['record_id'] }}
                @if (is_string($row['record_id']) && preg_match('/\A[1-9][0-9]*\z/D', $row['record_id']) === 1 && filter_var($row['record_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false)
                    <a class="link link-primary" href="{{ 'adjustments.php?record_id='.rawurlencode($row['record_id']) }}">{{ $page->copy->text('OWN_OPEN_REVIEW_LINK') }}</a>
                @endif
                </li>
            @endforeach
            </ul>
            @if ($ownOpenReview['limited'])<p class="text-sm opacity-70">{{ $page->copy->text('OWN_OPEN_REVIEW_LIMIT') }}</p>@endif
            <a class="link text-sm" href="attendance.php">{{ $page->copy->text('OWN_OPEN_REVIEW_REFRESH') }}</a>
        </div>
    </section>
    @endif
    @if ($page->interactions->home && app()->bound('router') && app('router')->has('chrono.export-csv'))
    @include('chrono.partials.csv-period', ['copy' => $page->copy])
    @endif
    @if ($page->interactions->home)
    @include('chrono.partials.own-month-review')
    @include('chrono.partials.own-period-comparison')
    @include('chrono.partials.own-correction-decisions')
    @endif
    </dialog>
</div>
</main>
@endsection
