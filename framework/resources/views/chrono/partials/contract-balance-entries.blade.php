<section class="card" aria-labelledby="balance-history">
    <div class="card-header"><h2 class="card-title" id="balance-history">{{ $copy['balance_entries'] }}</h2></div>
    @if ($admin && $terms !== null)
        <form method="post" action="contract_account.php" class="card-body row g-3">
            @csrf
            <input type="hidden" name="action" value="adjust_balance">
            <input type="hidden" name="user_id" value="{{ $account['subject']['id'] }}">
            <input type="hidden" name="revision" value="{{ $terms['revision'] }}">
            <input type="hidden" name="command_id" value="{{ bin2hex(random_bytes(16)) }}">
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="balance-effective">{{ $copy['effective_on'] }}</label>
                <input class="form-control" type="date" id="balance-effective" name="effective_on" min="{{ $terms['opening_on'] }}"
                    @if ($terms['employed_through'] !== null) max="{{ $terms['employed_through'] }}" @endif required>
            </div>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label" for="balance-delta">{{ $copy['balance_adjustment'] }} <span class="text-secondary">(±hh:mm)</span></label>
                <input class="form-control" type="text" id="balance-delta" name="delta" placeholder="+01:30" maxlength="10" required>
            </div>
            <div class="col-lg-6">
                <label class="form-label" for="balance-reason">{{ $copy['reason'] }}</label>
                <input class="form-control" type="text" id="balance-reason" name="reason" minlength="5" maxlength="1000" required>
            </div>
            <div class="col-12"><button class="btn btn-primary" type="submit">{{ $copy['save_balance_entry'] }}</button></div>
        </form>
    @endif
    @if ($account['ledger']['entries'] === [])
        <p class="card-body mb-0">{{ $copy['balance_entries_empty'] }}</p>
    @else
        <div class="table-responsive">
            <table class="table table-vcenter mb-0 chrono-data-table" aria-labelledby="balance-history">
                <thead><tr>@foreach (['effective_on', 'balance_adjustment', 'recorded_at', 'reason', ...($admin ? ['editor'] : [])] as $key)<th scope="col">{{ $copy[$key] }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($account['ledger']['entries'] as $entry)
                        <tr>
                            <th scope="row"><time datetime="{{ $entry['effective_on'] }}">{{ \App\View\ExistingUi\HumanTime::day($entry['effective_on']) }}</time></th>
                            <td>{{ $entry['delta_minutes'] > 0 ? '+' : '' }}{{ $duration($entry['delta_minutes']) }}</td>
                            <td><time datetime="{{ gmdate('c', $entry['occurred_at']) }}">{{ $dateTime($entry['occurred_at']) }}</time></td>
                            <td>{{ $entry['reason'] }}</td>
                            @if ($admin)<td>{{ $names[$entry['actor_id']] ?? $entry['actor_id'] }}</td>@endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if ($ledgerPage > 1 || $account['ledger']['more'])
        <div class="card-footer d-flex gap-3">
            @if ($ledgerPage > 1)<a href="{{ $url($historyPage, $ledgerPage - 1) }}">{{ $copy['newer'] }}</a>@endif
            @if ($account['ledger']['more'])<a href="{{ $url($historyPage, $ledgerPage + 1) }}">{{ $copy['older'] }}</a>@endif
        </div>
    @endif
</section>
