'use strict';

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


// Both bundles use the same controller; only their existing storage API differs.
const extensionStorage = typeof browser !== 'undefined' ? browser.storage.local : null;
const sessionKeys = ['authToken', 'authApiUrl', 'authUserId', 'password', 'latestEntryId'];
const pendingKey = 'attendancePending';
const allowedActions = {absent: ['start'], working: ['pause_start', 'end'], paused: ['pause_end', 'end']};
let apiUrl = null, authToken = null, currentUser = null;
let attendanceState = null, attendanceRecordId = null, statusKnown = false, supportsRecordBinding = false, supportsStartMetadata = false;
let pendingEvent = null, busy = false, refreshing = null, sessionVersion = 0;
let pendingLookupFailed = false;
let latestReadVersion = 0;
let storageQueue = Promise.resolve();
const requests = new Set();

function changeSaved(change) {
    const operation = storageQueue.then(change);
    storageQueue = operation.catch(() => {});
    return operation;
}
async function readSaved(keys) {
    await storageQueue;
    if (extensionStorage) return extensionStorage.get(keys);
    const result = {};
    for (const key of keys) {
        const value = localStorage.getItem(key);
        if (value !== null) result[key] = key === pendingKey ? JSON.parse(value) : value;
    }
    return result;
}
function writeSaved(values) {
    return changeSaved(async () => {
        if (extensionStorage) await extensionStorage.set(values);
        else for (const [key, value] of Object.entries(values)) {
            localStorage.setItem(key, key === pendingKey ? JSON.stringify(value) : String(value));
        }
    });
}
function removeSaved(keys) {
    return changeSaved(async () => {
        // Remove historical copies too, not just the currently selected adapter.
        for (const key of keys) localStorage.removeItem(key);
        if (extensionStorage) await extensionStorage.remove(keys);
    });
}
function validateApiUrl(value) {
    const input = String(value).trim();
    // Check the typed path before URL normalizes dot segments or backslashes.
    if (!/^https:\/\/[^\s/?#@\\]+\/api\.php\/?$/i.test(input)) {
        throw new Error('Bitte die HTTPS-Adresse mit /api.php am Ende eingeben.');
    }
    let url;
    try { url = new URL(input); }
    catch (error) { throw new Error('Bitte eine gültige HTTPS-API-Adresse eingeben.'); }
    if (url.protocol !== 'https:' || url.username || url.password || url.search || url.hash
        || url.pathname.replace(/\/$/, '') !== '/api.php') {
        throw new Error('Die Zieladresse muss HTTPS verwenden und auf /api.php enden, ohne Zugangsdaten, Parameter oder Fragment.');
    }
    return `${url.origin}/api.php`;
}
function snapshot() { return {version: sessionVersion, apiUrl, token: authToken}; }
function isCurrent(context) {
    return context.version === sessionVersion && context.apiUrl === apiUrl && context.token === authToken;
}
function staleError() { return Object.assign(new Error('Veraltete Anfrage verworfen.'), {stale: true}); }

// Redirects must never forward a password or bearer token to a different target.
async function request(endpoint, options = {}, authenticated = true, context = snapshot()) {
    if (!isCurrent(context)) throw staleError();
    const target = validateApiUrl(context.apiUrl);
    if (authenticated && !context.token) throw new Error('Bitte zuerst anmelden.');
    const controller = new AbortController();
    requests.add(controller);
    const timeout = window.setTimeout(() => controller.abort(), 15000);
    try {
        const response = await fetch(`${target}/${endpoint}`, {
            ...options, redirect: 'error', credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            headers: {...options.headers, ...(authenticated ? {Authorization: `Bearer ${context.token}`} : {})},
            signal: controller.signal
        });
        if (!isCurrent(context)) throw staleError();
        if (response.status === 401 && authenticated) {
            await clearSession(false);
            setAuthNotice('Anmeldung abgelaufen oder ungültig. Bitte erneut anmelden. Eine unbestätigte Buchung bleibt nur für dasselbe Konto zur Wiederholung erhalten.');
            throw staleError();
        }
        let data;
        try { data = await response.json(); }
        catch (error) { throw new Error('Keine gültige Serverantwort erhalten.'); }
        if (!isCurrent(context)) throw staleError();
        return {ok: response.ok, status: response.status, data};
    } catch (error) {
        if (!isCurrent(context) || error.stale) throw staleError();
        if (error.name === 'AbortError') throw new Error('Keine Antwort vom Server erhalten.');
        throw error;
    } finally {
        window.clearTimeout(timeout);
        requests.delete(controller);
    }
}

function setAuthNotice(message) { document.getElementById('authNotice').textContent = message; }
function feedback(message, type) {
    const box = document.getElementById('feedback');
    box.textContent = message;
    box.className = type;
    box.hidden = !message;
}
function showError(message) { feedback(message, 'error'); }
function showSuccess(message) { feedback(message, 'success'); }
function handleError(error) { if (!error.stale) showError(error.message || 'Die Anfrage konnte nicht bestätigt werden.'); }

async function loadSavedData(version = sessionVersion) {
    // Never read or populate the old saved password. Purge it before any login.
    await removeSaved(['password', 'latestEntryId']);
    if (version !== sessionVersion) throw staleError();
    let saved;
    try { saved = await readSaved(['apiUrl', 'username', 'authToken', 'authApiUrl']); }
    catch (error) {
        if (version !== sessionVersion) throw staleError();
        throw new Error('Gespeicherte Anmeldung konnte nicht gelesen werden. Bitte erneut anmelden.');
    }
    if (version !== sessionVersion) throw staleError();
    if (saved.apiUrl) {
        try { apiUrl = validateApiUrl(saved.apiUrl); }
        catch (error) {
            const clearedVersion = await clearSession(true);
            if (clearedVersion !== sessionVersion) throw staleError();
            setAuthNotice(error.message);
            return;
        }
        document.getElementById('apiUrl').value = apiUrl;
    }
    document.getElementById('username').value = saved.username || '';
    if (apiUrl && saved.authToken && saved.authApiUrl === apiUrl) authToken = saved.authToken;
    else if (saved.authToken) {
        await removeSaved([...sessionKeys, pendingKey]);
        if (version !== sessionVersion) throw staleError();
        setAuthNotice('Gespeicherte Anmeldung wurde bereinigt. Bitte am bestätigten HTTPS-Ziel erneut anmelden.');
    }
    renderAttendance();
}
function setupEventListeners() {
    for (const [id, handler] of [['serverForm', saveApiUrl], ['loginForm', manualLogin]]) {
        document.getElementById(id).addEventListener('submit', event => {
            event.preventDefault();
            handler().catch(handleError);
        });
    }
    const handlers = {kommButton: sendStartTime,
        gehenButton: sendEndTime, pauseButton: sendPauseTime, retryButton: retryPending,
        refreshButton: () => { feedback('', ''); return refreshAll(); }, logoutButton: logout};
    for (const [id, handler] of Object.entries(handlers)) {
        document.getElementById(id).addEventListener('click', () => { Promise.resolve(handler()).catch(handleError); });
    }
}
async function saveApiUrl() {
    if (busy) return;
    const nextUrl = validateApiUrl(document.getElementById('apiUrl').value);
    if (nextUrl !== apiUrl) {
        await clearSession(true);
        apiUrl = nextUrl;
    }
    await writeSaved({apiUrl: nextUrl});
    document.getElementById('apiUrl').value = nextUrl;
    setAuthNotice(`Anmeldung bei ${new URL(nextUrl).origin}`);
    showSuccess('Serveradresse gespeichert.');
}
async function autoLogin() { if (authToken) await fetchUserInfo(); }
async function manualLogin() {
    const username = document.getElementById('username').value;
    const password = document.getElementById('password').value;
    document.getElementById('password').value = '';
    await login(username, password);
}
async function login(username, password) {
    if (busy) return;
    if (!apiUrl) throw new Error('Bitte zuerst die HTTPS-API-Adresse speichern.');
    if (validateApiUrl(document.getElementById('apiUrl').value) !== apiUrl) {
        throw new Error('Geänderte Zieladresse bitte zuerst speichern.');
    }
    if (!username || !password) throw new Error('Bitte Benutzername und Passwort eingeben.');
    const version = await clearSession(false);
    if (version !== sessionVersion) throw staleError();
    busy = true; renderAttendance();
    const context = snapshot();
    try {
        const {ok, data} = await request('login', {method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify({username, password})}, false, context);
        if (!ok || !data.success || typeof data.token !== 'string' || !/^[A-Za-z0-9_.-]+$/.test(data.token)) {
            throw new Error('Anmeldung nicht bestätigt. Benutzername und Passwort prüfen.');
        }
        await writeSaved({authToken: data.token, authApiUrl: apiUrl, username});
        if (!isCurrent(context)) throw staleError();
        authToken = data.token;
        setAuthNotice(`Angemeldet bei ${new URL(apiUrl).origin}. Tokens laufen nach einer Stunde ab.`);
        await fetchUserInfo();
    } finally {
        if (context.version === sessionVersion) { busy = false; renderAttendance(); }
    }
}
async function clearSession(clearPending) {
    const version = ++sessionVersion;
    for (const controller of requests) controller.abort();
    authToken = null; currentUser = null; statusKnown = false; attendanceState = null; attendanceRecordId = null; supportsRecordBinding = false; supportsStartMetadata = false;
    document.getElementById('standort').value = 'office';
    document.getElementById('beschreibung').value = '';
    busy = true; refreshing = null; pendingEvent = null;
    document.getElementById('password').value = '';
    pendingLookupFailed = false;
    clearLatestEntry();
    feedback('', '');
    updateUserInfoDisplay();
    renderAttendance();
    await removeSaved([...sessionKeys, ...(clearPending ? [pendingKey, 'username'] : [])]);
    if (version === sessionVersion) {
        if (clearPending) document.getElementById('username').value = '';
        busy = false; renderAttendance();
    }
    return version;
}
async function logout() {
    if ((pendingEvent || pendingLookupFailed) && !window.confirm(
        'Die Buchung ist noch unbestätigt. Beim Abmelden wird die lokale Wiederholung gelöscht. Abmelden?'
    )) return;
    await clearSession(true);
    setAuthNotice('Abgemeldet. Gespeicherte Anmeldedaten und unbestätigte Vorgänge wurden entfernt.');
    feedback('', '');
}
async function fetchUserInfo() {
    const context = snapshot();
    const {ok, data} = await request('users', {}, true, context);
    const user = data?.data?.[0];
    if (!ok || !data?.success || !user || !['number', 'string'].includes(typeof user.id)
        || !recordString(String(user.id)) || !Number.isSafeInteger(Number(user.id))) {
        throw new Error('Keine gültigen Benutzerdaten empfangen. Bitte erneut anmelden.');
    }
    await writeSaved({authUserId: Number(user.id)});
    if (!isCurrent(context)) throw staleError();
    currentUser = {...user, id: Number(user.id)};
    pendingLookupFailed = true;
    feedback('', '');
    updateUserInfoDisplay();
    await refreshAll();
}
function updateUserInfoDisplay() {
    const roles = {admin: 'Verwaltung', supervisor: 'Teamleitung', user: 'Mitarbeitende'};
    document.getElementById('userInfo').textContent = currentUser?.username || '';
    document.getElementById('accountEmail').textContent = currentUser?.email || '';
    document.getElementById('accountRole').textContent = Object.hasOwn(roles, currentUser?.role)
        ? roles[currentUser.role] : currentUser?.role || '';
    document.getElementById('accountDetails').open = false;
    document.getElementById('serverName').textContent = currentUser ? new URL(apiUrl).host : '';
}
function recordString(value) {
    return typeof value === 'string' && /^[1-9][0-9]*$/.test(value)
        && (value.length < 19 || (value.length === 19 && value <= '9223372036854775807'));
}
function responseRecordId(data) {
    if (Object.hasOwn(data, 'record_id_string')) {
        if (data.record_id_string === null || recordString(data.record_id_string)) return data.record_id_string;
        throw new Error('Keine gültige exakte Sitzungsbindung erhalten.'); // Never repair a present malformed field.
    }
    // Older-server mode remains explicitly weaker; only already-exact numeric IDs are usable.
    if (data.record_id === null || (Number.isSafeInteger(data.record_id) && data.record_id > 0)) return data.record_id;
    throw new Error('Keine gültige Anwesenheitsauskunft erhalten.');
}
function validPending(saved) {
    const body = saved?.body;
    return saved?.apiUrl === apiUrl && saved.userId === currentUser.id
        && typeof body?.event_id === 'string' && /^[A-Za-z0-9_-]{16,80}$/.test(body.event_id)
        && ['start', 'pause_start', 'pause_end', 'end'].includes(body.action)
        && typeof body.confirm_end_pause === 'boolean'
        && (body.action === 'end' ? saved.endpoint === 'setendzeit'
            && (recordString(body.id) || (Number.isSafeInteger(body.id) && body.id > 0)) && body.expected_record === undefined
            : saved.endpoint === 'attendance' && body.confirm_end_pause === false && body.id === undefined
                && (body.expected_record === undefined || (body.action !== 'start' && recordString(body.expected_record))))
        && validStartMetadata(body)
        && Object.keys(body).every(key => ['event_id', 'action', 'confirm_end_pause', 'id', 'expected_record', 'location', 'note'].includes(key));
}
async function restorePending(context) {
    let saved;
    try { saved = (await readSaved([pendingKey]))[pendingKey]; }
    catch (error) {
        if (!isCurrent(context)) throw staleError();
        throw new Error('Gespeicherte Buchung nicht lesbar. Bitte erneut aktualisieren.');
    }
    if (!isCurrent(context)) throw staleError();
    if (saved && (saved.apiUrl !== apiUrl || saved.userId !== currentUser.id)) {
        await removeSaved([pendingKey]);
        if (!isCurrent(context)) throw staleError();
    } else {
        // Even a malformed event for this account must block a second punch.
        pendingEvent = saved ?? null;
    }
    pendingLookupFailed = false;
}
function applyStatus(data) {
    if (!data?.success || !Object.hasOwn(allowedActions, data.state)) {
        throw new Error('Keine gültige Anwesenheitsauskunft erhalten.');
    }
    const record = responseRecordId(data);
    if (data.state === 'absent' ? record !== null : record === null) {
        throw new Error('Anwesenheitsstatus und Sitzungsbindung widersprechen sich.');
    }
    attendanceState = data.state;
    attendanceRecordId = record;
    supportsRecordBinding = Object.hasOwn(data, 'record_id_string');
    supportsStartMetadata = data.start_metadata_version === 1;
    statusKnown = true;
    renderAttendance();
}
function renderAttendance() {
    const signedIn = Boolean(authToken && currentUser);
    document.getElementById('loginTab').hidden = signedIn;
    document.getElementById('zeitbuchungTab').hidden = !signedIn;
    document.getElementById('logoutButton').hidden = !authToken;
    const labels = {absent: 'Ausgestempelt', working: 'Arbeitszeit läuft', paused: 'Pause läuft'};
    const status = document.getElementById('attendanceStatus');
    status.className = pendingEvent || pendingLookupFailed ? 'pending' : statusKnown ? attendanceState : '';
    if (pendingLookupFailed) status.textContent = 'Gespeicherte Buchung prüfen';
    else if (pendingEvent) status.textContent = validPending(pendingEvent)
        ? 'Bestätigung ausstehend' : 'Buchung unklar. Bitte in Chrono prüfen.';
    else if (statusKnown) status.textContent = labels[attendanceState]
        + (supportsRecordBinding ? '' : ' (Altserver: Pausen ohne Sitzungsbindung)');
    else status.textContent = 'Status unbekannt. Bitte aktualisieren.';
    for (const [id, action] of [['kommButton', 'start'], ['gehenButton', 'end'], ['pauseButton', attendanceState === 'paused' ? 'pause_end' : 'pause_start']]) {
        const button = document.getElementById(id);
        button.hidden = !signedIn || !statusKnown || pendingLookupFailed || Boolean(pendingEvent)
            || !allowedActions[attendanceState]?.includes(action);
        button.disabled = button.hidden || busy;
    }
    const showStartFields = signedIn && !pendingLookupFailed && statusKnown && !pendingEvent
        && attendanceState === 'absent' && supportsStartMetadata;
    document.getElementById('startFields').hidden = !showStartFields;
    for (const id of ['standort', 'beschreibung']) {
        const field = document.getElementById(id);
        field.disabled = !showStartFields || busy;
        if (pendingEvent?.body?.action === 'start') field.value = id === 'standort' ? pendingEvent.body.location ?? 'office' : pendingEvent.body.note ?? '';
    }
    document.getElementById('pauseButton').textContent = attendanceState === 'paused' ? 'Pause beenden' : 'Pause beginnen';
    document.getElementById('retryButton').hidden = !pendingEvent || !validPending(pendingEvent);
    document.getElementById('retryButton').disabled = !signedIn || busy || Boolean(pendingEvent && !validPending(pendingEvent));
    document.getElementById('refreshButton').disabled = !signedIn || busy;
    document.getElementById('loginButton').disabled = busy;
    document.getElementById('saveUrlButton').disabled = busy;
}
async function refreshAttendance() {
    if (!currentUser || !authToken) return;
    if (refreshing) return refreshing;
    const context = snapshot();
    statusKnown = false; renderAttendance();
    const operation = (async () => {
        if (pendingLookupFailed) await restorePending(context);
        const {ok, data} = await request('attendance', {}, true, context);
        if (!ok) throw new Error(data?.message || 'Serverstatus konnte nicht geladen werden.');
        applyStatus(data);
    })();
    refreshing = operation;
    try { await operation; }
    finally { if (refreshing === operation) refreshing = null; }
}
async function refreshAll() {
    if (!currentUser || !authToken) return;
    clearLatestEntry();
    await refreshAttendance();
    await fetchLatestTimeEntry();
}
async function fetchLatestTimeEntry() {
    const version = ++latestReadVersion;
    const context = snapshot();
    const {ok, data} = await request('timeentries?limit=1', {}, true, context);
    if (version !== latestReadVersion) return;
    if (!ok || !data?.success || !Array.isArray(data.data)) throw new Error('Letzter Zeiteintrag konnte nicht geladen werden.');
    if (data.data.length) displayLatestTimeEntry(data.data[0]);
    else clearLatestEntry();
}

const berlinClock = new Intl.DateTimeFormat('de-DE', {
    timeZone: 'Europe/Berlin', year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit'
});
function formatBookingTime(value) {
    if (typeof value !== 'string') return '–';
    // Offset-free historical values are Berlin wall times, even on a travelling device.
    const local = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::\d{2})?$/.exec(value);
    if (local) return `${local[3]}.${local[2]}.${local[1]}, ${local[4]}:${local[5]}`;
    const instant = bookingInstant(value);
    return instant === null ? '–' : berlinClock.format(instant);
}
function bookingInstant(value) {
    if (typeof value !== 'string' || !/(?:Z|[+-]\d{2}:?\d{2})$/.test(value)) return null;
    const instant = Date.parse(value.replace(' ', 'T'));
    return Number.isFinite(instant) ? instant : null;
}
function clearLatestEntry() {
    ++latestReadVersion;
    document.getElementById('latestEntry').hidden = true;
    for (const id of ['entryStart', 'entryEnd', 'entryDuration', 'entryKind', 'entryNote']) {
        document.getElementById(id).textContent = '';
    }
}
function displayLatestTimeEntry(entry) {
    const start = bookingInstant(entry.startzeit);
    const end = bookingInstant(entry.endzeit);
    const minutes = start !== null && end !== null && end >= start ? Math.floor((end - start) / 60000) : null;
    const location = {office: 'Büro', home_office: 'Homeoffice', business_trip: 'Dienstreise'};
    const absence = entry.absence_kind || (['Urlaub', 'Krankheit', 'Feiertag'].includes(entry.beschreibung) ? entry.beschreibung : '');
    document.getElementById('entryKind').textContent = absence || (Object.hasOwn(location, entry.standort)
        ? location[entry.standort] : entry.standort || '');
    document.getElementById('entryNote').textContent = absence ? '' : entry.beschreibung || '';
    const label = formatBookingTime(entry.startzeit);
    document.getElementById('entryStart').textContent = absence ? label.split(',')[0] : label;
    document.getElementById('entryEnd').textContent = absence ? '–' : entry.endzeit ? formatBookingTime(entry.endzeit) : 'Offen';
    document.getElementById('entryDuration').textContent = absence || minutes === null ? '–'
        : `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')} min`;
    document.getElementById('latestEntry').hidden = false;
}

async function sendStartTime() { await sendTimeEntry('start'); }
async function sendEndTime() { await sendTimeEntry('end'); }
async function sendPauseTime() { await sendTimeEntry(attendanceState === 'paused' ? 'pause_end' : 'pause_start'); }
async function retryPending() { if (pendingEvent && validPending(pendingEvent)) await sendTimeEntry(pendingEvent.body.action); }
async function sendTimeEntry(action) {
    if (busy || refreshing) return;
    if (!currentUser || !authToken) throw new Error('Bitte zuerst anmelden.');
    if (pendingLookupFailed) throw new Error('Gespeicherte Buchung zuerst prüfen.');
    if (pendingEvent && !validPending(pendingEvent)) throw new Error('Unbestätigte Buchung unverändert gespeichert; Sitzungsbindung zuerst klären.');
    if (pendingEvent && pendingEvent.body.action !== action) throw new Error('Unbestätigte Buchung zuerst erneut versuchen.');
    if (!pendingEvent) {
        if (!statusKnown || !allowedActions[attendanceState]?.includes(action)) throw new Error('Bitte zuerst den aktuellen Serverstatus prüfen.');
        const confirmEndPause = action === 'end' && attendanceState === 'paused';
        if (confirmEndPause && !window.confirm('Pause und Arbeitszeit gemeinsam beenden?')) return;
        if (typeof crypto.randomUUID !== 'function') throw new Error('Sichere Ereignis-ID nicht verfügbar. Bitte Browser aktualisieren.');
        const metadata = action === 'start' ? {location: document.getElementById('standort').value || 'office', note: document.getElementById('beschreibung').value} : {};
        if (!validStartMetadata({action, ...metadata})) throw new Error('Arbeitsort oder Notiz ungültig. Maximal 1000 UTF-8-Bytes; keine Steuerzeichen oder reservierten Abwesenheitswerte.');
        if (nondefaultStartMetadata(metadata) && !supportsStartMetadata) throw new Error('Dieser Server unterstützt Arbeitsort und Notiz noch nicht; keine Buchung gesendet.');
        pendingEvent = {apiUrl, userId: currentUser.id, endpoint: action === 'end' ? 'setendzeit' : 'attendance',
            body: {event_id: crypto.randomUUID(), action, confirm_end_pause: confirmEndPause,
                ...(action === 'start' && nondefaultStartMetadata(metadata) ? metadata : {}),
                ...(action === 'end' ? {id: attendanceRecordId}
                    : supportsRecordBinding && action !== 'start' ? {expected_record: attendanceRecordId} : {})}};
    }
    if (nondefaultStartMetadata(pendingEvent.body) && !supportsStartMetadata) throw new Error('Serverunterstützung für Arbeitsort und Notiz fehlt. Unbestätigten Vorgang unverändert behalten.');
    busy = true; renderAttendance();
    const context = snapshot(), event = pendingEvent;
    let acknowledged = false, rejected = false;
    try {
        // A storage failure must not allow an unrecoverable mutation to be sent.
        await writeSaved({[pendingKey]: event});
        if (!isCurrent(context)) throw staleError();
        const {ok, status, data} = await request(event.endpoint, {method: 'POST', headers: {'Content-Type': 'application/json'},
            body: JSON.stringify(event.body)}, true, context);
        if (!ok) {
            if (status >= 400 && status < 500 && ![408, 425, 429].includes(status)) {
                await removeSaved([pendingKey]);
                if (!isCurrent(context)) throw staleError();
                pendingEvent = null; rejected = true; statusKnown = false; attendanceRecordId = null; supportsRecordBinding = false;
            }
            throw new Error(data?.message || 'Buchung wurde nicht bestätigt.');
        }
        if (!data?.success || data.event_id !== event.body.event_id || !Object.hasOwn(allowedActions, data.state) || !acknowledgedStartMetadata(event.body, data)) {
            throw new Error('Keine passende Buchungsbestätigung erhalten.');
        }
        const receiptRecord = responseRecordId(data);
        const expected = event.body.action === 'end' ? event.body.id : event.body.expected_record;
        if (receiptRecord === null || (expected !== undefined && String(receiptRecord) !== String(expected))) {
            throw new Error('Keine passende Buchungsbestätigung erhalten.');
        }
        // A stored receipt may describe an old session. Only the following fresh GET can bind another action.
        statusKnown = false; attendanceRecordId = null; supportsRecordBinding = false;
        await removeSaved([pendingKey]);
        if (!isCurrent(context)) throw staleError();
        if (event.body.action === 'start') { document.getElementById('standort').value = 'office'; document.getElementById('beschreibung').value = ''; }
        pendingEvent = null; acknowledged = true;
        showSuccess([data.message || 'Buchung bestätigt.', data.local_time && formatBookingTime(data.local_time)].filter(Boolean).join(' · '));
    } catch (error) {
        if (!error.stale) showError(`${error.message}${pendingEvent ? ' Denselben Vorgang erneut versuchen.' : ''}`);
    } finally {
        if (isCurrent(context)) { busy = false; renderAttendance(); }
    }
    if (isCurrent(context) && (acknowledged || rejected)) {
        // A cached idempotency replay can describe an older state. Always read
        // the current server status before enabling the next different action.
        try { await refreshAll(); }
        catch (error) { handleError(error); }
    }
}

document.addEventListener('DOMContentLoaded', async () => {
    const version = sessionVersion;
    setupEventListeners();
    renderAttendance();
    try {
        await loadSavedData(version);
        if (version !== sessionVersion) throw staleError();
        await autoLogin();
    }
    catch (error) { handleError(error); }
});
