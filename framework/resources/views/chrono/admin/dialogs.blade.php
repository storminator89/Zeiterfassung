@if ($adminPauseSettings->lifecycleUsers !== [])
@include('chrono.partials.account-lifecycle-dialog')
@endif
@if ($adminPauseSettings->localSecurityControls)
<dialog id="editUserModal" class="modal">
    @if ($managedUsersEnabled)
    <form method="post" class="modal-box" id="managed-user-form">
        @csrf
        <input type="hidden" name="edit_user" value="1">
    @else
    <div class="modal-box">
    @endif
        <h3 class="font-bold text-lg mb-4">{{ $page->copy->text('MODAL_TITLE_EDIT_USER') }}</h3>
        @unless ($managedUsersEnabled)
        <div id="user-detail-hold" class="alert alert-info mb-4" role="note">Nur lesende Benutzerdetails. Änderungen und Passwortaktionen sind nicht verbunden; es gibt hier keine Speicherung.</div>
        @endunless
        <input type="hidden" id="edit_user_id" name="user_id">
        <div class="chrono-field mb-4"><label class="label" for="edit_username"><span class="label-text">{{ $page->copy->text('FORM_USERNAME') }}</span></label><input type="text" id="edit_username" name="username" class="input input-bordered form-control" required @readonly(! $managedUsersEnabled)></div>
        <div class="chrono-field mb-4"><label class="label" for="edit_email"><span class="label-text">{{ $page->copy->text('FORM_EMAIL') }}</span></label><input type="email" id="edit_email" name="email" class="input input-bordered form-control" required @readonly(! $managedUsersEnabled)></div>
        <div class="chrono-field mb-4"><label class="label" for="edit_role"><span class="label-text">{{ $page->copy->text('FORM_ROLE') }}</span></label>
            <select id="edit_role" name="role" class="select select-bordered form-select" required @disabled(! $managedUsersEnabled)>
                <option value="user">{{ $page->copy->text('FORM_ROLE_USER') }}</option><option value="admin">{{ $page->copy->text('FORM_ROLE_ADMIN') }}</option><option value="supervisor">{{ $page->copy->text('FORM_ROLE_SUPERVISOR') }}</option>
            </select>
        </div>
        <div class="chrono-field mb-4"><label class="label" for="edit_department"><span class="label-text">{{ $page->copy->text('FORM_DEPARTMENT') }}</span></label><select id="edit_department" name="department" class="select select-bordered form-select" required @disabled(! $managedUsersEnabled)>
            @if ($managedUsersEnabled) @foreach ($adminPauseSettings->departments as $department)<option value="{{ $department['id'] }}">{{ $department['name'] }}</option>@endforeach @endif
        </select></div>
        <div class="chrono-field mb-4"><label class="label" for="edit_supervisor"><span class="label-text">{{ $page->copy->text('FORM_SUPERVISOR') }}</span></label><select id="edit_supervisor" name="supervisor" class="select select-bordered form-select" @disabled(! $managedUsersEnabled)>
            @if ($managedUsersEnabled)
            <option value="">{{ $page->copy->text('FORM_NO_SUPERVISOR') }}</option>
            @foreach ($adminPauseSettings->supervisors as $supervisor)<option value="{{ $supervisor['id'] }}">{{ $supervisor['username'] }}</option>@endforeach
            @endif
        </select></div>
        <div class="chrono-field mb-4"><label class="label" for="edit_regelarbeitszeit"><span class="label-text">{{ $page->copy->text('FORM_REGULAR_WORKING_HOURS') }}</span></label>
            <p>Änderungen am Soll bitte unter <a href="work_models.php">Arbeitszeitmodelle</a> mit Gültigkeitsdatum speichern.</p><input readonly type="number" id="edit_regelarbeitszeit" name="regelarbeitszeit" class="input input-bordered form-control" step="0.01" required>
        </div>
        <div class="chrono-field mb-4"><label class="label" for="edit_ueberstunden"><span class="label-text">{{ $page->copy->text('UI_CARRY_IN') }}</span></label><input type="number" id="edit_ueberstunden" name="ueberstunden" class="input input-bordered form-control" step="0.01" required @readonly(! $managedUsersEnabled)></div>
        <div class="chrono-field mb-4"><label class="label" for="edit_password"><span class="label-text">{{ $page->copy->text('FORM_NEW_PASSWORD') }}</span></label><input type="password" id="edit_password" name="password" class="input input-bordered form-control" value="" autocomplete="new-password" @disabled(! $managedUsersEnabled) @unless ($managedUsersEnabled) aria-describedby="user-detail-hold" @endunless></div>
        <div class="modal-action">
            <button type="{{ $managedUsersEnabled ? 'submit' : 'button' }}" id="save-managed-user" class="btn btn-primary" disabled @unless ($managedUsersEnabled) aria-describedby="user-detail-hold" @endunless>{{ $page->copy->text('BUTTON_SAVE_CHANGES') }}</button>
            <button type="button" class="btn" data-local-close-user>{{ $page->copy->text('BUTTON_CANCEL') }}</button>
        </div>
    @if ($managedUsersEnabled) </form> @else </div> @endif
</dialog>
@endif
<dialog id="editDepartmentModal" class="modal">
    <form method="post" class="modal-box">
        @csrf
        <h3 class="font-bold text-lg mb-4">{{ $page->copy->text('MODAL_TITLE_EDIT_DEPARTMENT') }}</h3>
        <input type="hidden" id="edit_department_id" name="department_id">
        <input type="hidden" name="edit_department" value="1">
        <div class="chrono-field mb-4">
            <label class="label" for="edit_department_name"><span class="label-text">{{ $page->copy->text('FORM_DEPARTMENT_NAME') }}</span></label>
            <input type="text" id="edit_department_name" name="department_name" class="input input-bordered form-control" required @disabled(! $adminPauseSettings->enabled)>
        </div>
        <div class="modal-action">
            <button type="submit" class="btn btn-primary" @disabled(! $adminPauseSettings->enabled)>{{ $page->copy->text('BUTTON_SAVE_CHANGES') }}</button>
            <button type="button" class="btn" data-local-close-department>{{ $page->copy->text('BUTTON_CANCEL') }}</button>
        </div>
    </form>
</dialog>
