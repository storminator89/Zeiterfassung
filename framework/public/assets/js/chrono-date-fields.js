/* Localized labels over native controls, whose values and constraints stay canonical. */
(function () {
    'use strict';

    const patterns = {
        date: {placeholder: 'TT.MM.JJJJ', message: 'Datum als TT.MM.JJJJ eingeben.'},
        month: {placeholder: 'MM.JJJJ', message: 'Monat als MM.JJJJ eingeben.'},
        'datetime-local': {placeholder: 'TT.MM.JJJJ HH:MM', message: 'Datum und Uhrzeit als TT.MM.JJJJ HH:MM eingeben.'},
    };

    function toDisplay(value) {
        const match = /^(\d{4})-(\d{2})(?:-(\d{2}))?(?:T(\d{2}:\d{2}(?::\d{2})?))?$/.exec(value);
        if (!match) return value;
        const [, year, month, day, time] = match;
        return [day, month, year].filter(Boolean).join('.') + (time ? ' ' + time : '');
    }

    function toNative(value, type) {
        if (type === 'month') {
            const match = /^(\d{2})\.?(\d{4})$/.exec(value);
            return match && match[2] !== '0000' && Number(match[1]) >= 1 && Number(match[1]) <= 12
                ? match[2] + '-' + match[1] : '';
        }
        const match = /^(\d{2})\.(\d{2})\.(\d{4})(?:\s+(\d{2}:\d{2}(?::\d{2})?))?$/.exec(value);
        if (!match || match[3] === '0000' || Boolean(match[4]) !== (type === 'datetime-local')) return '';
        const day = match[3] + '-' + match[2] + '-' + match[1];
        const canonical = day + (match[4] ? 'T' + match[4] : '');
        const date = new Date(canonical + (match[4] ? 'Z' : 'T00:00Z'));
        return Number.isFinite(date.getTime()) && date.toISOString().slice(0, canonical.length) === canonical
            ? canonical : '';
    }

    function enhance(native) {
        const type = native.getAttribute('type');
        const format = patterns[type];
        if (!format || !native.id) return;
        const labels = Array.from(native.labels ?? []);
        const frame = document.createElement('span');
        frame.className = 'chrono-date-field';
        const display = document.createElement('input');
        display.type = 'text';
        display.className = native.className;
        display.classList.add('chrono-date-text');
        display.id = native.id + '-display';
        display.placeholder = format.placeholder;
        for (const attr of ['aria-label', 'aria-describedby', 'aria-labelledby', 'title', 'autocomplete']) {
            if (native.hasAttribute(attr)) display.setAttribute(attr, native.getAttribute(attr));
        }

        const picker = document.createElement('button');
        picker.type = 'button';
        picker.className = 'chrono-date-picker';
        picker.setAttribute('aria-label', 'Kalender öffnen');
        picker.title = 'Kalender öffnen';

        native.before(frame);
        frame.append(display, native);
        if (native.type === type && typeof native.showPicker === 'function') {
            frame.append(picker);
            frame.classList.add('chrono-date-field-picker');
            picker.addEventListener('click', () => {
                try { native.showPicker(); }
                catch (_) { display.focus(); }
            });
        }
        native.classList.add('chrono-date-native');
        native.setAttribute('aria-hidden', 'true');
        native.tabIndex = -1;
        labels.filter(label => label.htmlFor === native.id).forEach(label => { label.htmlFor = display.id; });

        function validate() {
            const value = display.value.trim();
            let message = '';
            if (value && !native.value) {
                message = format.message;
            } else if (native.validity.rangeUnderflow) {
                message = 'Frühestens ' + toDisplay(native.min) + '.';
            } else if (native.validity.rangeOverflow) {
                message = 'Spätestens ' + toDisplay(native.max) + '.';
            } else if (native.validity.stepMismatch) {
                message = format.message;
            }
            display.setCustomValidity(message);
        }

        function syncAttributes() {
            display.required = native.required;
            display.disabled = native.disabled;
            display.readOnly = native.readOnly;
            picker.disabled = native.disabled || native.readOnly;
            validate();
        }

        function render() {
            display.value = toDisplay(native.value);
            syncAttributes();
        }

        let editing = false;
        function edit(event) {
            native.value = toNative(display.value.trim(), type);
            editing = true;
            try { native.dispatchEvent(new Event(event.type, {bubbles: true})); }
            finally { editing = false; }
            validate();
        }

        for (const event of ['input', 'change']) {
            display.addEventListener(event, edit);
            native.addEventListener(event, () => { if (!editing) render(); });
        }
        native.addEventListener('chrono-date-sync', render);
        native.addEventListener('invalid', event => {
            event.preventDefault();
            validate();
            display.reportValidity();
        });
        native.form?.addEventListener('reset', () => setTimeout(render, 0));
        new MutationObserver(syncAttributes).observe(native, {
            attributes: true, attributeFilter: ['required', 'disabled', 'readonly', 'min', 'max', 'step'],
        });
        render();
    }

    document.querySelectorAll('input[type="date"], input[type="month"], input[type="datetime-local"]').forEach(enhance);
}());
