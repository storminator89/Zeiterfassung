<form id="record-filters" role="search" aria-labelledby="record-search-title" aria-controls="timeRecordsContainer" autocomplete="off" hidden>
    <div class="chrono-record-filter-heading">
        <h2 id="record-search-title">{{ $page->copy->text('UI_MY_RECORDS') }}</h2>
        <button type="button" class="btn btn-sm btn-ghost-secondary" data-record-reset hidden>Zurücksetzen</button>
    </div>
    <div class="chrono-record-filter-fields">
        <div class="chrono-record-search">
            <label class="sr-only" for="record-search">Notiz, Ort oder Abwesenheit suchen</label>
            <x-chrono-icon name="search" size="18" />
            <input id="record-search" type="search" class="form-control" maxlength="100" placeholder="Notiz oder Ort suchen">
        </div>
        <div>
            <label class="sr-only" for="record-period">Zeitraum</label>
            <select id="record-period" class="form-select">
                <option value="">Alle Zeiten</option>
                <option value="today">Heute</option>
                <option value="week">Diese Woche</option>
                <option value="month">Dieser Monat</option>
                <option value="previous">Letzter Monat</option>
                <option value="custom">Von … bis …</option>
            </select>
        </div>
        <div>
            <label class="sr-only" for="record-kind">Buchungsart</label>
            <select id="record-kind" class="form-select">
                <option value="">Alle Arten</option>
                @foreach (\App\View\ExistingUi\TimeRecordFilter::KINDS as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="chrono-record-dates" data-record-dates hidden>
            <div><label for="record-from">Von</label><input id="record-from" type="date" min="0001-01-01" max="9999-12-31" class="form-control" required disabled></div>
            <div><label for="record-to">Bis</label><input id="record-to" type="date" min="0001-01-01" max="9999-12-31" class="form-control" required disabled></div>
        </div>
        <button type="submit" class="btn btn-primary">Suchen</button>
    </div>
</form>
