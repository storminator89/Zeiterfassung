const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
const source = fs.readFileSync('framework/public/assets/js/attendance.js', 'utf8')
  .replace('    const ready =', '    globalThis.testEventId = newEventId;\n    const ready =');
function load(crypto) {
  const scope = { crypto, Uint8Array, document: {readyState: 'loading', addEventListener() {}} };
  vm.runInNewContext(source, scope);
  return scope.testEventId;
}
const fallback = load({getRandomValues: webcrypto.getRandomValues.bind(webcrypto)});
const ids = new Set(Array.from({length:1000}, () => fallback()));
assert.equal(ids.size, 1000);
for (const id of ids) assert.match(id, /^[a-f0-9]{32}$/);
let uuidCalls = 0;
assert.equal(load({randomUUID() {uuidCalls++;return '550e8400-e29b-41d4-a716-446655440000';}})(), '550e8400-e29b-41d4-a716-446655440000');
assert.equal(uuidCalls, 1);
assert.throws(load(undefined), /Buchung konnte nicht vorbereitet werden/);
assert.throws(load({}), /Buchung konnte nicht vorbereitet werden/);
console.log('PASS HTTP secure-random fallback, UUID path, unique IDs and missing-entropy refusal');

// A reload may look up a receipt, but must never submit a new punch.
async function reloadPending(path, session, receipt) {
  const event = {event_id: 'receipt-start-0001', action: 'start', confirm_end_pause: '0',
    location: 'home_office', note: 'Büroarbeit'};
  let stored = JSON.stringify({userId: 7, session, event});
  const calls = [];
  const root = {dataset: {attendanceState: 'absent', attendanceUser: '7'}};
  const status = {};
  const scope = {
    document: {
      readyState: 'complete', body: root, documentElement: {dataset: {}},
      querySelector: key => key.includes('data-attendance-state') ? root :
        key.includes('csrf-token') ? {content: 'current'} : null,
      getElementById: key => key === 'message' ? status : null,
      querySelectorAll: () => [], addEventListener() {},
    },
    window: {addEventListener() {}, setInterval() {}, setTimeout, clearTimeout},
    sessionStorage: {
      getItem: () => stored, removeItem: () => { stored = null; },
      setItem() { throw new Error('Status read attempted to replace pending punch'); },
    },
    fetch: async (url, options) => {
      calls.push({url, options});
      return {ok: true, json: async () => ({success: true, state: 'working', expected_record: '1', receipt})};
    },
    AbortController, performance, TextEncoder,
  };
  vm.runInNewContext(fs.readFileSync(path, 'utf8'), scope);
  await new Promise(resolve => setImmediate(resolve));
  return {stored, calls, status};
}

(async () => {
  const receipt = {event_id: 'receipt-start-0001', action: 'start', local_time: '2026-10-25T10:00:00+01:00',
    start_metadata: {location: 'home_office', note: 'Büroarbeit'}};
  for (const path of ['assets/js/attendance.js', 'framework/public/assets/js/attendance.js']) {
    const recovered = await reloadPending(path, 'current', receipt);
    assert.equal(recovered.stored, null);
    assert.match(recovered.status.textContent, /Buchung bestätigt/);
    assert.equal(recovered.calls.length, 1);
    const [{url, options}] = recovered.calls;
    assert.equal(url, 'attendance.php?format=status');
    assert.equal(options.method ?? 'GET', 'GET');
    assert.equal(options.headers['X-Chrono-Receipt'], 'receipt-start-0001/start/0/');
    assert.equal(options.headers['X-CSRF-Token'], 'current');
    assert.ok((await reloadPending(path, 'current', null)).stored, 'current state alone is not a receipt');
    assert.ok((await reloadPending(path, 'current', {...receipt, start_metadata: null})).stored);
    const foreign = await reloadPending(path, 'previous', receipt);
    assert.ok(foreign.stored);
    assert.equal(foreign.calls.length, 0);
  }
  console.log('PASS read-only receipt recovery, metadata matching and protection after login change');
})().catch(error => { console.error(error); process.exitCode = 1; });
