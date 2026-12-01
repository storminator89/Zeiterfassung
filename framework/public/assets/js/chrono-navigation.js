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
