(() => {
    'use strict';

    const headerMenus = '.chrono-header details, .chrono-person-menu';
    document.addEventListener('click', event => {
        document.querySelectorAll(headerMenus).forEach(menu => {
            if (menu.open && !menu.contains(event.target)) menu.open = false;
        });
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const menu = event.target.closest?.(headerMenus);
        if (!menu?.open) return;
        menu.open = false;
        menu.querySelector('summary').focus();
    });

    const dialog = document.getElementById('mobile-navigation');
    const toggle = document.getElementById('sidebar-toggle');
    const navigation = document.getElementById('sidebar');
    const mobileContent = dialog?.querySelector('.chrono-mobile-nav-content');
    if (!navigation || !toggle || !mobileContent || typeof dialog.showModal !== 'function') return;

    const header = navigation.parentElement;
    const nextInHeader = navigation.nextElementSibling;
    const groups = navigation.querySelectorAll('details');
    const mobile = window.matchMedia('(max-width: 1059px)');
    let pressedBackdrop = false;

    function placeNavigation() {
        if (mobile.matches) {
            const restoreFocus = navigation.contains(document.activeElement);
            mobileContent.append(navigation);
            if (restoreFocus) toggle.focus();
        } else {
            const wasOpen = dialog.open;
            if (wasOpen) dialog.close();
            header.insertBefore(navigation, nextInHeader);
            if (wasOpen) {
                const current = navigation.querySelector('[aria-current="page"]');
                const group = current?.closest('details');
                if (group) {
                    group.querySelector('summary').focus();
                } else {
                    (current ?? navigation.querySelector('a'))?.focus();
                }
            }
        }
        groups.forEach(group => { group.open = mobile.matches; });
    }

    toggle.addEventListener('click', () => {
        if (!mobile.matches || dialog.open) return;
        dialog.showModal();
        toggle.setAttribute('aria-expanded', 'true');
    });
    dialog.addEventListener('close', () => {
        toggle.setAttribute('aria-expanded', 'false');
        if (mobile.matches) toggle.focus();
    });
    dialog.addEventListener('pointerdown', event => { pressedBackdrop = event.target === dialog; });
    dialog.addEventListener('click', event => {
        if (event.target === dialog && pressedBackdrop) dialog.close();
        pressedBackdrop = false;
    });

    document.documentElement.classList.add('chrono-mobile-navigation-ready');
    placeNavigation();
    mobile.addEventListener('change', placeNavigation);
})();

(() => {
    'use strict';
    const dialog = document.getElementById('quick-navigation');
    const trigger = document.getElementById('finder-toggle');
    if (!trigger || !dialog?.showModal) return;

    const field = dialog.querySelector('input');
    const results = document.getElementById('finder-results');
    const empty = results.querySelector('[role="status"]');
    // Reuse only the links already rendered for this account, never the logout form.
    document.querySelectorAll('#sidebar a[href], .chrono-account-menu a[href]').forEach(link => {
        const copy = link.cloneNode(true);
        copy.removeAttribute('class');
        copy.removeAttribute('aria-current');
        results.insertBefore(copy, empty);
    });
    const fold = text => text.toLocaleLowerCase('de-DE').normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '').replace(/ß/g, 'ss');
    const links = Array.from(results.querySelectorAll('a[href]'));
    const index = links.map(link => fold(link.textContent + ' ' + (link.dataset.finderKeywords ?? '')));
    function filter() {
        const words = fold(field.value.trim()).split(/\s+/);
        links.forEach((link, i) => { link.hidden = !words.every(word => index[i].includes(word)); });
        empty.hidden = links.some(link => !link.hidden);
        results.scrollTop = 0;
    }
    function open() {
        if (document.querySelector('dialog[open]')) return;
        field.value = '';
        filter();
        dialog.showModal();
        field.focus();
    }
    trigger.hidden = false;
    trigger.addEventListener('click', open);
    field.addEventListener('input', filter);
    document.addEventListener('keydown', event => {
        if (!(event.metaKey || event.ctrlKey) || event.altKey || event.shiftKey
            || event.key.toLowerCase() !== 'k' || event.defaultPrevented || event.isComposing) return;
        event.preventDefault();
        open();
    });
    dialog.addEventListener('keydown', event => {
        if (event.isComposing || event.altKey || event.metaKey || event.ctrlKey) return;
        const matches = links.filter(link => !link.hidden);
        if (event.key === 'Enter' && event.target === field) {
            event.preventDefault();
            matches[0]?.click();
        } else if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
            event.preventDefault();
            const current = matches.indexOf(event.target);
            const next = event.key === 'ArrowDown' ? current + 1 : (current < 0 ? matches.length - 1 : current - 1);
            (matches[next] ?? field).focus();
        }
    });
    dialog.addEventListener('click', event => {
        if (event.target.closest('a')) dialog.close();
        if (event.target !== dialog) return;
        const box = dialog.getBoundingClientRect();
        if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) dialog.close();
    });
})();
