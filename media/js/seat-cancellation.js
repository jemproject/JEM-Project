/** Keep exact seat cancellations inside the existing reviewed area cancellation workflow. */
(() => {
    'use strict';
    function synchronise(root) {
        const counts = new Map();
        root.querySelectorAll('[data-cancel-seat]:checked').forEach((seat) => {
            counts.set(seat.dataset.area, (counts.get(seat.dataset.area) || 0) + 1);
        });
        root.querySelectorAll('[data-cancel-area]').forEach((input) => {
            input.value = counts.get(input.dataset.area) || 0;
        });
        const items = [...root.querySelectorAll('[data-cancel-item]')];
        items.forEach((input) => {
            const ids = JSON.parse(input.dataset.seatIds || '[]');
            if (ids.length) {
                input.type = 'text'; input.readOnly = true; input.size = 3;
                input.value = [...root.querySelectorAll('[data-cancel-seat]:checked')].filter(seat => ids.includes(Number(seat.value))).length;
            } else if (items.filter((other) => other.dataset.area === input.dataset.area).length === 1) {
                input.type = 'text';
                input.readOnly = true;
                input.size = 3;
                input.value = counts.get(input.dataset.area) || 0;
            }
        });
        const total = root.closest('form')?.querySelector('[name="cancelplaces"]');
        if (total) total.value = [...counts.values()].reduce((sum, count) => sum + count, 0);
    }
    // Capture before the existing cancellation listener creates its review fingerprint.
    ['input', 'change'].forEach((name) => document.addEventListener(name, (event) => {
        const root = event.target.closest('[data-cancel-seats]');
        if (root) synchronise(root);
    }, true));
    document.querySelectorAll('[data-cancel-seats]').forEach(synchronise);
})();
