(() => {
    'use strict';

    const labels = document.currentScript.dataset;
    const toggle = document.getElementById('toggleUserForm');
    toggle?.addEventListener('click', () => {
        const form = document.getElementById('userForm');
        form.classList.toggle('hidden');
        toggle.setAttribute('aria-expanded', String(!form.classList.contains('hidden')));
    });

    // Display-only help: keyboard/touch access, hover persistence and Escape dismissal.
    const lifecycleHelp = document.getElementById('account-lifecycle-help');
    const lifecycleTrigger = document.getElementById('account-lifecycle-trigger');
    const lifecycleTooltip = document.getElementById('account-lifecycle-tooltip');
    let lifecyclePointerInside = false;
    function setLifecycleHelp(visible) {
        lifecycleTooltip.hidden = !visible;
        lifecycleTrigger.setAttribute('aria-expanded', String(visible));
    }
    lifecycleHelp.addEventListener('mouseenter', function () {
        lifecyclePointerInside = true;
        setLifecycleHelp(true);
    });
    lifecycleHelp.addEventListener('mouseleave', function () {
        lifecyclePointerInside = false;
        if (document.activeElement !== lifecycleTrigger) setLifecycleHelp(false);
    });
    lifecycleTrigger.addEventListener('focus', function () { setLifecycleHelp(true); });
    lifecycleTrigger.addEventListener('blur', function () {
        if (!lifecyclePointerInside) setLifecycleHelp(false);
    });
    lifecycleTrigger.addEventListener('click', function () { setLifecycleHelp(true); });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') setLifecycleHelp(false);
    });
    document.addEventListener('pointerdown', function (event) {
        if (!lifecycleHelp.contains(event.target)) setLifecycleHelp(false);
    });
    window.addEventListener('pageshow', function () { setLifecycleHelp(false); });
    // Same safe get_user.php projection; no password/source/token is returned.
    const managedUsersEnabled = labels.managedUsers === '1';
    const userModal = document.getElementById('editUserModal');
    const saveManagedUser = document.getElementById('save-managed-user');
    const managedUserForm = document.getElementById('managed-user-form');
    const departmentOptions = Array.from(document.getElementById('edit_department').options, function (option) { return option.cloneNode(true); });
    const supervisorOptions = Array.from(document.getElementById('edit_supervisor').options, function (option) { return option.cloneNode(true); });
    let userDetailRequest = 0;
    let userEditReady = false;
    let knownUserCloseEvents = 0;
    document.querySelectorAll('[data-local-close-user]').forEach(function (button) { button.addEventListener('click', closeEditUserModal); });
    document.querySelectorAll('[data-read-user]').forEach(function (button) {
        button.addEventListener('click', function () { editUser(button.dataset.readUser); });
    });
    document.querySelectorAll('[data-revoke-ldap-sessions]').forEach(function (form) {
        let submitted = false;
        form.addEventListener('submit', function (event) {
            if (submitted) { event.preventDefault(); return; }
            if (!confirm('Bestehende LDAP-Sitzungen für dieses Konto beenden? Das Konto bleibt anmeldbar; Terminal-Zugänge werden nicht gesperrt.')) {
                event.preventDefault(); return;
            }
            submitted = true;
            form.querySelector('button[type="submit"]').disabled = true;
        });
    });
    document.querySelectorAll('[data-delete-managed-user]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!confirm(labels.deleteUser)) event.preventDefault();
        });
    });
    if (managedUserForm) {
        managedUserForm.addEventListener('submit', function (event) {
            if (!userEditReady || !document.getElementById('edit_user_id').value) {
                event.preventDefault();
                return;
            }
            // Leave the password field intact for normal browser serialization;
            // disable only repeat submission, not the submitted form controls.
            userEditReady = false;
            saveManagedUser.disabled = true;
        });
    }
    function clearUserDetails() {
        userEditReady = false;
        saveManagedUser.disabled = true;
        ['edit_user_id', 'edit_username', 'edit_email', 'edit_role', 'edit_regelarbeitszeit', 'edit_ueberstunden', 'edit_password'].forEach(function (id) { document.getElementById(id).value = ''; });
        document.getElementById('edit_department').replaceChildren();
        document.getElementById('edit_supervisor').replaceChildren();
    }
    // Exact text carries large IDs; only provably safe legacy numbers may be stringified.
    function adminIntegerText(value, signed = false) {
        if (typeof value !== 'string' || value === '') return null;
        const negative = signed && value[0] === '-';
        const digits = negative ? value.slice(1) : value;
        if (digits === '' || /[^0-9]/.test(digits) || (digits.length > 1 && digits[0] === '0')
            || ((!signed || negative) && digits === '0')) return null;
        const maximum = negative ? '9223372036854775808' : '9223372036854775807';
        return digits.length > maximum.length || (digits.length === maximum.length && digits > maximum) ? null : value;
    }
    function adminRequestedId(value) {
        return typeof value === 'number'
            ? (Number.isSafeInteger(value) && value > 0 ? String(value) : null)
            : adminIntegerText(value);
    }
    function adminDetailId(data, requested) {
        if (!data || typeof data !== 'object' || !Object.prototype.hasOwnProperty.call(data, 'id')) throw new Error('Invalid user detail.');
        const hasText = Object.prototype.hasOwnProperty.call(data, 'id_string');
        const exact = hasText ? adminIntegerText(data.id_string) : adminRequestedId(data.id);
        if (exact === null || exact !== requested || (hasText && !(
            (typeof data.id === 'number' && Number.isInteger(data.id) && Number(exact) === data.id)
            || (typeof data.id === 'string' && data.id === exact)))) throw new Error('Invalid user detail.');
        return exact;
    }
    function adminDetailAssignment(data, key) {
        if (!Object.prototype.hasOwnProperty.call(data, key)) throw new Error('Invalid assignment detail.');
        const raw = data[key], hasText = Object.prototype.hasOwnProperty.call(data, key + '_string');
        if (!hasText) {
            if (raw === null || typeof raw === 'string') return raw;
            if (typeof raw === 'number' && Number.isFinite(raw) && Math.abs(raw) <= Number.MAX_SAFE_INTEGER) return String(raw);
            throw new Error('Unconfirmed assignment detail.');
        }
        const exact = data[key + '_string'];
        if (raw === null && exact === null) return null;
        if (typeof exact !== 'string' || raw === null) throw new Error('Invalid assignment detail.');
        if (typeof raw === 'string') {
            if (raw !== exact) throw new Error('Inconsistent assignment detail.');
        } else if (typeof raw === 'number' && Number.isFinite(raw)) {
            if (Number.isSafeInteger(raw) || !Number.isInteger(raw)) {
                if (exact !== String(raw)) throw new Error('Inconsistent assignment detail.');
            } else if (adminIntegerText(exact, true) === null || Number(exact) !== raw) {
                throw new Error('Unconfirmed assignment detail.');
            }
        } else {
            throw new Error('Invalid assignment detail.');
        }
        // Preserve exact stored legacy 0/negative/string references for explicit correction.
        return exact;
    }
    function selectUserAssignment(id, options, value, label) {
        const select = document.getElementById(id);
        const selected = value === null || value === undefined ? '' : String(value);
        select.replaceChildren(...(managedUsersEnabled ? options.map(function (option) { return option.cloneNode(true); }) : []));
        if (!Array.from(select.options).some(function (option) { return option.value === selected; })) {
            select.add(new Option(label, selected));
        }
        // Never silently replace a stale/missing assignment with the first option.
        select.value = selected;
    }
    async function editUser(userId) {
        const request = ++userDetailRequest;
        const error = document.getElementById('user-detail-error');
        // Do not close/reopen an existing dialog: its queued close event could
        // otherwise invalidate this newer fetch. Blank it while loading instead.
        clearUserDetails();
        error.textContent = '';
        error.classList.add('hidden');
        try {
            const requestedUserId = adminRequestedId(userId);
            if (requestedUserId === null) throw new Error('Invalid user detail target.');
            const response = await fetch('get_user.php?id=' + encodeURIComponent(requestedUserId), {headers: {'Accept': 'application/json'}});
            if (!response.ok) throw new Error('Benutzerdetails nicht verfügbar. Bitte neu laden und erneut anmelden.');
            const data = await response.json();
            if (request !== userDetailRequest) return;
            const exactUserId = adminDetailId(data, requestedUserId);
            const exactDepartmentId = adminDetailAssignment(data, 'department_id');
            const exactSupervisorId = adminDetailAssignment(data, 'supervisor_id');
            document.getElementById('edit_user_id').value = exactUserId;
            document.getElementById('edit_username').value = data.username;
            document.getElementById('edit_email').value = data.email;
            document.getElementById('edit_role').value = data.role;
            selectUserAssignment('edit_department', departmentOptions, exactDepartmentId, data.department_name ?? '');
            selectUserAssignment('edit_supervisor', supervisorOptions, exactSupervisorId,
                data.supervisor_name ?? (data.supervisor_id ? '' : labels.noSupervisor));
            document.getElementById('edit_regelarbeitszeit').value = data.regelarbeitszeit;
            document.getElementById('edit_ueberstunden').value = data.ueberstunden;
            userEditReady = managedUsersEnabled;
            saveManagedUser.disabled = !userEditReady;
            if (!userModal.open) userModal.showModal();
        } catch (failure) {
            if (request !== userDetailRequest) return;
            clearUserDetails();
            error.textContent = 'Benutzerdetails nicht verfügbar. Bitte neu laden und erneut anmelden.';
            error.classList.remove('hidden');
        }
    }
    function invalidateUserDetails() {
        ++userDetailRequest;
        clearUserDetails();
    }
    function closeEditUserModal() {
        invalidateUserDetails();
        if (userModal.open) {
            ++knownUserCloseEvents;
            userModal.close();
        }
    }
    userModal.addEventListener('cancel', function () {
        // Escape closes by the browser's normal dialog action after this event.
        ++knownUserCloseEvents;
        invalidateUserDetails();
    });
    userModal.addEventListener('close', function () {
        // An earlier known dismissal was already invalidated synchronously.
        // Its delayed event must not erase a subsequent selection/fetch.
        if (knownUserCloseEvents > 0) { --knownUserCloseEvents; return; }
        invalidateUserDetails();
    });
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) closeEditUserModal();
    });
})();
