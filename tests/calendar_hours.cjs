const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

class Calendar {
    constructor(element, options) { this.options = options; }
    render() {}
}
const window = {FullCalendar: {version: '7.1.3', Calendar}};
const document = {getElementById() { return {querySelectorAll: () => []}; }};
vm.runInNewContext(fs.readFileSync('framework/public/assets/js/chrono-calendar.js', 'utf8'), {window, document});

function grid(start, end, allDay = false) {
    const chrono = {
        start: Date.parse(start), displayEnd: Date.parse(end),
        startDate: start.slice(0, 10), endDate: end.slice(0, 10),
    };
    const events = [{allDay, extendedProps: {chrono}}];
    const {options} = window.ChronoCalendar.mount({}, {events});
    return [options.slotMinTime, options.slotMaxTime];
}

const daytime = ['06:00:00', '22:00:00'];
const full = ['00:00:00', '24:00:00'];
assert.deepEqual(grid('2026-03-30T04:05Z', '2026-03-30T18:00Z'), daytime);
assert.deepEqual(grid('2026-01-30T04:05Z', '2026-01-30T18:00Z'), full);
assert.deepEqual(grid('2026-07-14T16:00Z', '2026-07-14T20:30Z'), full);
assert.deepEqual(grid('2026-03-28T17:00Z', '2026-03-29T05:30Z'), full);
assert.deepEqual(grid('2026-10-24T00:00Z', '2026-10-25T00:00Z', true), daytime);
console.log('PASS calendar hours for Berlin summer, winter, late, overnight and all-day events');
