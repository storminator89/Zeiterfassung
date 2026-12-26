<tr>
    <td><input type="number" name="hours_threshold[]" aria-label="Arbeitszeit ab (Stunden)" class="input input-bordered w-full form-control" value="{{ $rule['hours_threshold'] ?? '' }}" required></td>
    <td><input type="number" name="minimum_pause[]" aria-label="Mindestpause (Minuten)" class="input input-bordered w-full form-control" value="{{ $rule['minimum_pause'] ?? '' }}" required></td>
    <td><button type="button" class="btn btn-ghost btn-sm remove-row" aria-label="{{ $page->copy->text('BUTTON_DELETE') }}" title="{{ $page->copy->text('BUTTON_DELETE') }}"><i class="fas fa-trash-alt" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg></i></button></td>
</tr>
