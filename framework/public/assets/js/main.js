/* Shared presentation helpers for the existing Quodara Chrono interface.
 * Attendance mutations belong exclusively to attendance.js. Historical direct
 * save/edit/delete and client-clock/localStorage booking handlers are retired.
 */
(() => {
    'use strict';
    const ready = callback => document.readyState === 'loading'
        ? document.addEventListener('DOMContentLoaded', callback, {once: true}) : callback();
    const expandedDates = new Set();
    let tableRequest = 0;
    let requestedReview = null, requestedPage = null;
    let recordsRetry = null;
    let confirmedFilters = {period: '', kind: '', search: ''};
    let requestedFilters = confirmedFilters;

    function prepareRecordFilters() {
        const form = document.getElementById('record-filters');
        if (!form) return;
        const period = form.querySelector('#record-period');
        const kind = form.querySelector('#record-kind');
        const search = form.querySelector('#record-search');
        const from = form.querySelector('#record-from');
        const to = form.querySelector('#record-to');
        const reset = form.querySelector('[data-record-reset]');
        const dates = form.querySelector('[data-record-dates]');

        function updateDates() {
            dates.hidden = period.value !== 'custom';
            from.disabled = to.disabled = dates.hidden;
            to.min = from.value || '0001-01-01';
        }
        function showReset() {
            reset.hidden = !period.value && !kind.value && !search.value && requestedReview !== 'review'
                && !confirmedFilters.period && !confirmedFilters.kind && !confirmedFilters.search;
        }
        function apply() {
            if (!form.reportValidity()) return;
            const filters = {period: period.value, kind: kind.value, search: search.value.trim()};
            if (!dates.hidden) {
                filters.from = from.value;
                filters.to = to.value;
            }
            void window.updateTimeRecordsTable(1, undefined, filters);
        }
        function selectDay(day) {
            if (typeof day !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(day)) return false;
            from.value = to.value = day;
            if (!from.value) return false;
            search.value = kind.value = '';
            period.value = 'custom';
            updateDates();
            from.dispatchEvent(new Event('chrono-date-sync'));
            to.dispatchEvent(new Event('chrono-date-sync'));
            void window.updateTimeRecordsTable(1, 'all', {period: 'custom', kind: '', search: '', from: day, to: day});
            showReset();
            return true;
        }

        form.addEventListener('submit', event => { event.preventDefault(); apply(); });
        form.addEventListener('input', showReset);
        form.addEventListener('chrono-records-updated', showReset);
        from.addEventListener('input', updateDates);
        kind.addEventListener('change', apply);
        period.addEventListener('change', () => {
            updateDates();
            if (dates.hidden) requestAnimationFrame(apply);
            else requestAnimationFrame(() => (document.getElementById('record-from-display') || from).focus());
        });
        reset.addEventListener('click', () => {
            form.reset();
            updateDates();
            search.focus();
            void window.updateTimeRecordsTable(1, 'all', {period: '', kind: '', search: ''});
        });
        document.addEventListener('chrono-record-day', event => {
            if (selectDay(event.detail?.day)) search.focus();
        });
        form.hidden = false;
        updateDates();
        const day = new URLSearchParams(location.search).get('record_day');
        if (location.hash === '#record-search') search.focus();
        return selectDay(day);
    }

    function prepareTimeRecords(container) {
        container.querySelectorAll('.summary-row').forEach(row => {
            row.tabIndex = 0;
            row.setAttribute('role', 'button');
            const details = [...container.querySelectorAll('.details-row')]
                .find(detail => detail.dataset.date === row.dataset.date);
            if (!details) return;
            const expanded = expandedDates.has(row.dataset.date);
            row.setAttribute('aria-expanded', String(expanded));
            row.setAttribute('aria-label', `Arbeitszeiten vom ${row.dataset.date} ${expanded ? 'einklappen' : 'anzeigen'}`);
            details.style.display = expanded ? 'table-row' : 'none';
            row.querySelector('.fa-chevron-right')?.classList.toggle('rotate-90', expanded);
        });
        container.querySelectorAll('.btn-group button').forEach(button => {
            const text = button.textContent.trim();
            const labels = {'«': 'Erste Seite', '‹': 'Vorherige Seite', '›': 'Nächste Seite', '»': 'Letzte Seite'};
            button.setAttribute('aria-label', labels[text] || `Seite ${text}`);
            if (button.classList.contains('btn-active')) button.setAttribute('aria-current', 'page');
        });
    }

    // Same in-page Native date-range draft only, never stored or submitted here.
    // Laravel keeps its CSV form outside this replaceable table container.
    function csvPeriodControls(container) {
        const from = container.querySelector('#csv-period-from');
        const to = container.querySelector('#csv-period-to');
        const form = from?.form;
        const details = form?.closest('details');
        if (!form || to?.form !== form || !details || !container.contains(details)
            || from.type !== 'date' || to.type !== 'date'
            || from.name !== 'from' || to.name !== 'to'
            || form.method !== 'get' || form.getAttribute('action') !== 'export_csv.php') return null;
        return {from, to, details};
    }

    function tableMessage(container, message, retry = null) {
        let status = document.getElementById('time-records-message');
        if (!status) {
            status = document.createElement('p');
            status.id = 'time-records-message';
            status.setAttribute('role', 'status');
            status.setAttribute('aria-live', 'polite');
            container.before(status);
        }
        recordsRetry = retry;
        status.textContent = message;
        const panel = document.getElementById('time-records-feedback');
        const button = document.getElementById('time-records-retry');
        if (panel) panel.hidden = !message;
        if (button) {
            button.hidden = retry === null;
            button.setAttribute('aria-disabled', 'false');
        }
    }

    // Used by the existing server-rendered pagination buttons and attendance.js.
    window.updateTimeRecordsTable = async function(page, review, filters = requestedFilters) {
        const container = document.getElementById('timeRecordsContainer');
        if (!container) return true;
        const confirmedReview = container.dataset.review ?? 'all';
        const selectedReview = review ?? requestedReview ?? confirmedReview;
        if (!['all', 'review'].includes(selectedReview)) {
            tableMessage(container, 'Ungültige Listenansicht. Bitte Alle oder Prüfhinweise wählen.');
            return false;
        }
        // A refresh or old pagination click must not replace an in-flight
        // filter choice with the last confirmed view or an old-view page.
        const switchingView = selectedReview !== confirmedReview || filters !== confirmedFilters;
        const selectedPage = Math.max(1, Number.parseInt(switchingView ? '1'
            : page ?? requestedPage ?? container.dataset.page ?? '1', 10) || 1);
        requestedReview = selectedReview;
        requestedFilters = filters;
        requestedPage = selectedPage;
        const request = ++tableRequest;
        const retryButton = document.getElementById('time-records-retry');
        recordsRetry = null;
        retryButton?.setAttribute('aria-disabled', 'true');
        container.setAttribute('aria-busy', 'true');
        try {
            const query = new URLSearchParams({page: selectedPage});
            if (selectedReview === 'review') query.set('review', '1');
            for (const field of ['period', 'kind', 'from', 'to']) {
                if (filters[field]) query.set(field, filters[field]);
            }
            const headers = filters.search ? {'X-Chrono-Record-Search': encodeURIComponent(filters.search)} : {};
            const response = await fetch(`get_time_records.php?${query}`, {headers, cache: 'no-store', redirect: 'error'});
            if (!response.ok) throw new Error();
            const html = await response.text();
            if (request !== tableRequest) return true;
            const restorePaginationFocus = container.contains(document.activeElement)
                && document.activeElement.matches('[data-record-page], .btn-group button');
            const restoreFilterFocus = container.contains(document.activeElement)
                && document.activeElement.matches('[data-record-review-filter]');
            // Capture at the last possible moment, AFTER the latest-response guard:
            // an edit/clear while fetch was pending must win over its older value.
            const csvControls = csvPeriodControls(container);
            const csvDraft = csvControls ? {
                from: csvControls.from.value, to: csvControls.to.value,
                open: csvControls.details.open,
                focus: document.activeElement === csvControls.from ? 'from'
                    : document.activeElement === csvControls.to ? 'to' : null,
            } : null;
            container.innerHTML = html;
            if (csvDraft) {
                const currentCsv = csvPeriodControls(container);
                if (currentCsv) {
                    currentCsv.from.value = csvDraft.from;
                    currentCsv.to.value = csvDraft.to;
                    currentCsv.details.open = csvDraft.open;
                    if (csvDraft.focus) currentCsv[csvDraft.focus].focus();
                }
            }
            const reviewControl = container.querySelector('[data-record-review-filter]');
            container.dataset.page = reviewControl?.dataset.page ?? String(selectedPage);
            container.dataset.review = selectedReview;
            requestedReview = selectedReview;
            requestedPage = container.dataset.page;
            confirmedFilters = filters;
            document.getElementById('record-filters')?.dispatchEvent(new Event('chrono-records-updated'));
            prepareTimeRecords(container);
            if (restorePaginationFocus) container.querySelector('[aria-current="page"]')?.focus();
            if (restoreFilterFocus) reviewControl?.focus();
            if (document.activeElement === retryButton) container.querySelector('#time-records-title')?.focus();
            tableMessage(container, '');
            return true;
        } catch (_) {
            if (request === tableRequest) {
                const reviewControl = container.querySelector('[data-record-review-filter]');
                if (reviewControl) reviewControl.value = container.dataset.review ?? 'all';
                requestedReview = container.dataset.review ?? 'all';
                requestedFilters = confirmedFilters;
                requestedPage = container.dataset.page ?? '1';
                const loading = container.querySelector('[data-records-loading]');
                if (loading) loading.hidden = true;
                tableMessage(container, 'Buchungen konnten nicht geladen werden.', {
                    page: selectedPage, review: selectedReview, filters,
                });
            }
            return false;
        } finally {
            if (request === tableRequest) container.removeAttribute('aria-busy');
        }
    };

    // The download endpoint remains server-authoritative and already CSV-safe.
    window.exportToCSV = function() { window.location.assign('export_csv.php'); };

    ready(() => {
        // Native task dialogs retain ordinary URL links as a no-script fallback.
        document.querySelectorAll('[data-home-dialog]').forEach(link => {
            const dialog = document.getElementById(link.dataset.homeDialog);
            if (!(dialog instanceof HTMLDialogElement)) return;
            link.addEventListener('click', event => {
                event.preventDefault();
                if (!dialog.open) dialog.showModal();
            });
        });
        document.querySelectorAll('.chrono-home-dialog').forEach(dialog => {
            dialog.querySelectorAll('[data-close-home-dialog]').forEach(close => close.addEventListener('click', event => {
                event.preventDefault(); dialog.close();
            }));
            if (dialog.hasAttribute('data-open-home-dialog')) {
                dialog.close(); dialog.showModal();
            }
        });
        document.addEventListener('click', event => {
            document.querySelectorAll('.chrono-ledger-export[open]').forEach(menu => {
                if (!menu.contains(event.target)) menu.open = false;
            });
        });
        document.addEventListener('keydown', event => {
            if (event.key !== 'Escape') return;
            document.querySelectorAll('.chrono-ledger-export[open]').forEach(menu => {
                menu.open = false; menu.querySelector('summary').focus();
            });
        });
        document.querySelectorAll('.main-title').forEach(title => {
            title.addEventListener('click', () => {
                const content = title.nextElementSibling;
                if (!content?.classList.contains('toggle-content')) return;
                if (window.jQuery) window.jQuery(content).slideToggle();
                else content.hidden = !content.hidden;
                const icon = title.querySelector('i.fas');
                icon?.classList.toggle('fa-chevron-down');
                icon?.classList.toggle('fa-chevron-up');
            });
        });

        document.getElementById('importDbButton')?.addEventListener('click', () => {
            document.getElementById('importModal')?.showModal();
        });
        document.getElementById('importButton')?.addEventListener('click', event => {
            const file = document.getElementById('dbFile');
            if (file?.files?.length) return;
            event.preventDefault();
            if (window.Swal) window.Swal.fire({icon: 'warning', title: 'Keine Datei ausgewählt', text: 'Bitte wählen Sie eine Datei aus.', confirmButtonText: 'OK'});
        });

        const container = document.getElementById('timeRecordsContainer');
        if (container) {
            document.getElementById('time-records-retry')?.addEventListener('click', () => {
                if (recordsRetry) void window.updateTimeRecordsTable(recordsRetry.page, recordsRetry.review, recordsRetry.filters);
            });
            container.addEventListener('change', event => {
                if (event.target.matches('[data-record-review-filter]')) {
                    void window.updateTimeRecordsTable(1, event.target.value);
                }
            });
            container.addEventListener('click', event => {
                const pageButton = event.target.closest('[data-record-page]');
                if (pageButton) {
                    if (!pageButton.hasAttribute('aria-current')) void window.updateTimeRecordsTable(pageButton.dataset.recordPage);
                    return;
                }
                if (event.target.closest('a, button, input, select, textarea')) return;
                const row = event.target.closest('.summary-row');
                if (!row) return;
                const date = row.dataset.date;
                if (expandedDates.has(date)) expandedDates.delete(date);
                else expandedDates.add(date);
                prepareTimeRecords(container);
            });
            container.addEventListener('keydown', event => {
                if ((event.key === 'Enter' || event.key === ' ') && event.target.matches('.summary-row')) {
                    event.preventDefault();
                    event.target.click();
                }
            });
            if (prepareRecordFilters()) return;
            if (container.querySelector('table')) prepareTimeRecords(container);
            else void window.updateTimeRecordsTable(1);
        }
    });
})();
