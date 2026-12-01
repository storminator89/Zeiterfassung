@extends('chrono.layouts.app')

@section('content')
<main class="container mx-auto px-4 py-8 chrono-page">
    <header class="chrono-page-intro chrono-page-banner"><h1 class="page-title">{{ $coverageLabels['title'] }}</h1><x-chrono-page-art name="team" /></header>
    @if ($coverageError)<div class="alert alert-danger" role="alert">{{ $coverageError }}</div>@endif
    @if ($coverageSaved)<div class="alert alert-success" role="status">{{ $coverageLabels['saved'] }}</div>@endif
    @if ($coverage !== null && $coverage['selected'] === null)
        <p>{{ $coverageLabels['empty'] }}</p>
    @elseif ($coverage !== null)
        @php($teamId = $coverage['selected']['id'])
        @php($coverageUrl = static fn(string $date) => 'coverage.php?'.http_build_query(['team' => $teamId, 'date' => $date]))
        <section class="card mb-4">
            <div class="card-body">
                <form method="get" action="coverage.php" class="row g-2 align-items-end">
                    <div class="col-12 col-sm-5"><label for="coverage-team" class="form-label">{{ $coverageLabels['team'] }}</label>
                        <select id="coverage-team" name="team" class="form-select">
                            @foreach ($coverage['teams'] as $team)<option value="{{ $team['id'] }}" @selected($team['id'] === $teamId)>{{ $team['name'] }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-8 col-sm-4"><label for="coverage-date" class="form-label">{{ $coverageLabels['date'] }}</label>
                        <input id="coverage-date" name="date" type="date" value="{{ $coverage['from'] }}" required class="form-control">
                    </div>
                    <div class="col-auto"><button type="submit" class="btn btn-primary">{{ $coverageLabels['show'] }}</button></div>
                </form>
            </div>
        </section>
        @php($understaffedDays = array_filter($coverage['days'], static fn ($day) => $day['shortfall']))
        @if ($understaffedDays !== [])
            <div class="chrono-coverage-warning mb-3">
                <strong class="chrono-coverage-warning-count">{{ count($understaffedDays) }}</strong>
                <div>
                    <strong>{{ $coverageLabels['shortfall'] }}</strong>
                    <div class="d-flex flex-wrap gap-2">
                        @foreach ($understaffedDays as $day)
                            <a href="#coverage-{{ $day['date'] }}"><time datetime="{{ $day['date'] }}">{{ (new \DateTimeImmutable($day['date']))->format('d.m.Y') }}</time></a>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif
        <section class="card mb-4" aria-labelledby="coverage-week-heading">
            <div class="card-body">
                <div class="d-flex align-items-center gap-2 mb-3"><h2 id="coverage-week-heading" class="card-title mb-0">{{ $coverageLabels['week'] }}</h2><x-chrono-help><p>{{ $coverageLabels['note'] }}</p></x-chrono-help></div>
                <nav aria-label="{{ $coverageLabels['week'] }}" class="d-flex flex-wrap gap-2">
                    @foreach (['previous','today','next'] as $key)
                        <a class="btn btn-outline-secondary" href="{{ $coverageUrl($coverage[$key]) }}">{{ $coverageLabels[$key === 'today' ? 'current' : $key] }}</a>
                    @endforeach
                </nav>
            </div>
            <div class="table-responsive">
                <table class="table table-vcenter mb-0 chrono-data-table chrono-sticky-table" aria-labelledby="coverage-week-heading">
                    <thead><tr>@foreach (['date','remaining','minimum','scheduled','confirmed','pending'] as $field)<th scope="col" @class(['chrono-table-primary' => $field === 'remaining', 'text-end' => !in_array($field, ['date', 'remaining'], true)])>{{ $coverageLabels[$field] }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach ($coverage['days'] as $day)
                            @php($dayLabel = new \DateTimeImmutable($day['date']))
                            <tr id="coverage-{{ $day['date'] }}" @class(['chrono-row-warning' => $day['shortfall'] || !$day['complete']])>
                                <th scope="row"><time datetime="{{ $day['date'] }}">{{ $coverageLabels['weekdays'][(int) $dayLabel->format('N')] }}, {{ $dayLabel->format('d.m.Y') }}</time></th>
                                <td class="chrono-table-primary"><strong class="chrono-table-value">{{ $day['remaining'] ?? '—' }}</strong>
                                    @if ($day['shortfall'])<span class="chrono-table-tag">{{ $coverageLabels['shortfall'] }}</span>@endif
                                    @if (!$day['complete'])<span class="chrono-table-tag">{{ $coverageLabels['incomplete'] }}</span>@endif
                                </td>
                                <td class="text-end">{{ $day['minimum'] ?? '—' }}</td>
                                <td class="text-end">{{ $day['scheduled'] }}</td>
                                <td class="text-end">{{ $day['confirmed_absent'] ?? '—' }}</td>
                                <td @class(['text-end', 'fw-bold' => $day['pending'] > 0])>{{ $day['pending'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
        @if ($coverage['settings'] !== null)
            <section class="card">
                <div class="card-body">
                    <div class="d-flex align-items-center gap-2 mb-3"><h2 class="card-title mb-0">{{ $coverageLabels['settings'] }}</h2><x-chrono-help><p>{{ $coverageLabels['settings_note'] }}</p></x-chrono-help></div>
                    <form method="post" action="{{ $coverageUrl($coverage['from']) }}">
                        @csrf
                        <input type="hidden" name="department_id" value="{{ $teamId }}">
                        <input type="hidden" name="version" value="{{ $coverage['settings']['version'] }}">
                        <div class="row g-2">
                            @foreach ($coverage['settings']['minimums'] as $weekday => $minimum)
                                <div class="col-6 col-sm-4 col-lg-auto">
                                    <label for="coverage-minimum-{{ $weekday }}" class="form-label">{{ $coverageLabels['weekdays'][$weekday] }}</label>
                                    <input id="coverage-minimum-{{ $weekday }}" name="minimum[{{ $weekday }}]" type="number" min="0" max="10000" step="1" value="{{ $minimum ?? '' }}" class="form-control">
                                </div>
                            @endforeach
                        </div>
                        <label for="coverage-reason" class="form-label mt-3">{{ $coverageLabels['reason'] }}</label>
                        <input id="coverage-reason" name="reason" required maxlength="1000" class="form-control mb-3">
                        <button type="submit" class="btn btn-primary">{{ $coverageLabels['save'] }}</button>
                    </form>
                </div>
            </section>
        @endif
    @endif
</main>
@endsection
