<section class="chrono-admin-pane" data-admin-pane="departments" @if($adminSection !== 'departments') hidden @endif>
    <div id="department-management" class="card mb-4">
        <div class="card-header"><h2 class="card-title">Abteilungen</h2></div>
        <div class="card-body">
            <form method="post" class="d-flex flex-wrap align-items-center gap-2 mb-3">
                @csrf
                <input type="hidden" name="add_department" value="1">
                <input type="text" name="department_name" aria-label="Neue Abteilung" class="input input-bordered flex-grow form-control" placeholder="{{ $page->copy->text('FORM_NEW_DEPARTMENT') }}" required @disabled(! $adminPauseSettings->enabled)>
                <button type="submit" class="btn btn-primary" @disabled(! $adminPauseSettings->enabled)><i class="fas fa-plus mr-2" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v16M4 12h16"/></svg></i>{{ $page->copy->text('BUTTON_ADD_DEPARTMENT') }}</button>
            </form>
            <div class="chrono-field mb-4" @if($adminPauseSettings->departments === []) hidden @endif>
                <input type="text" id="departmentSearch" aria-label="Abteilungen suchen" class="input input-bordered form-control" placeholder="{{ $page->copy->text('SEARCH_DEPARTMENTS') }}">
            </div>
            @if($adminPauseSettings->departments === [])<p class="text-secondary" role="status">Noch keine Abteilung vorhanden. Lege eine Abteilung an, um anschließend Personen zuzuordnen.</p>@endif
            <table class="table w-full" @if($adminPauseSettings->departments === []) hidden @endif>
                <thead><tr>
                    <th class="text-left">{{ $page->copy->text('TABLE_HEADER_DEPARTMENT_ID') }}</th>
                    <th class="text-left">{{ $page->copy->text('TABLE_HEADER_DEPARTMENT_NAME') }}</th>
                    <th class="text-left">{{ $page->copy->text('TABLE_HEADER_ACTIONS') }}</th>
                </tr></thead>
                <tbody>
                @foreach ($adminPauseSettings->departments as $department)
                    <tr>
                        <td>{{ $department['id'] }}</td>
                        <td>{{ $department['name'] }}</td>
                        <td>
                            <button type="button" class="btn btn-ghost btn-sm" data-edit-department data-department-id="{{ $department['id'] }}" data-department-name="{{ $department['name'] }}" title="{{ $page->copy->text('BUTTON_EDIT') }}" @disabled(! $adminPauseSettings->enabled)><i class="fas fa-edit" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m15 5 4 4M4 20l4-1L21 6l-4-4L4 15z"/></svg></i></button>
                            <form method="post" class="inline" data-delete-department>
                                @csrf
                                <input type="hidden" name="delete_department" value="1">
                                <input type="hidden" name="department_id" value="{{ $department['id'] }}">
                                <button type="submit" class="btn btn-ghost btn-sm" title="{{ $page->copy->text('BUTTON_DELETE') }}" @disabled(! $adminPauseSettings->enabled)><i class="fas fa-trash-alt" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg></i></button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>

</section>
