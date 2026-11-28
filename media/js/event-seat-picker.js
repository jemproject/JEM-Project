/** Organiser pool selection. Server validation remains authoritative on event save. */
(() => {
    'use strict';
    const options = window.Joomla?.getOptions('com_jem.eventseats');
    const root = document.getElementById('jem-event-seat-picker');
    if (!options || !root) return;
    const select = root.querySelector('select');
    const input = document.getElementById(options.input);
    const selected = new Set(options.selected.map(Number));
    let seats = [];
    let request = 0;
    const ns = 'http://www.w3.org/2000/svg';
    const node = (tag, attrs, text = '') => {
        const result = document.createElementNS(ns, tag);
        Object.entries(attrs).forEach(([key, value]) => result.setAttribute(key, String(value)));
        result.textContent = text;
        return result;
    };
    Object.entries(options.areas).forEach(([key, label]) => {
        const option = document.createElement('option');
        option.value = key; option.textContent = label; select.append(option);
    });
    function render() {
        const maximumX = seats.reduce((max, seat) => Math.max(max, Number(seat.position_x) + 30), 200);
        const maximumY = seats.reduce((max, seat) => Math.max(max, Number(seat.position_y) + 30), 100);
        const svg = node('svg', {viewBox: `0 0 ${maximumX} ${maximumY}`, role: 'group', 'aria-label': select.selectedOptions[0]?.textContent || ''});
        seats.forEach(seat => {
            const unavailable = options.locked || Boolean(Number(seat.disabled)) || !Number(seat.counts_capacity) || seat.occupied;
            const size = Number(seat.seat_size);
            const g = node('g', {transform: `translate(${seat.position_x},${seat.position_y})`, role: 'button',
                tabindex: unavailable ? -1 : 0, 'data-seat': seat.id, 'aria-disabled': unavailable,
                'aria-pressed': selected.has(Number(seat.id)), 'aria-label': `${seat.row_label} / ${seat.seat_label}`,
                class: `${unavailable ? 'is-unavailable' : ''} ${selected.has(Number(seat.id)) ? 'is-selected' : ''}`});
            g.append(node('rect', {x: -size/2, y: -size/2, width: size, height: size, rx: 3}));
            g.append(node('text', {x: 0, y: 0}, seat.seat_label));
            g.append(node('title', {}, `${seat.row_label} / ${seat.seat_label} (${seat.seat_type})`));
            svg.append(g);
        });
        root.querySelector('.jem-seat-picker-canvas').replaceChildren(svg);
        input.value = JSON.stringify([...selected].sort((a, b) => a-b));
        root.querySelector('output').textContent = `${options.selectedLabel}: ${selected.size}`;
    }
    const toggle = event => {
        if (event.type === 'keydown' && !['Enter', ' '].includes(event.key)) return;
        const seat = event.target.closest('[data-seat]');
        if (!seat || seat.getAttribute('aria-disabled') === 'true') return;
        event.preventDefault();
        const id = Number(seat.dataset.seat);
        if (selected.has(id)) selected.delete(id); else selected.add(id);
        const held = document.getElementById('jform_reservedplaces');
        if (held) { held.value = selected.size; held.dispatchEvent(new Event('change', {bubbles: true})); }
        render();
        root.querySelector(`[data-seat="${id}"]`)?.focus({preventScroll: true});
    };
    root.querySelector('.jem-seat-picker-canvas').addEventListener('click', toggle);
    root.querySelector('.jem-seat-picker-canvas').addEventListener('keydown', toggle);
    async function load() {
        const serial = ++request;
        root.querySelector('.jem-seat-picker-canvas').replaceChildren();
        root.querySelector('output').textContent = options.loading;
        try {
            const url = new URL(options.url, window.location.href);
            url.searchParams.set('area', select.value);
            const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store'});
            const result = await response.json();
            if (serial !== request) return;
            if (!response.ok || !result.success) throw new Error(options.failed);
            seats = result.data;
            render();
        } catch (error) {
            if (serial === request) root.querySelector('output').textContent = options.failed;
        }
    }
    select.addEventListener('change', load);
    load();
})();
