<div class="chrono-history-record">
    <dl class="chrono-history-technical">
        <div><dt>Eintrag</dt><dd>#{{ $item['id'] }}</dd></div>
        <div><dt>Bereich</dt><dd>{{ $item['entity'] }} #{{ $item['record_id'] }}</dd></div>
        <div><dt>Vorgang</dt><dd>{{ $item['operation'] }}</dd></div>
        <div><dt>Ausgeführt durch</dt><dd>{{ $item['actor'] }}</dd></div>
        <div><dt>Grund / Referenz</dt><dd>{{ $item['reason'] }}</dd></div>
    </dl>
    @if ($history->showRelations)
        @php($relation = $item['relation'] ?? null)
        @if ($relation === null || $relation['status'] === 'unresolved')
            <p class="text-secondary">Bezug ungeklärt.</p>
        @elseif ($relation['status'] === 'not_applicable')
            <p class="text-secondary">Für diesen Bereich kein Buchungsbezug.</p>
        @else
            <div class="d-flex flex-wrap gap-2 mb-3">
                @foreach ($relation['session_ids'] as $id)<a href="#history-session-{{ $id }}">Sitzung #{{ $id }}</a>@endforeach
                @foreach ($relation['event_ids'] as $id)<a href="#history-event-{{ $id }}">Ereignis #{{ $id }}</a>@endforeach
                @foreach ($relation['request_ids'] as $id)<a href="#history-request-{{ $id }}">Antrag #{{ $id }}</a>@endforeach
                @if ($relation['current_request_relation'])<span class="text-secondary">Heutige Antragszuordnung</span>@endif
            </div>
        @endif
    @endif
    @if ($item['presentation']['limited'])<p class="text-secondary">Werte können gekürzt sein.</p>@endif
    <details class="chrono-history-json">
        <summary>Technische Daten (JSON)</summary>
        <h3>Vorher</h3><pre>{{ $item['presentation']['before'] }}</pre>
        <h3>Nachher</h3><pre>{{ $item['presentation']['after'] }}</pre>
    </details>
</div>
