@extends('chrono.layouts.app')

@section('content')
<main class="container mx-auto px-4 py-8 chrono-page">
    <header class="chrono-page-intro chrono-page-banner">
        <div class="d-flex align-items-center gap-2">
            <h1 class="page-title"><x-chrono-icon name="history" size="24" /> Verlauf</h1>
            <x-chrono-help label="Was der Verlauf zeigt"><p>Änderungen mit Zeitpunkt, Person und Vorher-/Nachher-Werten. Altbestand ab Upgrade.</p></x-chrono-help>
        </div>
        <x-chrono-page-art name="review" />
    </header>
    @php
        $historyFilters = array_filter(
            array_diff_key($history->values, ['before' => true]),
            static fn ($value) => $value !== '',
        );
        $historyResetUrl = $history->showRelations ? 'history.php?relations=1' : 'history.php';
    @endphp
    @if (!$history->errors && !$history->entries)
        <x-chrono-empty-state art="history-empty" message="Keine sichtbaren Einträge für diese Filter.">
            @if ($historyFilters)<a class="btn btn-outline-secondary btn-sm" href="{{ $historyResetUrl }}">Filter zurücksetzen</a>@endif
        </x-chrono-empty-state>
    @endif
    <details id="history-filters" class="chrono-disclosure mb-6" @if($history->errors) open @endif>
        <summary><x-chrono-icon name="filter" size="20" /> Verlauf filtern @if ($historyFilters)<span class="text-secondary">({{ count($historyFilters) }})</span>@endif</summary>
        <div>
        <form method="get" action="history.php">
            @if ($history->showRelations)<input type="hidden" name="relations" value="1">@endif
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">

                <div><label class="block text-sm font-semibold mt-4 mb-2" for="history_from">Änderung von (optional)</label><input class="input input-bordered w-full form-control" type="date" id="history_from" name="from" value="{{ $history->values['from'] }}"></div>
                <div><label class="block text-sm font-semibold mt-4 mb-2" for="history_to">Änderung bis einschließlich (optional)</label><input class="input input-bordered w-full form-control" type="date" id="history_to" name="to" value="{{ $history->values['to'] }}"></div>
                <div><label class="block text-sm font-semibold mt-4 mb-2" for="history_operation">Vorgang (optional)</label><select class="select select-bordered w-full form-select" id="history_operation" name="operation"><option value="">Alle Vorgänge</option>@foreach ($history->operations as $operation => $label)<option value="{{ $operation }}" @if (($history->values['operation'] ?? '') === $operation) selected @endif>{{ strtr($label, ['Übernahmestand'=>'Ausgangsstand','Aufnahmewege'=>'Neue Benutzerkonten','Kontostammdaten'=>'Profil','Arbeitsintervall'=>'Arbeitszeit','Pausenintervall'=>'Pause','API-Betriebsfreigabe'=>'API-Zugriff','LDAP-Konfiguration (redigiert)'=>'Verzeichnis-Einstellungen']) }}</option>@endforeach</select></div>
            </div>
            <x-chrono-help><p class="text-sm opacity-70 mt-3">Zeitraum der Änderung in Berliner Ortszeit. Filter gelten gemeinsam.</p></x-chrono-help>
            <details class="mt-4" @if ($history->values['entity'] !== '' || $history->values['record_id'] !== '' || $history->values['request_id'] !== '' || $history->values['user_id'] !== '') open @endif><summary>Weitere Filter</summary>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6"><div><label class="block text-sm font-semibold mt-4 mb-2" for="history_user">Person-ID (optional)</label><input class="input input-bordered w-full form-control" type="number" min="1" step="1" id="history_user" name="user_id" value="{{ $history->values['user_id'] }}"></div>
                    <div><label class="block text-sm font-semibold mt-4 mb-2" for="history_entity">Bereich (optional)</label><select class="select select-bordered w-full form-select" id="history_entity" name="entity"><option value="">Alle Bereiche</option>@foreach ($history->entities as $entity => $label)<option value="{{ $entity }}" @if ($history->values['entity'] === $entity) selected @endif>{{ strtr($label, ['Übernahmestand'=>'Ausgangsstand','Aufnahmewege'=>'Neue Benutzerkonten','Kontostammdaten'=>'Profil','Arbeitsintervall'=>'Arbeitszeit','Pausenintervall'=>'Pause','API-Betriebsfreigabe'=>'API-Zugriff','LDAP-Konfiguration (redigiert)'=>'Verzeichnis-Einstellungen']) }}</option>@endforeach</select></div>
                    <div><label class="block text-sm font-semibold mt-4 mb-2" for="history_record">Datensatz-ID im Bereich (optional)</label><input class="input input-bordered w-full form-control" type="number" min="1" step="1" id="history_record" name="record_id" value="{{ $history->values['record_id'] }}"></div>
                    <div><label class="block text-sm font-semibold mt-4 mb-2" for="history_request">Korrekturantrags-ID (optional)</label><input class="input input-bordered w-full form-control" type="number" min="1" step="1" id="history_request" name="request_id" value="{{ $history->values['request_id'] }}"></div>
                </div>
                <x-chrono-help><p class="text-sm opacity-70 mt-3">Mit der Antrags-ID findest du Änderungen am Antrag.</p></x-chrono-help>
            </details>
            <div class="flex flex-wrap gap-3 mt-5"><button class="btn btn-primary">Filtern</button><a class="btn btn-outline-secondary" href="{{ $historyResetUrl }}">Filter zurücksetzen</a></div>
        </form>
    </div></details>
    @if ($history->errors)
    <div class="alert alert-error mb-6" role="alert"><ul>@foreach ($history->errors as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if ($history->newestUrl !== null)<p class="mb-6"><a href="{{ $history->newestUrl }}">Neueste Treffer mit diesen Filtern</a></p>@endif
    <details class="chrono-history-tools mb-4"><summary>Weitere Optionen</summary><div class="flex flex-wrap gap-3 mt-3">    @if ($history->relationsUrl !== null)<p class="mb-2"><a class="btn btn-outline-secondary" href="{{ $history->relationsUrl }}">{{ $history->showRelations ? 'Bezüge ausblenden' : 'Verknüpfte Buchungen' }}</a></p>@endif
    @if ($history->exportUrl !== null)<p class="mb-2"><a class="btn btn-outline-secondary" href="{{ $history->exportUrl }}">Daten exportieren (JSON)</a></p>@endif
    @if ($history->correlatedExportUrl !== null)<x-chrono-help><p class="mb-2"><a class="btn btn-outline-secondary" href="{{ $history->correlatedExportUrl }}">Bezüge dieser Treffer als JSON (begrenzt)</a><span class="block text-sm opacity-70 mt-2">Zugehörige Referenzen können außerhalb der Ankerfilter liegen. Aktuelle gespeicherte Beziehungen, keine verursachenden Ereigniszuweisungen oder vollständige Historie.</span></p></x-chrono-help>@endif
</div></details>
    @php
        $activities = [];
        foreach ($history->entries as $entry) {
            $key = 'entry:'.$entry['id'];
            if (preg_match('/^Stempelereignis (start|end|pause_start|pause_end) \/ [a-f0-9-]{36}$/i', $entry['reason'])) {
                $key = 'event:'.$entry['actor'].':'.$entry['reason'];
            }
            $activities[$key][] = $entry;
        }
        $activityDays = collect($activities)->groupBy(static fn (array $activity) => substr($activity[0]['occurred_at'], 0, 10));
    @endphp
    @foreach ($activityDays as $day => $dayActivities)
        <section class="chrono-history-day" aria-labelledby="history-day-{{ $day }}">
            <h2 id="history-day-{{ $day }}"><time datetime="{{ $day }}">{{ \App\View\ExistingUi\HumanTime::day($day) }}</time></h2>
            <div class="chrono-history-feed">
                @foreach ($dayActivities as $activity)
                    @php
                        $entry = $activity[0];
                        $operation = strtoupper($entry['operation']);
                        $verb = match ($operation) {
                            'INSERT' => 'angelegt', 'UPDATE' => 'geändert', 'DELETE' => 'entfernt',
                            'BASELINE' => 'übernommen', default => $entry['operation'],
                        };
                        $title = $entry['entity'].' '.$verb;
                        $icon = match ($operation) {
                            'INSERT' => 'plus', 'UPDATE' => 'pencil', 'DELETE' => 'list-details', default => 'history',
                        };
                        if (preg_match('/^Stempelereignis (start|end|pause_start|pause_end)\s*\//', $entry['reason'], $eventMatch)) {
                            [$title, $icon] = [
                                'start' => ['Eingestempelt', 'login'], 'end' => ['Ausgestempelt', 'logout'],
                                'pause_start' => ['Pause begonnen', 'coffee'], 'pause_end' => ['Pause beendet', 'clock'],
                            ][$eventMatch[1]];
                        }
                        $comparisons = array_filter($activity, static fn (array $item) => $item['presentation']['rows'] !== []);
                        $available = array_column(array_column($activity, 'presentation'), 'available');
                    @endphp
                    <details class="chrono-history-entry">
                        <summary class="chrono-history-summary">
                            <span class="chrono-history-mark"><x-chrono-icon :name="$icon" size="20" /></span>
                            <span class="chrono-history-summary-label">
                                <strong>{{ $title }}</strong>
                                <span>{{ \App\View\ExistingUi\HistoryPage::actorLabel($entry['actor'], $page->userId, $page->username) }}</span>
                            </span>
                            <time datetime="{{ $entry['occurred_at'] }}">{{ \App\View\ExistingUi\HumanTime::clock($entry['occurred_at']) }}</time>
                            <x-chrono-icon name="chevron-down" size="18" />
                        </summary>
                        <div class="chrono-history-entry-body">
                            @if ($comparisons)
                                <table class="table chrono-data-table chrono-history-comparison">
                                    <thead><tr><th scope="col">Feld</th><th scope="col">Vorher</th><th scope="col" class="chrono-table-primary">Nachher</th></tr></thead>
                                    <tbody>
                                        @foreach ($comparisons as $item)
                                            @foreach ($item['presentation']['rows'] as $change)
                                                <tr>
                                                    <th scope="row">
                                                        {{ str_replace(' (Unixsekunden)', '', $change['field']) }}
                                                        @if (count($comparisons) > 1)<small>{{ $item['entity'] }} #{{ $item['record_id'] }}</small>@endif
                                                    </th>
                                                    <td>{{ \App\View\ExistingUi\HistoryPage::comparisonValue($change['field'], $change['before']) }}</td>
                                                    <td class="chrono-table-primary">{{ \App\View\ExistingUi\HistoryPage::comparisonValue($change['field'], $change['after']) }}</td>
                                                </tr>
                                            @endforeach
                                        @endforeach
                                    </tbody>
                                </table>
                            @else
                                <p class="chrono-history-comparison-note">{{ in_array(false, $available, true) ? 'Vergleich nicht verfügbar.' : 'Keine sichtbaren Feldänderungen.' }}</p>
                            @endif
                            <details class="chrono-history-record-details">
                                <summary>Eintragsdetails</summary>
                                @foreach ($activity as $item)
                                    @include('chrono.partials.history-entry-technical', ['item' => $item])
                                @endforeach
                            </details>
                        </div>
                    </details>
                @endforeach
            </div>
        </section>
    @endforeach
    @if ($history->relations !== null)
    <section class="card bg-base-100 shadow-xl p-6 mb-6" aria-labelledby="history-relations-title">
        <h2 class="text-xl font-semibold mb-4" id="history-relations-title">Bezüge dieser Treffer</h2>
        <x-chrono-help><p class="text-sm mb-4">Gespeicherte Bezüge können außerhalb des Filters liegen.</p></x-chrono-help>
        @if (in_array(true, $history->relations['truncated'], true))<p class="alert alert-warning mb-4" role="status">Bezüge gekürzt; fehlende Zuordnungen bleiben ungeklärt.</p>@endif
        @if (! $history->relations['sessions'] && ! $history->relations['events'] && ! $history->relations['requests'])<p role="status">Keine darstellbaren Bezüge. Das belegt nicht, dass keine weiteren bestehen.</p>@endif
        @if ($history->relations['sessions'])
        <details class="mb-4" open><summary>Sitzungen</summary><div class="overflow-x-auto"><table class="table chrono-data-table w-full"><thead><tr><th scope="col">Sitzung</th><th scope="col">Buchung</th></tr></thead><tbody>
            @foreach ($history->relations['sessions'] as $row)<tr id="history-session-{{ $row['id'] }}"><th scope="row">#{{ $row['id'] }}</th><td>#{{ $row['record_id'] }}</td></tr>@endforeach
        </tbody></table></div></details>
        @endif
        @if ($history->relations['events'])
        <details class="mb-4" open><summary>Ereignisse</summary><div class="overflow-x-auto"><table class="table chrono-data-table w-full"><thead><tr><th scope="col">Ereignis</th><th scope="col">Art / Zeitpunkt</th><th scope="col">Sitzung</th></tr></thead><tbody>
            @foreach ($history->relations['events'] as $row)<tr id="history-event-{{ $row['id'] }}"><th scope="row">#{{ $row['id'] }}<code class="block break-all">{{ $row['event_id'] }}</code></th><td>{{ $row['kind_label'] }}<span class="block">{{ $row['received_label'] }}</span></td><td><a class="link" href="#history-session-{{ $row['session_id'] }}">#{{ $row['session_id'] }}</a></td></tr>@endforeach
        </tbody></table></div></details>
        @endif
        @if ($history->relations['requests'])
        <details open><summary>Korrekturanträge</summary><div class="overflow-x-auto"><table class="table chrono-data-table w-full"><thead><tr><th scope="col">Antrag</th><th scope="col">Buchung</th><th scope="col">Status / Art</th></tr></thead><tbody>
            @foreach ($history->relations['requests'] as $row)<tr id="history-request-{{ $row['id'] }}"><th scope="row">#{{ $row['id'] }}</th><td>{{ $row['record_id'] === null ? 'ungeklärt' : '#'.$row['record_id'] }}</td><td>{{ ['pending' => 'Offen', 'approved' => 'Freigegeben', 'rejected' => 'Abgelehnt', 'withdrawn' => 'Zurückgenommen'][$row['status']] }} · {{ $row['cancel'] ? 'Storno' : 'Korrektur' }}</td></tr>@endforeach
        </tbody></table></div></details>
        @endif
    </section>
    @endif
    @if ($history->olderUrl !== null)<a href="{{ $history->olderUrl }}">Ältere Einträge</a>@endif
</main>
@endsection
