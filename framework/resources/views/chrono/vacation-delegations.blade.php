@extends('chrono.layouts.app')

@section('content')
<link rel="stylesheet" href="assets/css/vacation_ui.css?v={{ substr(hash_file('sha256', public_path('assets/css/vacation_ui.css')),0,12) }}">
<main class="container mx-auto px-4 py-8 chrono-page chrono-vacation">
    <header class="chrono-vacation-heading chrono-page-banner"><h1>{{ $copy['title'] }}</h1><x-chrono-page-art name="team" /></header>
    @if ($delegationError)
        <p class="alert alert-danger" role="alert">{{ $delegationError }}</p>
    @elseif (request()->query('saved') === '1')
        <p class="alert alert-success" role="status">{{ $copy['saved'] }}</p>
    @endif
    @if ($delegations !== null)
        <section class="chrono-vacation-compose" aria-labelledby="delegation-form-title">
            <header class="d-flex align-items-center gap-2"><h2 id="delegation-form-title">{{ $copy['assign'] }}</h2><x-chrono-help><p>{{ $copy['scope'] }}</p></x-chrono-help></header>
            @if ($delegations['teams'] === [] || $delegations['reviewers'] === [])
                <p>{{ $copy['unavailable'] }}</p>
            @else
                <form method="post" action="vacation_delegations.php">
                    @csrf
                    <input type="hidden" name="action" value="assign">
                    <div class="chrono-vacation-date-pair">
                        <div>
                            <label class="form-label" for="delegation-team">{{ $copy['team'] }}</label>
                            <select class="form-select" name="department_id" id="delegation-team" required>
                                <option value="">{{ $copy['choose'] }}</option>
                                @foreach ($delegations['teams'] as $team)
                                    <option value="{{ $team['id'] }}">{{ $team['name'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="form-label" for="delegation-reviewer">{{ $copy['reviewer'] }}</label>
                            <select class="form-select" name="reviewer_id" id="delegation-reviewer" required>
                                <option value="">{{ $copy['choose'] }}</option>
                                @foreach ($delegations['reviewers'] as $reviewer)
                                    <option value="{{ $reviewer['id'] }}">{{ $reviewer['username'] }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div><label class="form-label" for="delegation-start">{{ $copy['from'] }}</label><input class="form-control" id="delegation-start" name="start_date" type="date" min="{{ $delegations['today'] }}" required></div>
                        <div><label class="form-label" for="delegation-end">{{ $copy['through'] }}</label><input class="form-control" id="delegation-end" name="end_date" type="date" min="{{ $delegations['today'] }}" required></div>
                    </div>
                    <div><label class="form-label" for="delegation-reason">{{ $copy['reason'] }}</label><input class="form-control" id="delegation-reason" name="reason" type="text" maxlength="1000" required></div>
                    <footer><button class="btn btn-primary" type="submit">{{ $copy['assign_submit'] }}</button></footer>
                </form>
            @endif
        </section>
        <section class="chrono-vacation-ledger" aria-labelledby="delegation-history-title">
            <header class="chrono-vacation-toolbar"><h2 id="delegation-history-title">{{ $copy['history'] }}</h2></header>
            @forelse ($delegations['history'] as $grant)
                <article class="chrono-vacation-request">
                    <header class="chrono-vacation-request-heading">
                        <div class="text-break">
                            <h3>{{ $grant['team'] }} · {{ $grant['reviewer'] ?? '#'.$grant['reviewer_id'] }}</h3>
                            <p><time datetime="{{ $grant['start_date'] }}">{{ \App\View\ExistingUi\HumanTime::day($grant['start_date']) }}</time> – <time datetime="{{ $grant['end_date'] }}">{{ \App\View\ExistingUi\HumanTime::day($grant['end_date']) }}</time></p>
                        </div>
                        <span class="chrono-vacation-state">{{ $copy[$grant['state']] }}</span>
                    </header>
                    <p class="text-break">{{ $copy['granted_by'] }} {{ $grant['creator'] ?? '#'.$grant['created_by'] }} · {{ (new \DateTimeImmutable('@'.$grant['created_at']))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i') }} · {{ $grant['reason'] }}</p>
                    @if ($grant['revoked_at'] !== null)
                        <p class="text-break">{{ $copy['revoked_by'] }} {{ $grant['revoker'] ?? '#'.$grant['revoked_by'] }} · {{ (new \DateTimeImmutable('@'.$grant['revoked_at']))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i') }} · {{ $grant['revocation_reason'] }}</p>
                    @elseif (in_array($grant['state'], ['active','scheduled','inactive'], true))
                        <details>
                            <summary>{{ $copy['revoke'] }}</summary>
                            <form method="post" action="vacation_delegations.php?page={{ $delegations['page'] }}">
                                @csrf
                                <input name="action" value="revoke" type="hidden">
                                <input name="delegation_id" value="{{ $grant['id'] }}" type="hidden">
                                <label class="form-label" for="revoke-reason-{{ $grant['id'] }}">{{ $copy['reason'] }}</label>
                                <input class="form-control" id="revoke-reason-{{ $grant['id'] }}" name="reason" type="text" maxlength="1000" required>
                                <button class="btn btn-outline-danger mt-2" type="submit">{{ $copy['revoke_submit'] }}</button>
                            </form>
                        </details>
                    @endif
                </article>
            @empty
                <p class="p-3">{{ $copy['empty'] }}</p>
            @endforelse
        </section>
        @if ($delegations['pages'] > 1)
            <nav class="chrono-vacation-pagination" aria-label="{{ $copy['page'] }}">
                <span>{{ $copy['page'] }} {{ $delegations['page'] }} / {{ $delegations['pages'] }}</span>
                @foreach (array_unique([1, max(1,$delegations['page']-1), min($delegations['pages'],$delegations['page']+1), $delegations['pages']]) as $number)
                    <a href="vacation_delegations.php?page={{ $number }}" @if ($number===$delegations['page']) aria-current="page" @endif>{{ $number }}</a>
                @endforeach
            </nav>
        @endif
    @endif
</main>
@endsection
