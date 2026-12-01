@extends('chrono.layouts.app')

@section('content')
@php
    $terms = $account['terms'];
    $admin = $account['role'] === 'admin';
    $names = array_column($account['users'], 'username', 'id');
    $duration = static function (int $minutes): string {
        $absolute = abs($minutes);
        return ($minutes < 0 ? '-' : '').sprintf('%02d:%02d', intdiv($absolute, 60), $absolute % 60);
    };
    $dateTime = static fn (int $epoch): string => (new DateTimeImmutable('@'.$epoch))
        ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y, H:i T');
    $url = static fn (int $termsPage, int $entriesPage): string => 'contract_account.php?'.http_build_query([
        'user_id' => $account['subject']['id'], 'page' => $termsPage, 'ledger_page' => $entriesPage,
    ]);
@endphp
<main class="container chrono-page">
    <header class="chrono-page-intro chrono-page-banner chrono-banner-time flex-wrap">
        <h1 class="page-title">{{ $copy['terms_title'] }}</h1>
        <div class="d-flex align-items-center gap-2">
            @if (app('router')->has('chrono.contract-preview'))
                <a class="btn btn-outline-secondary" href="contract_time_preview.php">{{ $copy['title'] }}</a>
            @endif
            <x-chrono-page-art name="time" />
        </div>
    </header>
    @if ($admin)
        <form method="get" action="contract_account.php" class="row align-items-end g-3 mb-4">
            <div class="col-sm-8 col-md-5">
                <label class="form-label" for="terms-user">{{ $copy['employee'] }}</label>
                <select id="terms-user" name="user_id" class="form-select">
                    @foreach ($account['users'] as $user)
                        <option value="{{ $user['id'] }}" @selected($user['id'] === $account['subject']['id'])>{{ $user['username'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto"><button type="submit" class="btn btn-outline-primary">{{ $copy['load'] }}</button></div>
        </form>
    @endif
    <section class="card mb-4">
        <div class="card-header"><h2 class="card-title">{{ $account['subject']['username'] }}</h2></div>
        <div class="card-body">
            @if (!$admin && $terms !== null)
                <dl class="row mb-3">
                    @foreach (['employed_from' => 'from', 'employed_through' => 'through', 'opening_on' => 'opening_on', 'opening_minutes' => 'opening'] as $key => $label)
                        <div class="col-6 col-lg-3"><dt>{{ $copy[$label] }}</dt><dd>{{ $key === 'opening_minutes' ? $duration($terms[$key]) : \App\View\ExistingUi\HumanTime::day($terms[$key] ?? null) }}</dd></div>
                    @endforeach
                </dl>
            @elseif (!$admin)
                <p class="mb-0">{{ $copy['terms_missing'] }}</p>
            @endif
            @if ($terms !== null && $account['subject']['id'] === $account['id'] && app('router')->has('chrono.contract-preview'))
                    <form method="post" action="contract_time_preview.php">
                        @csrf
                        @if ($account['ledger'] !== null)
                            <input type="hidden" name="use_opening" value="1">
                            <button class="btn btn-outline-primary" type="submit" name="month" value="{{ $todayMonth }}">{{ $copy['current_preview'] }}</button>
                        @else
                            <button class="btn btn-outline-primary" type="submit" name="use_opening" value="1">{{ $copy['opening_preview'] }}</button>
                        @endif
                    </form>
            @endif
            @if ($admin)
                <form method="post" action="contract_account.php" class="row g-3">
                    @csrf
                    <input type="hidden" name="user_id" value="{{ $account['subject']['id'] }}">
                    <input type="hidden" name="revision" value="{{ $terms['revision'] ?? 0 }}">
                    <input type="hidden" name="command_id" value="{{ bin2hex(random_bytes(16)) }}">
                    @foreach (['employed_from' => 'from', 'employed_through' => 'through', 'opening_on' => 'opening_on'] as $key => $label)
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label" for="terms-{{ $key }}">{{ $copy[$label] }} @if ($key === 'employed_through')<span class="text-secondary">({{ $copy['optional'] }})</span>@endif</label>
                            <input class="form-control" type="date" id="terms-{{ $key }}" name="{{ $key }}" value="{{ $terms[$key] ?? '' }}" @required($key !== 'employed_through')>
                        </div>
                    @endforeach
                    <div class="col-sm-6 col-lg-3">
                        <label class="form-label" for="terms-opening">{{ $copy['opening'] }} <span class="text-secondary">(hh:mm)</span></label>
                        <input class="form-control" type="text" id="terms-opening" name="opening" value="{{ $terms === null ? '' : $duration($terms['opening_minutes']) }}" placeholder="00:00" maxlength="10" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="terms-reason">{{ $copy['reason'] }}</label>
                        <input class="form-control" id="terms-reason" name="reason" minlength="5" maxlength="1000" required>
                    </div>
                    <div class="col-12"><button class="btn btn-primary" type="submit">{{ $copy['save_terms'] }}</button></div>
                </form>
            @endif
        </div>
    </section>
    @if ($account['history']['entries'] !== [])
        <section class="card mb-4">
            <div class="card-header"><h2 class="card-title">{{ $copy['terms_history'] }}</h2></div>
            <div class="table-responsive">
                <table class="table table-vcenter mb-0 chrono-data-table">
                    <thead><tr>@foreach (['recorded_at', 'from', 'through', 'opening_on', 'opening', 'reason', ...($admin ? ['editor'] : [])] as $key)<th scope="col">{{ $copy[$key] }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach ($account['history']['entries'] as $entry)
                            <tr>
                                <th scope="row"><time datetime="{{ gmdate('c', $entry['occurred_at']) }}">{{ $dateTime($entry['occurred_at']) }}</time></th>
                                <td>{{ \App\View\ExistingUi\HumanTime::day($entry['employed_from']) }}</td><td>{{ \App\View\ExistingUi\HumanTime::day($entry['employed_through']) }}</td>
                                <td>{{ \App\View\ExistingUi\HumanTime::day($entry['opening_on']) }}</td><td>{{ $duration($entry['opening_minutes']) }}</td>
                                <td>{{ $entry['reason'] }}</td>
                                @if ($admin)<td>{{ $names[$entry['actor_id']] ?? $entry['actor_id'] }}</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($historyPage > 1 || $account['history']['more'])
                <div class="card-footer d-flex gap-3">
                    @if ($historyPage > 1)<a href="{{ $url($historyPage - 1, $ledgerPage) }}">{{ $copy['newer'] }}</a>@endif
                    @if ($account['history']['more'])<a href="{{ $url($historyPage + 1, $ledgerPage) }}">{{ $copy['older'] }}</a>@endif
                </div>
            @endif
        </section>
    @endif
    @if ($account['ledger'] !== null)
        @include('chrono.partials.contract-balance-entries')
    @endif
</main>
@endsection
