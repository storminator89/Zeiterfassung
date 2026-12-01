@extends('chrono.layouts.app')

@section('content')
@php
    $duration = static function (?int $minutes): string {
        if ($minutes === null) {
            return '—';
        }
        $absolute = abs($minutes);
        return ($minutes < 0 ? '−' : '').sprintf('%02d:%02d', intdiv($absolute, 60), $absolute % 60);
    };
@endphp
<div class="container mx-auto px-4 py-8">
    <header class="page-header mb-4 d-flex flex-wrap gap-3 justify-content-between align-items-center">
        <h1 class="page-title"><x-chrono-icon name="clock" size="24" /> {{ $copy['title'] }}</h1>
        <a href="dashboard.php" class="btn btn-outline-secondary">{{ $copy['dashboard'] }}</a>
    </header>
    <section class="card mb-4">
        <div class="card-body">
            <p>{{ $copy['scope'] }}</p>
            @if (app('router')->has('chrono.contract-account'))
                <p><a href="contract_account.php">{{ $copy['terms_title'] }}</a></p>
            @endif
            @if ($previewError !== null)
                <p class="alert alert-warning" role="alert">{{ $previewError }}</p>
            @endif
            @if ($balanceEnabled)
                <form method="post" action="contract_time_preview.php" class="row g-3 align-items-end mb-4">
                    @csrf
                    <input type="hidden" name="use_opening" value="1">
                    <div class="col-sm-6 col-lg-3">
                        <label class="form-label" for="account-month">{{ $copy['month'] }}</label>
                        <input class="form-control" type="month" id="account-month" name="month" value="{{ $accountMonth }}" placeholder="YYYY-MM" required>
                    </div>
                    <div class="col-auto"><button class="btn btn-primary" type="submit">{{ $copy['calculate_saved'] }}</button></div>
                </form>
                <details @if ($showManual) open @endif>
                    <summary class="mb-3">{{ $copy['manual_preview'] }}</summary>
            @endif
            <form method="post" action="contract_time_preview.php" class="row g-3">
                @csrf
                <div class="col-sm-6 col-lg-3">
                    <label class="form-label" for="preview-month">{{ $copy['month'] }}</label>
                    <input class="form-control" type="month" id="preview-month" name="month" value="{{ $form['month'] }}" placeholder="YYYY-MM" required>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <label class="form-label" for="preview-from">{{ $copy['from'] }}</label>
                    <input class="form-control" type="date" id="preview-from" name="employed_from" value="{{ $form['employed_from'] }}" required>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <label class="form-label" for="preview-through">{{ $copy['through'] }}</label>
                    <input class="form-control" type="date" id="preview-through" name="employed_through" value="{{ $form['employed_through'] }}" aria-describedby="preview-through-hint">
                    <div class="form-hint" id="preview-through-hint">{{ $copy['through_hint'] }}</div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <label class="form-label" for="preview-opening">{{ $copy['opening'] }}</label>
                    <input class="form-control" type="text" id="preview-opening" name="opening" value="{{ $form['opening'] }}" placeholder="00:00" maxlength="10" aria-describedby="preview-opening-hint" required>
                    <div class="form-hint" id="preview-opening-hint">{{ $copy['opening_hint'] }}</div>
                </div>
                <div class="col-12"><button class="btn btn-primary" type="submit">{{ $copy['calculate'] }}</button></div>
            </form>
            @if ($balanceEnabled)</details>@endif
        </div>
    </section>
    @if ($preview !== null)
        <section class="card mb-4" aria-labelledby="preview-totals">
            <div class="card-body">
                <h2 class="card-title" id="preview-totals">{{ $copy['result'] }} · {{ $previewMonth }}</h2>
                @if ($openingOn !== null)
                    <p>{{ $copy['opening_on'] }} <time datetime="{{ $openingOn }}">{{ $openingOn }}</time></p>
                @endif
                @if ($preview['carry_blocked_on'] !== null)
                    @php($blockingMonth = substr($preview['carry_blocked_on'], 0, 7))
                    <p role="status">{{ $copy['carry_blocked'] }} <time datetime="{{ $preview['carry_blocked_on'] }}">{{ $preview['carry_blocked_on'] }}</time></p>
                    <form method="post" action="contract_time_preview.php" class="mb-3">
                        @csrf
                        <input type="hidden" name="use_opening" value="1">
                        <button class="btn btn-outline-secondary" type="submit" name="month" value="{{ $blockingMonth }}">{{ $copy['show_blocked_month'] }}</button>
                    </form>
                @endif
                @if ($preview['outside_account'])
                    <p class="mb-0">{{ $copy['outside_account'] }}</p>
                @elseif ($preview['assessed'] === 0)
                    <p class="mb-0">{{ $copy['no_elapsed'] }}</p>
                    @if ($preview['automatic'] && $preview['opening'] !== null)
                        <p class="mt-2 mb-0">{{ $copy['carry_in'] }} <strong>{{ $duration($preview['opening']) }}</strong></p>
                    @endif
                @elseif ($preview['unresolved'] > 0)
                    <p role="status">{{ $copy['blocked'] }}</p>
                    <div class="d-flex flex-wrap gap-3">
                        <a href="adjustments.php">{{ $copy['corrections'] }}</a>
                        @if (app('router')->has('chrono.vacation'))<a href="vacation.php">{{ $copy['vacation'] }}</a>@endif
                    </div>
                @else
                    <dl class="row g-3 mb-0">
                        @foreach (['opening' => $preview['opening'], ...$preview['totals'], 'balance' => $preview['balance']] as $key => $value)
                            <div class="col-6 col-md">
                                <dt>{{ $copy[$key === 'opening' && $preview['automatic'] ? 'carry_in' : $key] }}</dt>
                                <dd class="h2 mb-0">{{ $duration($value) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </div>
        </section>
        @if ($preview['days'] !== [])
            @php($minuteColumns = $preview['automatic'] ? ['target', 'work', 'credit', 'balance_adjustment', 'delta'] : ['target', 'work', 'credit', 'delta'])
            <section class="card" aria-labelledby="preview-days">
                <div class="card-header"><h2 class="card-title" id="preview-days">{{ $copy['days'] }}</h2></div>
                <div class="table-responsive">
                    <table class="table table-vcenter mb-0" aria-labelledby="preview-days">
                        <thead><tr>@foreach (['date', ...$minuteColumns, 'state'] as $key)<th scope="col">{{ $copy[$key] }}</th>@endforeach</tr></thead>
                        <tbody>
                            @foreach ($preview['days'] as $day)
                                <tr>
                                    <th scope="row"><time datetime="{{ $day['date'] }}">{{ $day['date'] }}</time></th>
                                    @foreach ($minuteColumns as $key)<td>{{ $duration($day[$key]) }}</td>@endforeach
                                    <td>
                                        @if ($day['issues'] === [])
                                            {{ $copy[$day['state']] }}
                                        @else
                                            {{ implode(' · ', array_map(static fn (string $issue): string => $copy[$issue], $day['issues'])) }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    @endif
</div>
@endsection
