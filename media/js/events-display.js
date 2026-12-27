/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
(() => {
    'use strict';

    document.querySelectorAll('[data-jem-display]').forEach(list => {
        const controls = list.querySelector('[data-jem-switch]');
        if (!controls) return;

        const buttons = Array.from(controls.querySelectorAll('button[data-mode]'));
        const key = controls.dataset.jemSwitch;
        const active = list.querySelector('[data-jem-active]');
        const alternatives = Array.from(list.querySelectorAll('template[data-jem-layout]'));
        const apply = mode => {
            if (!buttons.some(button => button.dataset.mode === mode)) return;
            if (mode === list.dataset.jemDisplay) return;
            const next = alternatives.find(layout => layout.dataset.jemLayout === mode);
            if (!next || !active) return;

            const previous = document.createDocumentFragment();
            previous.append(...active.childNodes);
            active.append(next.content);
            next.content.append(previous);
            next.dataset.jemLayout = list.dataset.jemDisplay;
            list.dataset.jemDisplay = mode;
            buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.mode === mode)));
        };

        // Preferences are optional. Private browsing may block storage.
        if (key) {
            try {
                apply(localStorage.getItem(key));
            } catch {
                // Keep the menu default.
            }
        }
        buttons.forEach(button => button.addEventListener('click', () => {
            apply(button.dataset.mode);
            if (key) {
                try {
                    localStorage.setItem(key, button.dataset.mode);
                } catch {
                    // Switching still works on this page.
                }
            }
        }));
        controls.hidden = false;
    });
})();
