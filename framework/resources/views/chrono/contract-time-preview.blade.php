@extends('chrono.layouts.app')

@section('content')
@php
    $duration = static function (?int $minutes, bool $signed = false): string {
        if ($minutes === null) {
            return '—';
        }
        $absolute = abs($minutes);
        $sign = $minutes < 0 ? '−' : ($signed && $minutes > 0 ? '+' : '');
        return $sign.sprintf('%02d:%02d', intdiv($absolute, 60), $absolute % 60);
    };
    $dateLabel = static fn (string $date): string => $page->copy->language === 'de'
        ? substr($date, 8, 2).'.'.substr($date, 5, 2).'.'.substr($date, 0, 4)
        : $date;
@endphp
<main class="container chrono-page">
    <header class="chrono-page-intro chrono-page-banner chrono-banner-time chrono-contract-intro">
        <h1 class="page-title"><x-chrono-icon name="clock" size="24" /> {{ $copy['title'] }}</h1>
        @if (app('router')->has('chrono.contract-account'))
            <a href="contract_account.php" class="btn btn-outline-secondary">
                <x-chrono-icon name="briefcase" size="18" /> {{ $copy['terms_title'] }}
            </a>
        @endif
        <x-chrono-page-art name="time" />
    </header>

    @if ($previewError !== null)
        <p class="alert alert-warning mb-3" role="alert">{{ $previewError }}</p>
    @endif
    <section class="card mb-3">
        <div class="card-body py-3">
            @if ($balanceEnabled)
                <form method="post" action="contract_time_preview.php" class="row g-2 align-items-end" aria-label="{{ $copy['saved_preview'] }}">
                    @csrf
                    <input type="hidden" name="use_opening" value="1">
                    <div class="col-7 col-sm-auto">
                        <label class="form-label" for="account-month">{{ $copy['month'] }}</label>
                        <input class="form-control" type="month" id="account-month" name="month" value="{{ $accountMonth }}" placeholder="YYYY-MM" required>
                    </div>
                    <div class="col-auto"><button class="btn btn-primary" type="submit">{{ $copy['calculate'] }}</button></div>
                </form>
                <details class="mt-3" @if ($showManual) open @endif>
                    <summary class="text-primary">{{ $copy['manual_preview'] }}</summary>
            @endif
            <form method="post" action="contract_time_preview.php" class="row g-3 align-items-end @if ($balanceEnabled) mt-1 @endif" aria-label="{{ $copy['manual_preview'] }}">
                @csrf
                <div class="col-sm-6 col-lg">
                    <label class="form-label" for="preview-month">{{ $copy['month'] }}</label>
                    <input class="form-control" type="month" id="preview-month" name="month" value="{{ $form['month'] }}" placeholder="YYYY-MM" required>
                </div>
                <div class="col-sm-6 col-lg">
                    <label class="form-label" for="preview-from">{{ $copy['from'] }}</label>
                    <input class="form-control" type="date" id="preview-from" name="employed_from" value="{{ $form['employed_from'] }}" required>
                </div>
                <div class="col-sm-6 col-lg">
                    <label class="form-label" for="preview-through">{{ $copy['through'] }} <span class="text-secondary">({{ $copy['optional'] }})</span></label>
                    <input class="form-control" type="date" id="preview-through" name="employed_through" value="{{ $form['employed_through'] }}">
                </div>
                <div class="col-sm-6 col-lg">
                    <label class="form-label" for="preview-opening">{{ $copy['opening'] }} <span class="text-secondary">(hh:mm)</span></label>
                    <input class="form-control" type="text" id="preview-opening" name="opening" value="{{ $form['opening'] }}" placeholder="00:00" maxlength="10" required>
                </div>
                <div class="col-auto"><button class="btn {{ $balanceEnabled ? 'btn-outline-primary' : 'btn-primary' }}" type="submit">{{ $copy['calculate'] }}</button></div>
            </form>
            @if ($balanceEnabled)</details>@endif
        </div>
    </section>

    @if ($preview !== null)
        <section class="card mb-3" aria-labelledby="preview-totals">
            <div class="chrono-metric chrono-result-heading {{ $preview['balance'] !== null ? 'chrono-metric-featured' : '' }}">
                <div>
                    <h2 class="chrono-result-title" id="preview-totals">{{ $copy['result'] }} <time datetime="{{ $previewMonth }}">{{ $previewMonth }}</time></h2>
                    @if ($openingOn !== null)
                        <span class="chrono-result-date">{{ $copy['opening_on'] }} <time datetime="{{ $openingOn }}">{{ $dateLabel($openingOn) }}</time></span>
                    @endif
                </div>
                <dl class="mb-0 chrono-result-balance">
                    <dt class="chrono-metric-label">{{ $copy['balance'] }}</dt>
                    <dd class="chrono-metric-value">{{ $duration($preview['balance'], signed: true) }}</dd>
                </dl>
            </div>
            <div class="card-body py-3">
                @if ($preview['carry_blocked_on'] !== null)
                    @php($blockingMonth = substr($preview['carry_blocked_on'], 0, 7))
                    <form method="post" action="contract_time_preview.php" class="alert alert-warning mb-3 d-flex align-items-center justify-content-between flex-wrap gap-2">
                        @csrf
                        <input type="hidden" name="use_opening" value="1">
                        <span role="status"><strong>{{ $copy['carry_blocked'] }}</strong> · <time datetime="{{ $preview['carry_blocked_on'] }}">{{ $dateLabel($preview['carry_blocked_on']) }}</time></span>
                        <button class="btn btn-outline-secondary btn-sm" type="submit" name="month" value="{{ $blockingMonth }}">{{ $copy['show_blocked_month'] }}</button>
                    </form>
                @endif
                @if ($preview['outside_account'])
                    <p class="mb-0 text-secondary">{{ $copy['outside_account'] }}</p>
                @elseif ($preview['assessed'] === 0)
                    <p class="mb-0 text-secondary">{{ $copy['no_elapsed'] }}</p>
                    @if ($preview['automatic'] && $preview['opening'] !== null)
                        <p class="mt-2 mb-0">{{ $copy['carry_in'] }} <strong>{{ $duration($preview['opening'], signed: true) }}</strong></p>
                    @endif
                @elseif ($preview['unresolved'] > 0)
                    <div class="alert alert-warning mb-0 d-flex flex-wrap align-items-center gap-3" role="status">
                        <strong>{{ $copy['blocked'] }}</strong>
                        <a href="adjustments.php" class="alert-link">{{ $copy['corrections'] }}</a>
                        @if (app('router')->has('chrono.vacation'))<a href="vacation.php" class="alert-link">{{ $copy['vacation'] }}</a>@endif
                    </div>
                @else
                    <dl class="chrono-metric-grid chrono-summary-metrics mb-0">
                        @foreach (['opening' => $preview['opening'], ...$preview['totals']] as $key => $value)
                            <div class="chrono-metric">
                                <dt class="chrono-metric-label">{{ $copy[$key === 'opening' && $preview['automatic'] ? 'carry_in' : $key] }}</dt>
                                <dd class="chrono-metric-value">{{ $duration($value, signed: in_array($key, ['opening', 'balance_adjustment'], true)) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </div>
        </section>

        @if ($preview['days'] !== [])
            @php($minuteColumns = $preview['automatic'] ? ['delta', 'target', 'work', 'credit', 'balance_adjustment'] : ['delta', 'target', 'work', 'credit'])
            <section class="card" aria-labelledby="preview-days">
                <div class="card-header"><h2 class="card-title" id="preview-days">{{ $copy['days'] }}</h2></div>
                <div class="table-responsive">
                    <table class="table table-vcenter mb-0 chrono-data-table chrono-sticky-table" aria-labelledby="preview-days">
                        <thead><tr>@foreach (['date', ...$minuteColumns, 'state'] as $key)<th scope="col" @class(['chrono-table-primary' => $key === 'delta', 'text-end' => in_array($key, $minuteColumns, true)])>{{ $copy[$key] }}</th>@endforeach</tr></thead>
                        <tbody>
                            @foreach ($preview['days'] as $day)
                                <tr @class(['chrono-row-warning' => $day['issues'] !== [] || $day['state'] === 'missing', 'chrono-row-muted' => $day['state'] === 'planned' && $day['issues'] === []])>
                                    <th scope="row" class="text-nowrap"><time datetime="{{ $day['date'] }}">{{ $dateLabel($day['date']) }}</time></th>
                                    @foreach ($minuteColumns as $key)
                                        <td @class(['text-end text-nowrap', 'chrono-table-primary chrono-table-value' => $key === 'delta', 'chrono-value-positive' => $key === 'delta' && $day[$key] > 0, 'chrono-value-negative' => $key === 'delta' && $day[$key] < 0])>{{ $duration($day[$key], signed: in_array($key, ['balance_adjustment', 'delta'], true)) }}</td>
                                    @endforeach
                                    <td>
                                        @if ($day['issues'] !== [])
                                            @foreach ($day['issues'] as $issue)<span class="chrono-table-tag mb-1">{{ $copy[$issue] }}</span>@endforeach
                                        @elseif ($day['state'] === 'missing')
                                            <span class="chrono-table-tag">{{ $copy['missing'] }}</span>
                                        @elseif ($day['state'] === 'planned')
                                            <span class="badge bg-secondary-lt">{{ $copy['planned'] }}</span>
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
</main>
@endsection
