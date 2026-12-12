/* One server-authoritative attendance controller for the familiar header and
 * start page. No client timestamps or localStorage work-time calculations.
 */
(() => {
    'use strict';
    function newEventId() {
        const source = globalThis.crypto;
        if (typeof source?.randomUUID === 'function') return source.randomUUID();
        if (typeof source?.getRandomValues === 'function') {
            const bytes = new Uint8Array(16);
            source.getRandomValues(bytes);
            return Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
        }
        throw new Error('Buchung konnte nicht vorbereitet werden. Bitte die Seite neu laden.');
    }
    function validStartMetadata(body) {
        const present = Object.hasOwn(body, 'location') || Object.hasOwn(body, 'note');
        if (!present) return true; // Exact legacy pending requests remain valid and unchanged.
        return body.action === 'start'
            && (!Object.hasOwn(body, 'location') || ['office', 'home_office', 'business_trip'].includes(body.location))
            && (!Object.hasOwn(body, 'note') || (typeof body.note === 'string'
                && (body.note === '' || new TextEncoder().encode(body.note).length <= 1000) && !/[\x00-\x1F\x7F]/.test(body.note)
                && !['Urlaub', 'Krankheit', 'Feiertag'].includes(body.note)));
    }
    function nondefaultStartMetadata(body) {
        return (body.location ?? 'office') !== 'office' || (body.note ?? '') !== '';
    }
    function acknowledgedStartMetadata(body, data) {
        return !nondefaultStartMetadata(body) || (data.start_metadata?.location === (body.location ?? 'office')
            && data.start_metadata?.note === (body.note ?? ''));
    }

    // Pure display helpers. Exact own session/pause seconds come from one server
    // snapshot. Browser ticks never become booking inputs or credited balances.
    function liveSessionSnapshot(timing, state, record, observedMillis) {
        if (!timing || timing.version !== 1 || !['working', 'paused'].includes(state)
            || timing.state !== state || typeof record !== 'string' || !/^[1-9][0-9]*$/.test(record)
            || timing.record_id !== record || !Number.isFinite(observedMillis) || observedMillis < 0
            || !['as_of_epoch', 'started_at_epoch', 'closed_pause_seconds', 'elapsed_work_seconds'].every(
                key => Number.isSafeInteger(timing[key]) && timing[key] >= 0)
            || timing.started_at_epoch > timing.as_of_epoch) return null;
        const pause = timing.pause_started_at_epoch;
        if (state === 'paused' ? !Number.isSafeInteger(pause) || pause < timing.started_at_epoch || pause > timing.as_of_epoch
            : pause !== null) return null;
        const expected = (pause ?? timing.as_of_epoch) - timing.started_at_epoch - timing.closed_pause_seconds;
        if (expected < 0 || expected !== timing.elapsed_work_seconds) return null;
        return {state, record, seconds: timing.elapsed_work_seconds, observedMillis};
    }
    function liveSessionSeconds(snapshot, monotonicMillis) {
        if (!snapshot || !Number.isFinite(monotonicMillis) || monotonicMillis < snapshot.observedMillis
            || monotonicMillis - snapshot.observedMillis > 90000) return null;
        const seconds = snapshot.seconds + (snapshot.state === 'working' ? Math.floor((monotonicMillis - snapshot.observedMillis) / 1000) : 0);
        return Number.isSafeInteger(seconds) && seconds >= 0 ? seconds : null;
    }
    function formatLiveSession(seconds) {
        if (!Number.isSafeInteger(seconds) || seconds < 0) return '—';
        return [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
            .map(value => String(value).padStart(2, '0')).join(':');
    }

    const ready = callback => document.readyState === 'loading'
        ? document.addEventListener('DOMContentLoaded', callback, {once: true}) : callback();
    ready(() => {
        // A second script tag must not register a second booking handler.
        if (['ready', 'blocked'].includes(document.documentElement.dataset.attendanceController)) return;
        const initial = document.querySelector('[data-attendance-state], #actions[data-state]');
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        const userId = Number(document.body?.dataset.attendanceUser);
        if (!initial || !token || !Number.isSafeInteger(userId) || userId < 1) return;
        document.documentElement.dataset.attendanceController = 'ready';

        const labels = {absent: 'Nicht eingestempelt', working: 'Arbeitszeit läuft', paused: 'Pause läuft'};
        const allowed = {absent: ['start'], working: ['pause_start', 'end'], paused: ['pause_end', 'end']};
        const buttonSelector = '[data-attendance-action], #actions [data-action]';
        const pendingKey = 'chrono-attendance-pending';
        const recordString = value => typeof value === 'string' && /^[1-9][0-9]*$/.test(value);
        let state = initial.dataset.attendanceState || initial.dataset.state;
        if (!Object.hasOwn(allowed, state)) state = 'absent';
        let expectedRecord = state !== 'absent' && recordString(document.body.dataset.attendanceRecord)
            ? document.body.dataset.attendanceRecord : null;
        let busy = false, refreshing = null, revision = 0, pending = null, supportsStartMetadata = false;
        let pendingVerified = true, storedPending = null;
        const liveSession = document.querySelector('[data-live-session]');
        const liveSessionValue = liveSession?.querySelector('[data-live-session-value]');
        let sessionClock = null;
        const todayRoot = document.querySelector('[data-today-progress]');
        let todayClock = null, todayLoaded = false;
        const hoursMinutes = seconds => {
            const minutes = Math.floor(seconds / 60);
            return String(Math.floor(minutes / 60)).padStart(2,'0') + ':' + String(minutes % 60).padStart(2,'0');
        };
        function updateTodayProgress(value, observedMillis) {
            todayLoaded = true;
            todayClock = value && value.version === 1 && typeof value.advancing === 'boolean'
                && ['work_seconds','credit_seconds','target_seconds','as_of_epoch'].every(key => Number.isSafeInteger(value[key]) && value[key] >= 0)
                && value.target_seconds <= 86400 && Number.isSafeInteger(value.work_seconds + value.credit_seconds)
                ? {...value, observedMillis} : null;
        }
        function renderTodayProgress() {
            if (!todayRoot) return;
            const elapsed = todayClock ? performance.now() - todayClock.observedMillis : -1;
            const valid = todayClock && elapsed >= 0 && elapsed <= 90000 && !busy && !pending && pendingVerified;
            const meter = todayRoot.querySelector('[data-today-meter]');
            const credit = todayRoot.querySelector('[data-today-credit]');
            const output = todayRoot.querySelector('[data-today-value]');
            if (!valid) {
                output.textContent = '—'; meter.hidden = true; credit.hidden = true;
                todayRoot.querySelector('[data-today-remaining]').textContent = todayLoaded && !todayClock && !busy && !pending ? 'Tagesstand nicht verfügbar' : 'Tagesstand wird geprüft'; return;
            }
            const total = todayClock.work_seconds + todayClock.credit_seconds + (todayClock.advancing ? Math.floor(elapsed/1000) : 0);
            output.textContent = hoursMinutes(total) + ' h';
            todayRoot.querySelector('[data-today-label]').textContent = todayClock.credit_seconds ? 'Heute angerechnet' : 'Heute gearbeitet';
            credit.hidden = todayClock.credit_seconds === 0;
            credit.textContent = 'Davon Gutschrift: ' + hoursMinutes(todayClock.credit_seconds) + ' h';
            meter.hidden = todayClock.target_seconds === 0;
            meter.max = Math.max(1,todayClock.target_seconds); meter.value = Math.min(total,meter.max);
            todayRoot.querySelector('[data-today-remaining]').textContent = todayClock.target_seconds === 0 ? 'Heute kein Tagesziel'
                : total >= todayClock.target_seconds ? 'Tagesziel erreicht' : 'Noch ' + hoursMinutes(Math.ceil((todayClock.target_seconds-total)/60)*60) + ' h zum Tagesziel';
        }

        function renderLiveSession() {
            renderTodayProgress();
            if (!liveSession || !liveSessionValue) return;
            liveSession.hidden = state === 'absent';
            const current = !busy && !pending && pendingVerified && sessionClock && sessionClock.record === expectedRecord && sessionClock.state === state;
            liveSessionValue.textContent = formatLiveSession(current ? liveSessionSeconds(sessionClock, performance.now()) : null);
        }
        function updateLiveSession(data, observedMillis) {
            sessionClock = liveSessionSnapshot(data.live_timing, data.state, data.expected_record, observedMillis);
            updateTodayProgress(data.today_progress, observedMillis);
            renderLiveSession();
        }
        const actionOf = button => button.dataset.attendanceAction || button.dataset.action;
        const buttons = () => [...document.querySelectorAll(buttonSelector)];

        // Preserve this exact event for a safe retry after an interrupted request
        // or same-tab navigation. Reuse requires both the server-rendered account
        // ID and the CSRF token to match; login can retain an existing token.
        function blockUnverifiedPending() {
            pendingVerified = false;
            document.documentElement.dataset.attendanceController = 'blocked';
            buttons().forEach(button => { button.disabled = true; });
            message('Buchung gesperrt. Bitte Anmeldung und letzte Buchung prüfen, dann neu laden.');
        }
        try {
            const raw = sessionStorage.getItem(pendingKey);
            const stored = raw === null ? null : JSON.parse(raw);
            if (raw !== null) {
                if (stored?.userId !== userId || stored.session !== token
                    || typeof stored.event?.event_id !== 'string' || !/^[A-Za-z0-9_-]{16,80}$/.test(stored.event.event_id)
                    || !['start', 'pause_start', 'pause_end', 'end'].includes(stored.event?.action)
                    || !['0', '1'].includes(stored.event?.confirm_end_pause)
                    || (Object.hasOwn(stored.event, 'expected_record') && !recordString(stored.event.expected_record))
                    || !validStartMetadata(stored.event)) {
                    blockUnverifiedPending();
                    // Preserve foreign/malformed values, never delete to unblock.
                } else {
                    storedPending = raw;
                    pending = stored.event; // Legacy omission must replay unchanged, never bind to a new record.
                }
            }
        } catch (ignored) {
            // Even if storage becomes readable later, a new event must not
            // overwrite an older uncertain event that this document never saw.
            blockUnverifiedPending();
        }
        function rememberPending() {
            try {
                // A page restored from the back/forward cache must not overwrite
                // another page's newer attempt or replay one already settled.
                if (sessionStorage.getItem(pendingKey) !== storedPending) {
                    blockUnverifiedPending();
                    return false;
                }
                const value = pending ? JSON.stringify({userId, session: token, event: pending}) : null;
                if (value === null) sessionStorage.removeItem(pendingKey);
                else sessionStorage.setItem(pendingKey, value);
                if (sessionStorage.getItem(pendingKey) !== value) return false;
                storedPending = value;
                return true;
            } catch (ignored) { return false; }
        }
        function settlePending() {
            pending = null;
            if (!rememberPending()) blockUnverifiedPending();
        }
        function clearStartFields() {
            document.querySelectorAll('[data-start-metadata]').forEach(fields => {
                fields.querySelector('#attendance-location').value = 'office';
                fields.querySelector('#attendance-note').value = '';
            });
        }
        function recoverReceipt(receipt) {
            if (!pending || receipt?.event_id !== pending.event_id || receipt.action !== pending.action
                || (receipt.start_metadata?.location ?? 'office') !== (pending.location ?? 'office')
                || (receipt.start_metadata?.note ?? '') !== (pending.note ?? '')) return false;
            const stamp = new Date(receipt.local_time);
            if (typeof receipt.local_time !== 'string' || Number.isNaN(stamp.getTime())) return false;
            const time = stamp.toLocaleString('de-DE', {day:'2-digit', month:'2-digit', year:'numeric',
                hour:'2-digit', minute:'2-digit', timeZone:'Europe/Berlin'});
            if (pending.action === 'start') clearStartFields();
            settlePending();
            if (pendingVerified) {
                message([`Buchung bestätigt · ${time}`, receipt.pause_warning,
                    receipt.overlap_warning ? 'Überschneidung prüfen.' : ''].filter(Boolean).join(' '));
            }
            return true;
        }
        async function request(url, options = {}) {
            const controller = new AbortController();
            const timeout = window.setTimeout(() => controller.abort(), 15000);
            try { return await fetch(url, {...options, signal: controller.signal}); }
            catch (error) {
                throw new Error(error.name === 'AbortError' ? 'Keine Antwort vom Server erhalten.' : 'Verbindung zum Server unterbrochen.');
            } finally { window.clearTimeout(timeout); }
        }
        async function readJson(response) {
            try { return await response.json(); }
            catch (error) { throw responseError('Keine gültige Serverantwort erhalten. Bitte neu laden und Anmeldung prüfen.', response); }
        }
        function responseError(text, response) {
            let requestId = null;
            try {
                if (Number.isInteger(response.status) && response.status >= 500 && response.status <= 599) {
                    const value = response.headers?.get?.('X-Request-ID');
                    if (typeof value === 'string' && value.length === 32 && /^[a-f0-9]+$/.test(value)) requestId = value;
                }
            } catch (ignored) { /* Best-effort presentation must not replace the original error. */ }
            return new Error(requestId === null ? text : `${text} Anfragekennung: ${requestId} (kein Buchungsnachweis).`);
        }
        function message(text) {
            const inline = document.getElementById('message');
            const global = document.getElementById('attendance-message');
            if (inline) inline.textContent = text;
            if (global) global.textContent = inline ? '' : text;
        }
        // Presentation only: fresh amounts come from a server snapshot, never from
        // remembered numbers or browser arithmetic. Forms remain untouched.
        const reportPeriods = ['all', 'week', 'month', 'year'];
        let reportFinality = null;
        let reportRefreshNeeded = false;
        const reportValues = () => [...document.querySelectorAll('[data-report-period]')];
        function reportNotice() {
            const notice = document.getElementById('report-finality-notice');
            const copy = document.querySelector('[data-report-finality-message]');
            if (!notice || !copy) return;
            const unresolved = reportFinality && reportPeriods.some(period => reportFinality[period]);
            const stale = reportRefreshNeeded || reportValues().some(element => element.dataset.reportPresentation === 'refresh-needed');
            if (unresolved) {
                copy.textContent = 'Arbeitszeit und Abwesenheit überschneiden sich. Betroffene Summen bitte über einen Korrekturantrag klären.';
                notice.hidden = false;
            } else if (stale) {
                copy.textContent = 'Auswertung wird aktualisiert. Falls die Anzeige stehen bleibt, die Seite neu laden.';
                notice.hidden = false;
            } else if (reportFinality) { notice.hidden = true; }
        }
        function invalidateReportValues() {
            reportFinality = null;
            reportRefreshNeeded = true;
            reportValues().forEach(element => {
                element.dataset.reportPresentation = 'refresh-needed';
                element.textContent = 'Aktualisierung nötig';
                element.classList.remove('text-success', 'text-error');
            });
            reportNotice();
        }
        function applyReportFinality(value) {
            if (!value || !reportPeriods.every(period => typeof value[period] === 'boolean')) { invalidateReportValues(); return; }
            reportFinality = value;
            reportValues().forEach(element => {
                const period = element.dataset.reportPeriod;
                if (value[period]) {
                    element.dataset.reportPresentation = 'unresolved';
                    element.textContent = 'Klärung offen';
                    element.classList.remove('text-success', 'text-error');
                } else if (element.dataset.reportPresentation === 'unresolved') {
                    element.dataset.reportPresentation = 'refresh-needed';
                    element.textContent = 'Aktualisierung nötig';
                }
            });
            reportNotice();
        }
        function applyHomeBalance(value) {
            const element = document.querySelector('[data-home-balance]');
            if (!element) return;
            if (!reportFinality || !value || typeof value.label !== 'string'
                || (reportFinality.all && value.presentation !== 'unresolved')
                || !['current', 'unresolved', 'incomplete'].includes(value.presentation)
                || (value.positive !== null && typeof value.positive !== 'boolean')) {
                invalidateReportValues(); return;
            }
            element.textContent = value.label;
            element.dataset.reportPresentation = value.presentation;
            element.classList.remove('text-success', 'text-error');
            if (value.presentation === 'current' && value.label !== '00:00' && value.positive !== null) {
                if (value.positive) element.classList.add('text-success');
            }
            reportRefreshNeeded = false;
            reportNotice();
        }
        function render(nextState = state, nextRecord = expectedRecord) {
            if (!pendingVerified) return; // An absence refresh must not unlock attendance.
            if (!Object.hasOwn(allowed, nextState)) throw new Error('Unbekannter Anwesenheitsstatus. Bitte Seite neu laden.');
            state = nextState;
            expectedRecord = state !== 'absent' && recordString(nextRecord) ? nextRecord : null;
            const illustration = document.querySelector('[data-live-session-image]');
            if (illustration) illustration.setAttribute('src', 'assets/illustrations/' + ({working: 'focus-work.png', paused: 'calm-break.png', absent: 'day-complete.png'})[state]);
            document.querySelectorAll('[data-attendance-state]').forEach(element => { element.dataset.attendanceState = state; });
            const actions = document.getElementById('actions');
            if (actions) actions.dataset.state = state;
            document.querySelectorAll('[data-attendance-status], #status').forEach(element => { element.textContent = labels[state]; });
            document.querySelectorAll('[data-start-metadata]').forEach(fields => {
                fields.disabled = busy || Boolean(pending) || state !== 'absent' || !supportsStartMetadata;
                if (pending?.action === 'start') {
                    fields.querySelector('#attendance-location').value = pending.location ?? 'office';
                    fields.querySelector('#attendance-note').value = pending.note ?? '';
                }
            });
            renderLiveSession();
            buttons().forEach(button => {
                const action = actionOf(button);
                // An uncertain event must be acknowledged with the same ID,
                // even if a later status snapshot already reflects its effect.
                button.hidden = pending ? action !== pending.action : !allowed[state].includes(action);
                button.disabled = busy || (!pending && action !== 'start' && expectedRecord === null);
                button.classList.toggle('loading', busy && action === pending?.action);
            });
        }
        function recentCorrectionId(record) {
            const maximum = '9223372036854775807'; // Existing positive SQLite row-ID range, not a new writer rule.
            const exactId = value => recordString(value) && !/[^0-9]/.test(value) && (value.length < maximum.length
                || (value.length === maximum.length && value <= maximum));
            if (Object.hasOwn(record, 'id_string')) {
                const exact = record.id_string;
                if (!exactId(exact)) return null; // A malformed additive field must not fall back to another ID.
                if (typeof record.id === 'string') return record.id === exact ? exact : null;
                // Number checks only consistency of the already-lossy legacy wire field; it never constructs the link.
                return typeof record.id === 'number' && Number.isInteger(record.id) && record.id > 0
                    && Number(exact) === record.id ? exact : null;
            }
            if (exactId(record.id)) return record.id; // Legacy string IDs are already exact.
            return Number.isSafeInteger(record.id) && record.id > 0 ? String(record.id) : null;
        }
        function renderRecent(records) {
            const body = document.getElementById('recent-records');
            if (!body || !Array.isArray(records)) return;
            const fragment = document.createDocumentFragment();
            for (const record of records) {
                const row = document.createElement('tr');
                const values = [record.absence_kind || 'Arbeitszeit', record.absence_kind
                    ? `${String(record.startzeit).slice(0, 10)} · ${record.planned_minutes} Sollminuten` : record.startzeit,
                record.absence_kind ? 'Gutschrift' : record.endzeit || 'Läuft', record.pause];
                for (const value of values) {
                    const cell = document.createElement('td');
                    cell.textContent = value ?? '';
                    row.append(cell);
                }
                const cell = document.createElement('td'), correctionId = recentCorrectionId(record);
                if (correctionId === null) {
                    cell.textContent = 'Buchung nicht eindeutig verlinkbar.';
                } else {
                    const link = document.createElement('a');
                    link.href = `adjustments.php?record_id=${correctionId}`;
                    link.textContent = 'Beantragen';
                    cell.append(link);
                }
                row.append(cell); fragment.append(row);
            }
            body.replaceChildren(fragment);
        }
        async function refresh(includeTable = false) {
            if (busy) return;
            // Overlapping focus/pageshow events share one read. A mutation's
            // revision invalidates any older response still in flight.
            if (!refreshing) {
                const startedAt = revision;
                refreshing = (async () => {
                    const headers = {};
                    if (pending && pendingVerified) {
                        headers['X-CSRF-Token'] = token;
                        headers['X-Chrono-Receipt'] = [pending.event_id, pending.action,
                            pending.confirm_end_pause, pending.expected_record ?? ''].join('/');
                    }
                    const response = await request('attendance.php?format=status' + (document.querySelector('[data-home-balance]') ? '&home_balance=1' : ''), {cache: 'no-store', redirect: 'error', headers});
                    const observedMillis = performance.now();
                    if (!response.ok) throw responseError('Anzeige konnte nicht aktualisiert werden. Bitte Seite neu laden.', response);
                    const data = await readJson(response);
                    if (!data.success || !Object.hasOwn(allowed, data.state)
                        || (data.state === 'absent' ? data.expected_record !== null : !recordString(data.expected_record))) {
                        throw new Error('Anwesenheitsstatus und Sitzungsbindung konnten nicht geladen werden. Bitte neu laden.');
                    }
                    if (startedAt !== revision || busy || !pendingVerified) return null;
                    const recovered = recoverReceipt(data.receipt);
                    supportsStartMetadata = data.start_metadata_version === 1;
                    render(data.state, data.expected_record);
                    updateLiveSession(data, observedMillis);
                    renderRecent(data.records);
                    applyReportFinality(data.report_finality);
                    applyHomeBalance(data.home_balance);
                    return recovered;
                })().finally(() => { refreshing = null; });
            }
            const recovered = await refreshing;
            // A read begun before the punch cannot acknowledge that punch.
            if (recovered === null) {
                if (!busy && pendingVerified) return refresh(includeTable);
                return;
            }
            if ((includeTable || recovered) && typeof window.updateTimeRecordsTable === 'function') {
                const updated = await window.updateTimeRecordsTable();
                if (!updated) throw new Error('Arbeitszeittabelle konnte nicht aktualisiert werden.');
            }
        }
        function refreshQuietly() {
            if (!document.hidden && !busy) void refresh().catch(error => { invalidateReportValues(); message(error.message); });
        }

        document.addEventListener('click', async event => {
            const button = event.target.closest(buttonSelector);
            if (!pendingVerified || !button || button.hidden || button.disabled || busy) return;
            event.preventDefault();
            const action = actionOf(button);
            if (pending && pending.action !== action) {
                message('Unbestätigte Buchung zuerst mit derselben Aktion erneut versuchen.');
                return;
            }
            if (!pending && !allowed[state].includes(action)) return;
            if (!pending && action !== 'start' && expectedRecord === null) {
                message('Sitzungsbindung noch nicht bestätigt. Bitte Status neu laden.');
                return;
            }
            const endPause = action === 'end' && state === 'paused';
            if (endPause && !pending && !window.confirm('Pause und Arbeitszeit gemeinsam beenden?')) return;
            if (!pending) {
                let eventId;
                try { eventId = newEventId(); }
                catch (error) { message(error.message); return; }
                const metadata = action === 'start' ? {location: document.getElementById('attendance-location')?.value ?? 'office',
                    note: document.getElementById('attendance-note')?.value ?? ''} : {};
                if (!validStartMetadata({action, ...metadata})) { message('Arbeitsort oder Notiz ungültig. Maximal 1000 UTF-8-Bytes; keine Steuerzeichen oder reservierten Abwesenheitswerte.'); return; }
                if (nondefaultStartMetadata(metadata) && !supportsStartMetadata) { message('Dieser Server bestätigt Arbeitsort und Notiz noch nicht. Status aktualisieren; keine Buchung gesendet.'); return; }
                pending = {event_id: eventId, action, confirm_end_pause: endPause ? '1' : '0',
                    ...(action === 'start' ? nondefaultStartMetadata(metadata) ? metadata : {} : {expected_record: expectedRecord})};
            }
            if (nondefaultStartMetadata(pending) && !supportsStartMetadata) {
                render(); message('Dieser Server bestätigt Arbeitsort und Notiz noch nicht. Unbestätigten Vorgang unverändert behalten und Serverstatus prüfen.'); return;
            }
            // Applies to new events AND retries. Failure keeps the same in-page
            // identity and any stored uncertain event, but sends no mutation.
            if (!rememberPending()) {
                if (!pendingVerified) return;
                render();
                message('Nicht gesendet. Bitte Browserspeicher prüfen und dieselbe Aktion erneut versuchen.');
                return;
            }
            busy = true; revision++; render();
            let confirmed = false;
            try {
                const response = await request('attendance.php', {method: 'POST', redirect: 'error',
                    body: new URLSearchParams({...pending, csrf_token: token})});
                const data = await readJson(response);
                // Only an explicit application rejection can retire this ID.
                // A proxy error, throttling or a broken response is inconclusive.
                if ([400, 409].includes(response.status) && data?.success === false && typeof data.message === 'string') {
                    expectedRecord = null;
                    settlePending();
                }
                if (!response.ok) throw responseError(data.message || 'Buchung wurde nicht bestätigt.', response);
                if (!data.success || data.event_id !== pending.event_id || !Object.hasOwn(allowed, data.state) || !acknowledgedStartMetadata(pending, data)) throw new Error('Keine gültige Buchungsbestätigung erhalten. Dieselbe Aktion erneut versuchen.');
                if (pending.action === 'start') clearStartFields();
                settlePending();
                if (!pendingVerified) return;
                confirmed = true;
                render(data.state, null); // Cached acknowledgment is not a current session binding.
                // Any confirmed end changes completed totals; invalidate until a fresh server read.
                // This may be a historical cached warning. It proves neither a
                // current conflict nor current numeric totals; the fresh read
                // below owns current period flags. Invalidate before it can fail.
                if (action === 'end' || data.overlap_warning) invalidateReportValues();
                const stamp = typeof data.local_time === 'string' ? new Date(data.local_time) : null;
                const time = stamp && !Number.isNaN(stamp.getTime()) ? stamp.toLocaleTimeString(document.documentElement.lang || 'de', {hour:'2-digit',minute:'2-digit',timeZone:'Europe/Berlin'}) : '';
                message([data.overlap_warning ? 'Gebucht. Auswertung prüfen.' : data.message, time].filter(Boolean).join(' '));
            } catch (error) {
                // A lost/malformed end acknowledgement may already be committed.
                // Keep its exact pending event, but never leave old numbers
                // looking final while waiting for that same-event retry/read.
                if (pending?.action === 'end') invalidateReportValues();
                message(pending ? `${error.message || 'Keine Bestätigung erhalten.'} Dieselbe Aktion erneut versuchen.`
                    : error.message || 'Buchung wurde nicht bestätigt.');
            } finally {
                busy = false; render();
            }
            if (pendingVerified) {
                // After a lost reply only read the server's receipt. Mutations
                // always require an explicit click with the same event ID.
                try { await refresh(confirmed || !pending); }
                catch (error) { message(`${confirmed ? 'Buchung bestätigt. ' : ''}${error.message}`); }
            }
        });

        const absenceForm = document.getElementById('absence-form');
        let absenceBusy = false;
        absenceForm?.addEventListener('submit', async event => {
            event.preventDefault();
            if (absenceBusy) return;
            const status = document.getElementById('absence-message');
            const submitters = [...absenceForm.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]')];
            absenceBusy = true; submitters.forEach(button => { button.disabled = true; });
            try {
                const response = await request('save.php', {method: 'POST', redirect: 'error', body: new FormData(absenceForm)});
                const data = await readJson(response);
                if (status) status.textContent = data.message || 'Keine Bestätigung erhalten.';
                if (response.ok && data.success) {
                    // Status/table refreshes do not replace numeric report values.
                    invalidateReportValues();
                    absenceForm.reset();
                    const vacationCommand = absenceForm.elements.namedItem('vacation_command_id');
                    if (vacationCommand instanceof HTMLInputElement && /^[a-f0-9]{32}$/.test(data.next_command_id || '')) {
                        vacationCommand.value = data.next_command_id;
                        vacationCommand.defaultValue = data.next_command_id;
                    }
                    try { await refresh(true); }
                    catch (error) { if (status) status.textContent += ` ${error.message}`; }
                }
            } catch (error) {
                if (status) status.textContent = 'Keine Bestätigung erhalten. Seite neu laden und vorhandene Buchungen prüfen.';
            } finally {
                absenceBusy = false; submitters.forEach(button => { button.disabled = false; });
            }
        });

        // The independent native absence form retains its existing inline handler.
        // Only attendance stays blocked until deliberate reload after clarification.
        if (!pendingVerified) return;
        render();
        if (pending) {
            if (pending.action === 'end') invalidateReportValues();
            message('Bestätigung ausstehend. Bei Bedarf dieselbe Buchung erneut senden.');
        }
        window.addEventListener('pageshow', refreshQuietly);
        window.addEventListener('focus', refreshQuietly);
        document.addEventListener('visibilitychange', refreshQuietly);
        if (liveSession) window.setInterval(renderLiveSession, 1000);
        window.setInterval(refreshQuietly, 30000);
        refreshQuietly();
    });
})();
