@php
    $people = $status['people'];
    $labels = [
        'all' => 'TEAM_STATUS_ALL', 'working' => 'TEAM_STATUS_WORKING', 'paused' => 'TEAM_STATUS_PAUSED',
        'absent' => 'TEAM_STATUS_ABSENT', 'unknown' => 'TEAM_STATUS_UNKNOWN',
    ];
    $icons = ['all' => 'users', 'working' => 'clock', 'paused' => 'coffee', 'absent' => 'logout', 'unknown' => 'info-circle'];
    $counts = ['all' => count($people)] + array_count_values(array_column($people, 'state'));
@endphp
<section class="card mb-4 chrono-roster" id="teamStatus" aria-labelledby="teamStatusTitle">
    <div class="card-header">
        <h2 id="teamStatusTitle" class="card-title">{{ $supervisor->text('TEAM_STATUS_TITLE') }}</h2>
        <span class="chrono-roster-time">
            {{ $supervisor->text('TEAM_STATUS_SNAPSHOT_NOTE') }}
            <time datetime="{{ $status['loaded_at'] }}">{{ \App\View\ExistingUi\HumanTime::full($status['loaded_at']) }}</time>
        </span>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-roster-refresh hidden>
            {{ $supervisor->text('TEAM_STATUS_REFRESH') }}
        </button>
    </div>
    <div class="card-body">
        @if ($people === [])
            <p class="text-secondary">{{ $supervisor->text('TEAM_STATUS_EMPTY') }}</p>
        @else
            <div class="chrono-roster-controls" hidden>
                <div class="chrono-roster-filters" role="group" aria-label="{{ $supervisor->text('TEAM_STATUS_STATE') }}">
                    @foreach ($labels as $state => $label)
                        @continue($state === 'unknown' && empty($counts[$state]))
                        <button type="button" class="chrono-roster-filter" data-roster-state="{{ $state }}"
                                aria-controls="teamRoster" aria-pressed="{{ $state === 'all' ? 'true' : 'false' }}">
                            <x-chrono-icon :name="$icons[$state]" size="20" />
                            <strong>{{ $counts[$state] ?? 0 }}</strong>
                            <span>{{ $supervisor->text($label) }}</span>
                        </button>
                    @endforeach
                </div>
                <div class="chrono-roster-toolbar">
                    <label class="chrono-roster-search">
                        <x-chrono-icon name="search" size="18" />
                        <input type="search" class="form-control" autocomplete="off" aria-controls="teamRoster"
                               aria-label="{{ $supervisor->text('TEAM_STATUS_SEARCH') }}" placeholder="{{ $supervisor->text('TEAM_STATUS_SEARCH') }}">
                    </label>
                    <span class="chrono-roster-count" role="status" data-template="{{ $supervisor->text('TEAM_STATUS_MATCHES') }}"></span>
                    <button class="btn btn-outline-secondary btn-sm" type="button" data-roster-reset hidden>{{ $supervisor->text('TEAM_STATUS_RESET') }}</button>
                </div>
            </div>
            <ul id="teamRoster" class="chrono-team-presence" aria-label="{{ $supervisor->text('TEAM_STATUS_TITLE') }}">
                @foreach ($people as $person)
                    <li data-state="{{ $person['state'] }}">
                        <span class="chrono-roster-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($person['username'], 0, 1)) }}</span>
                        <bdi>{{ $person['username'] }}</bdi>
                        <span class="chrono-presence-label" data-presence="{{ $person['state'] }}">{{ $supervisor->text($labels[$person['state']] ?? 'TEAM_STATUS_UNKNOWN') }}</span>
                    </li>
                @endforeach
            </ul>
            <p class="chrono-roster-empty" hidden>{{ $supervisor->text('TEAM_STATUS_NO_MATCH') }}</p>
        @endif
    </div>
</section>
<script @if ($page->cspNonce !== null) nonce="{{ $page->cspNonce }}" @endif>
(() => {
    const roster = document.getElementById('teamStatus');
    const refresh = roster.querySelector('[data-roster-refresh]');
    refresh.addEventListener('click', () => window.location.reload());
    refresh.hidden = false;

    const controls = roster.querySelector('.chrono-roster-controls');
    if (!controls) return;
    const search = controls.querySelector('input');
    const filters = controls.querySelectorAll('[data-roster-state]');
    const reset = controls.querySelector('[data-roster-reset]');
    const count = controls.querySelector('.chrono-roster-count');
    const empty = roster.querySelector('.chrono-roster-empty');
    const normalize = value => value.trim().normalize('NFC').toLocaleLowerCase(document.documentElement.lang);
    const people = [...roster.querySelectorAll('#teamRoster li')].map(row => ({
        row, name: normalize(row.querySelector('bdi').textContent)
    }));
    let state = 'all';
    function update() {
        const query = normalize(search.value);
        let matches = 0;
        for (const {row, name} of people) {
            row.hidden = (state !== 'all' && state !== row.dataset.state) || !name.includes(query);
            if (!row.hidden) matches++;
        }
        for (const button of filters) {
            button.setAttribute('aria-pressed', String(button.dataset.rosterState === state));
        }
        reset.hidden = !query && state === 'all';
        count.textContent = count.dataset.template.replace('%d', matches).replace('%d', people.length);
        empty.hidden = matches > 0;
    }
    search.addEventListener('input', update);
    for (const button of filters) {
        button.addEventListener('click', () => {
            state = button.dataset.rosterState;
            update();
        });
    }
    reset.addEventListener('click', () => {
        search.value = '';
        state = 'all';
        update();
        search.focus();
    });
    controls.hidden = false;
    update();
})();
</script>
