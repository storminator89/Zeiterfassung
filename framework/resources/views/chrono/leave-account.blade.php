@extends('chrono.layouts.app')

@section('content')
<main class="container mx-auto px-4 py-8 chrono-page chrono-vacation">
    <header class="chrono-page-intro chrono-page-banner"><h1 class="page-title">{{ $copy['title'] }}</h1><x-chrono-page-art name="leave" /></header>
    <nav class="mb-3 d-flex gap-2" aria-label="{{ $copy['title'] }}">
        <a class="btn btn-outline-secondary" href="vacation.php">{{ $copy['requests'] }}</a>
        <a class="btn btn-outline-secondary" href="coverage.php">{{ $copy['coverage'] }}</a>
    </nav>
    @if ($leaveError)<p class="alert alert-danger" role="alert">{{ $leaveError }}</p>@endif
    @if ($leave !== null)
    <section class="card mb-4"><div class="card-body">
        @if ($leave['effective'])
        <p>{{ $copy['active'] }} <time datetime="{{ $leave['effective'] }}">{{ \App\View\ExistingUi\HumanTime::day($leave['effective']) }}</time></p>
        @else
        <p class="alert alert-info">{{ $copy['inactive'] }}</p>
        @endif
        <form action="leave_account.php" method="get" class="row g-2 align-items-end mb-3">
            <div class="col-12 col-sm-auto"><label class="form-label" for="leave-year">{{ $copy['year'] }}</label><input id="leave-year" class="form-control" type="number" name="year" min="1900" max="9999" value="{{ $leave['balance']['year'] }}" required></div>
            @if ($leave['admin'])
            <div class="col-12 col-sm-auto"><label class="form-label" for="leave-person">{{ $copy['person'] }}</label><select class="form-select" id="leave-person" name="user">@foreach ($leave['users'] as $user)<option value="{{ $user['id'] }}" @selected($user['id']===$leave['subject']['id'])>{{ $user['username'] }}</option>@endforeach</select></div>
            @endif
            <div class="col-12 col-sm-auto"><button type="submit" class="btn btn-outline-secondary">{{ $copy['show'] }}</button></div>
        </form>
        <dl class="chrono-metric-grid chrono-leave-metrics mb-0">
            @foreach (['available','allowance','reserved','approved','taken'] as $key)
            <div @class(['chrono-metric', 'chrono-metric-featured' => $key === 'available' && $leave['balance']['available'] !== null])>
                <dt class="chrono-metric-label">@if ($key === 'available')<x-chrono-icon name="calendar-check" size="18" />@endif {{ $copy[$key] }}</dt>
                <dd class="chrono-metric-value">{{ ($key === 'allowance' && $leave['balance']['available'] === null) ? '–' : ($leave['balance'][$key] ?? '–') }}</dd>
            </div>
            @endforeach
        </dl>
        @if ($leave['balance']['available']===null)<p class="mt-3 mb-0">{{ $copy['missing'] }}</p>@endif
    </div></section>
    @if ($leave['admin'])
    <section class="card mb-4"><div class="card-body">
        <h2 class="card-title">{{ $copy['post'] }} · {{ $leave['subject']['username'] }} · {{ $leave['balance']['year'] }}</h2>
        <form method="post" action="{{ 'leave_account.php?'.http_build_query(['year'=>$leave['balance']['year'],'user'=>$leave['subject']['id']]) }}" class="row g-2 align-items-end">
            @csrf
            <input type="hidden" name="action" value="allowance">
            <input type="hidden" name="command_id" value="{{ bin2hex(random_bytes(16)) }}">
            <input type="hidden" name="user_id" value="{{ $leave['subject']['id'] }}">
            <input type="hidden" name="year" value="{{ $leave['balance']['year'] }}">
            <div class="col-12 col-sm-auto"><label class="form-label" for="leave-kind">{{ $copy['kind'] }}</label><select name="kind" id="leave-kind" class="form-select" required>@foreach ($copy['kinds'] as $kind=>$label)<option value="{{ $kind }}">{{ $label }}</option>@endforeach</select></div>
            <div class="col-12 col-sm-auto"><label class="form-label" for="leave-days">{{ $copy['days'] }}</label><input type="number" name="days" id="leave-days" min="-366" max="366" class="form-control" required></div>
            <div class="col-12 col-sm"><label class="form-label" for="leave-reason">{{ $copy['reason'] }}</label><input name="reason" id="leave-reason" maxlength="1000" class="form-control" required></div>
            <div class="col-12 col-sm-auto"><button class="btn btn-primary" type="submit">{{ $copy['save'] }}</button></div>
        </form>
    </div></section>
    @if ($leave['effective'] === null)
    <section class="card mb-4"><div class="card-body">
        <h2 class="card-title">{{ $copy['setup'] }}</h2>
        <p>{{ $copy['setup_note'] }}</p>
        <form method="get" action="leave_account.php" class="row g-2 align-items-end">
            <div class="col-12 col-sm-auto"><label class="form-label" for="leave-effective">{{ $copy['effective'] }}</label><input type="date" id="leave-effective" name="effective_on" value="{{ $leave['preview']['effective_on'] ?? $leave['today'] }}" min="{{ $leave['today'] }}" class="form-control" required></div>
            <div class="col-12 col-sm-auto"><button class="btn btn-outline-secondary" type="submit">{{ $copy['preview'] }}</button></div>
        </form>
        @if ($leave['preview'] !== null)
        @php($people = array_column($leave['users'],'username','id'))
        <div class="table-responsive mt-3"><table class="table table-vcenter chrono-data-table">
            <thead><tr>@foreach (['person','year','allowance','approved','reserved','available'] as $key)<th scope="col" @class(['chrono-table-primary' => $key === 'available'])>{{ $copy[$key] }}</th>@endforeach</tr></thead>
            <tbody>@foreach ($leave['preview']['summary'] as $row)<tr><td>{{ $people[$row['user_id']] ?? '#'.$row['user_id'] }}</td><td>{{ $row['year'] }}</td><td>{{ $row['opening'] ?? '–' }}</td><td>{{ $row['approved'] }}</td><td>{{ $row['reserved'] }}</td><td class="chrono-table-primary chrono-table-value">{{ $row['available'] ?? '–' }}</td></tr>@endforeach</tbody>
        </table></div>
        @if ($leave['preview']['items'] !== [])
        <details class="mt-2 mb-3">
            <summary>{{ $copy['imported_days'] }}</summary>
            <div class="table-responsive"><table class="table table-vcenter chrono-data-table">
                <thead><tr>@foreach (['person','date','kind'] as $key)<th scope="col">{{ $copy[$key] }}</th>@endforeach</tr></thead>
                <tbody>@foreach ($leave['preview']['items'] as $item)<tr><td>{{ $people[$item['user_id']] ?? '#'.$item['user_id'] }}</td><td>{{ \App\View\ExistingUi\HumanTime::day($item['day']) }}</td><td>{{ $copy[$item['phase']==='reservation'?'reserved':'approved'] }}</td></tr>@endforeach</tbody>
            </table></div>
        </details>
        @endif
        @if ($leave['preview']['issues'] !== [])
        <ul class="alert alert-warning ps-4" role="alert">@foreach ($leave['preview']['issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul>
        @else
        <form method="post" action="{{ 'leave_account.php?'.http_build_query(['effective_on'=>$leave['preview']['effective_on']]) }}">
            @csrf
            <input type="hidden" name="action" value="activate"><input type="hidden" name="effective_on" value="{{ $leave['preview']['effective_on'] }}"><input type="hidden" name="preview_hash" value="{{ $leave['preview']['hash'] }}">
            <button type="submit" class="btn btn-primary">{{ $copy['activate'] }}</button>
        </form>
        @endif
        @endif
    </div></section>
    @endif
    @endif
    <section class="card"><div class="card-body">
        <h2 class="card-title">{{ $copy['entries'] }}</h2>
        @if ($leave['entries'] === [])<p>{{ $copy['no_entries'] }}</p>@else
        <div class="table-responsive"><table class="table table-vcenter chrono-data-table"><thead><tr>@foreach (['date','kind','days','reason'] as $key)<th scope="col">{{ $copy[$key] }}</th>@endforeach</tr></thead>
            <tbody>@foreach ($leave['entries'] as $entry)<tr><td>{{ (new \DateTimeImmutable('@'.$entry['occurred_at']))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y') }}</td><td>{{ $copy['kinds'][$entry['kind']] }}</td><td>{{ $entry['days'] }}</td><td>{{ $entry['reason'] }}</td></tr>@endforeach</tbody>
        </table></div>
        @endif
    </div></section>
    @endif
</main>
@endsection
