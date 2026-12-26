(() => {
    'use strict';

    const labels = document.currentScript.dataset;
    const tabs = Array.from(document.querySelectorAll('.chrono-admin-tabs a'));
    const panes = document.querySelectorAll('[data-admin-pane]');

    // The target's actual parent determines the pane, including nested details.
    // Unknown links and sections unavailable to the current account stay inert.
    function showLinkedSection() {
        const target = document.getElementById(location.hash.slice(1));
        const section = target?.closest('[data-admin-pane]');
        if (!section) return;
        const tab = tabs.find(link => new URL(link.href).searchParams.get('section') === section.dataset.adminPane);
        if (!tab) return;
        const wasHidden = section.hidden;
        panes.forEach(pane => { pane.hidden = pane !== section; });
        tabs.forEach(link => link.removeAttribute('aria-current'));
        tab.setAttribute('aria-current', 'page');
        for (let parent = target; parent && parent !== section; parent = parent.parentElement) {
            if (parent.tagName === 'DETAILS') parent.open = true;
        }
        if (wasHidden) target.scrollIntoView({block: 'start'});
    }

    function bindPauseRules() {
        const add = document.getElementById('addRow');
        const table = document.getElementById('pauseSettingsTable');
        const template = document.getElementById('pause-rule-template');
        if (!add || !table || !template) return;
        const body = table.tBodies[0];
        add.addEventListener('click', () => {
            const row = template.content.firstElementChild.cloneNode(true);
            body.append(row);
            row.querySelector('input').focus();
        });
        body.addEventListener('click', event => {
            const button = event.target.closest('.remove-row');
            if (!button) return;
            const row = button.closest('tr');
            const next = row.nextElementSibling ?? row.previousElementSibling;
            row.remove();
            (next?.querySelector('input') ?? add).focus();
        });
    }

    function bindDepartments() {
        const modal = document.getElementById('editDepartmentModal');
        const search = document.getElementById('departmentSearch');
        search?.addEventListener('input', () => {
            const term = search.value.toLowerCase();
            document.querySelectorAll('#department-management table tbody tr').forEach(row => {
                row.hidden = !row.textContent.toLowerCase().includes(term);
            });
        });
        document.querySelectorAll('[data-edit-department]').forEach(button => {
            button.addEventListener('click', () => {
                document.getElementById('edit_department_id').value = button.dataset.departmentId;
                document.getElementById('edit_department_name').value = button.dataset.departmentName;
                modal.showModal();
            });
        });
        document.querySelectorAll('[data-local-close-department]').forEach(button => {
            button.addEventListener('click', () => modal.close());
        });
        document.querySelectorAll('[data-delete-department]').forEach(form => {
            form.addEventListener('submit', event => {
                if (!confirm(labels.deleteDepartment)) event.preventDefault();
            });
        });
    }

    showLinkedSection();
    window.addEventListener('hashchange', showLinkedSection);
    bindPauseRules();
    bindDepartments();
})();
