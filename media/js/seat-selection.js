/** Event-specific seat choices. The server reserves positions only on successful submission. */
(() => {
    'use strict';
    const ns = 'http://www.w3.org/2000/svg';
    document.querySelectorAll('[data-seat-selection]').forEach((root) => {
        const config = JSON.parse(root.dataset.seatConfig);
        const form = root.closest('form');
        const manual = root.querySelector('[data-seat-manual]');
        const field = root.querySelector('[data-seat-value]');
        const panel = root.querySelector('[data-seat-panel]');
        const area = root.querySelector('[data-seat-area]');
        const zone = root.querySelector('[data-seat-zone]');
        const detail = root.querySelector('[data-seat-detail]');
        const navigation = new window.JemSeatNavigation(root, config.labels);
        const configOrder = form.dataset.orderConfig ? JSON.parse(form.dataset.orderConfig) : null;
        const order = configOrder?.prices?.length ? configOrder : null;
        const seatPrices = new Map(Object.entries(order?.existingSeats || {}).map(([id, price]) => [Number(id), String(price)]));
        const priceField = document.createElement('input');
        priceField.type = 'hidden'; priceField.name = 'seat_prices'; priceField.disabled = true;
        if (order) form.append(priceField);
        let overviewReady = false;
        area.value = '';
        let areaData = null;
        let zoneLabels = [];
        const svg = root.querySelector('[data-seat-canvas]');
        const viewport = root.querySelector('.jem-seat-selection-scroll');
        let pan = null;

        /** End a background drag, including pointer cancellation or capture loss. */
        function stopPan() {
            const pointerId = pan?.pointerId;
            pan = null;
            viewport.classList.remove('is-panning');
            if (pointerId !== undefined && svg.hasPointerCapture(pointerId)) svg.releasePointerCapture(pointerId);
        }

        // Touch keeps native scrolling/pinch gestures. Mouse/pen drags start only on empty canvas.
        svg.addEventListener('pointerdown', event => {
            if (!event.isPrimary || event.button !== 0 || event.pointerType === 'touch'
                || event.target.closest('[data-seat-id]') || pan) return;
            if (viewport.scrollWidth <= viewport.clientWidth && viewport.scrollHeight <= viewport.clientHeight) return;
            pan = {pointerId: event.pointerId, x: event.clientX, y: event.clientY,
                left: viewport.scrollLeft, top: viewport.scrollTop};
            svg.setPointerCapture(event.pointerId);
            viewport.classList.add('is-panning');
            event.preventDefault();
        });
        svg.addEventListener('pointermove', event => {
            if (!pan || pan.pointerId !== event.pointerId) return;
            viewport.scrollLeft = pan.left + pan.x - event.clientX;
            viewport.scrollTop = pan.top + pan.y - event.clientY;
            event.preventDefault();
        });
        ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(type => svg.addEventListener(type, event => {
            if (pan?.pointerId === event.pointerId) stopPan();
        }));
        const feedback = root.querySelector('[data-seat-feedback]');
        const markers = {wheelchair: '\u267f', companion: '+', stroller: 'P', child: 'J'};
        const specialLabel = seat => Object.hasOwn(markers, seat.type) ? (config.types?.[seat.type] || seat.type) : '';
        const typeLegend = root.querySelector('[data-seat-types]');
        const wheelchairNotice = root.querySelector('[data-wheelchair-notice]');
        const restrictedNotice = root.querySelector('[data-restricted-notice]');
        const knownSeats = new Map();
        const summary = root.querySelector('[data-seat-summary]');
        const selected = new Map(config.owned.map((seat) => [seat.id, seat.area]));
        const owned = new Set(selected.keys());
        let request = 0;
        let loaded = false;
        let overviewRequest = 0;
        let zoom = 1;
        let aspect = 1.5;
        const resize = () => {
            svg.style.width = `${100 * zoom}%`;
            const width = Math.max(280, root.querySelector('.jem-seat-selection-scroll').clientWidth);
            svg.style.height = `${Math.min(600, width / aspect) * zoom}px`;
            viewport.classList.toggle('is-pannable', viewport.scrollWidth > viewport.clientWidth
                || viewport.scrollHeight > viewport.clientHeight);
        };
        root.querySelectorAll('[data-seat-zoom]').forEach((button) => button.addEventListener('click', () => {
            zoom = button.dataset.seatZoom === 'fit' ? 1
                : Math.max(1, Math.min(8, zoom * (button.dataset.seatZoom === 'in' ? 1.5 : 1 / 1.5)));
            resize();
        }));

        /** Update final per-area totals, including selections made in other sectors. */
        function synchronise() {
            field.value = JSON.stringify([...selected.keys()]);
            if (wheelchairNotice) {
                const hasWheelchairSpace = areaData?.seats.some(seat => seat.type === 'wheelchair')
                    || [...selected.keys()].some(id => (knownSeats.get(id) || config.owned.find(seat => seat.id === id))?.type === 'wheelchair');
                wheelchairNotice.hidden = !hasWheelchairSpace;
            }
            if (restrictedNotice) restrictedNotice.hidden = !areaData?.seats.some(seat => seat.restricted_view)
                && ![...selected.keys()].some(id => (knownSeats.get(id) || config.owned.find(seat => seat.id === id))?.restricted_view);
            if (summary) {
                const groups = new Map();
                for (const [id, key] of selected) {
                    const seat = knownSeats.get(id) || config.owned.find(item => item.id === id);
                    if (!seat) continue;
                    const groupKey = JSON.stringify([key, seat.zone || '']);
                    if (!groups.has(groupKey)) groups.set(groupKey, {area: key, zone: seat.zone || '', seats: []});
                    groups.get(groupKey).seats.push(seat);
                }
                summary.replaceChildren();
                summary.hidden = groups.size === 0;
                if (groups.size) {
                    const heading = document.createElement('h4');
                    heading.textContent = order ? order.labels.order : config.labels.selected;
                    summary.append(heading);
                }
                let total = 0, complete = true;
                for (const group of groups.values()) {
                    const row = document.createElement('div');
                    row.className = 'jem-seat-summary-group';
                    const location = document.createElement('div');
                    location.className = 'jem-seat-summary-location';
                    const name = document.createElement('strong');
                    name.textContent = [...area.options].find(option => option.value === group.area)?.textContent || '';
                    location.append(name);
                    if (group.zone) {
                        const zoneName = document.createElement('span');
                        zoneName.textContent = config.labels.zone + ': ' + group.zone;
                        location.append(zoneName);
                    }
                    const seats = document.createElement(order ? 'table' : 'ul');
                    seats.className = order ? 'jem-seat-order-table' : 'jem-seat-summary-seats';
                    if (order) {
                        const header = seats.createTHead().insertRow();
                        [order.labels.seat, order.labels.ticket, order.labels.price].forEach(text => {
                            const cell = document.createElement('th'); cell.scope = 'col'; cell.textContent = text; header.append(cell);
                        });
                    }
                    group.seats.sort((a, b) => a.row.localeCompare(b.row, undefined, {numeric: true})
                        || a.label.localeCompare(b.label, undefined, {numeric: true}));
                    for (const seat of group.seats) {
                        const label = `${config.labels.row} ${seat.row} · ${config.labels.seat} ${seat.label}`
                            + (specialLabel(seat) ? ' (' + specialLabel(seat) + ')' : '')
                            + (seat.restricted_view ? ' (' + config.labels.restricted_view + ')' : '');
                        if (!order) {
                            const item = document.createElement('li'); item.textContent = label; seats.append(item); continue;
                        }
                        const choices = order.prices.filter(price => 'area:' + price.venue_capacity_area_id === group.area
                            && (seat.restricted_view || !price.view_rule || price.view_rule === 'any'));
                        // Options already passed server ACL/group checks. Group offers take precedence.
                        const groupOffers = choices.filter(price => Number(price.user_group_id) > 0);
                        const defaults = choices.filter(price => Number(price.is_default) === 1);
                        const preferred = (groupOffers.length ? groupOffers : defaults).slice()
                            .sort((a, b) => Number(a.unit_gross) - Number(b.unit_gross) || Number(a.id) - Number(b.id))[0];
                        const chosen = seatPrices.get(seat.id) || (preferred ? String(preferred.id) : choices.length === 1 ? String(choices[0].id) : '');
                        const price = choices.find(item => String(item.id) === chosen);
                        if (price) seatPrices.set(seat.id, chosen); else complete = false;
                        const line = seats.tBodies[0] || seats.createTBody();
                        const tr = line.insertRow(); const name = tr.insertCell(); name.textContent = label; name.dataset.label = order.labels.seat;
                        const type = tr.insertCell(); type.dataset.label = order.labels.ticket;
                        const select = document.createElement('select'); select.className = 'form-select'; select.required = true;
                        select.disabled = owned.has(seat.id);
                        select.setAttribute('aria-label', label + ' — ' + order.labels.ticket); select.dataset.seatPrice = String(seat.id);
                        if (choices.length !== 1) select.add(new Option(order.labels.choose, ''));
                        choices.forEach(price => select.add(new Option(price.name, String(price.id)))); select.value = chosen;
                        select.addEventListener('change', () => {
                            seatPrices.set(seat.id, select.value); synchronise();
                            root.querySelector(`[data-seat-price="${seat.id}"]`)?.focus();
                            form.dispatchEvent(new Event('change', {bubbles: true}));
                        });
                        type.append(select);
                        const amount = tr.insertCell(); amount.dataset.label = order.labels.price;
                        const minor = price ? Math.round(Number(price.unit_gross) * 100) : 0;
                        total += minor;
                        amount.textContent = price ? Number(price.unit_gross).toLocaleString(undefined, {style: 'currency', currency: price.currency}) : '—';

                    }
                    row.append(location, seats);
                    row.classList.toggle('jem-seat-order-group', !!order);
                    summary.append(row);
                }
                if (order && groups.size) {
                    const feeUnits = Math.max(0, selected.size + (order.feeOffset || 0));
                    const fee = Math.round(Number(order.fee || 0) * 100) * feeUnits;
                    if (fee > 0 && complete) {
                        total += fee;
                        const cost = document.createElement('p');
                        const formatted = (fee / 100).toLocaleString(undefined, {style: 'currency', currency: order.prices[0].currency});
                        cost.textContent = order.labels.fee + ' × ' + feeUnits + ': ' + formatted;
                        summary.append(cost);
                    }
                    const amount = document.createElement('p'); amount.className = 'jem-seat-order-total'; amount.dataset.orderTotal = '';
                    amount.setAttribute('aria-live', 'polite');
                    amount.textContent = order.labels.total + ': ' + (complete
                        ? (total / 100).toLocaleString(undefined, {style: 'currency', currency: order.prices[0].currency}) : '—');
                    summary.append(amount);
                }
            }
            if (!manual.checked) return;
            form.querySelectorAll('[name^="capacity_areas["]').forEach((input) => {
                const key = input.name.slice(15, -1);
                input.value = [...selected.values()].filter((value) => value === key).length;
                input.dispatchEvent(new Event('input', {bubbles: true}));
            });
            const prices = [...form.querySelectorAll('[data-price-area]')];
            prices.forEach(input => {
                input.value = [...selected.keys()].filter(id => seatPrices.get(id) === input.name.slice(7, -1)).length;
                input.dispatchEvent(new Event('input', {bubbles: true}));
            });
            if (order) {
                priceField.value = JSON.stringify(Object.fromEntries([...selected.keys()].filter(id => seatPrices.has(id)).map(id => [id, seatPrices.get(id)])));
                priceField.disabled = false;
            }
        }

        /** Render one sector with keyboard-operable, labelled positions and retained own seats. */
        function draw(data) {
            stopPan();
            svg.replaceChildren();
            let minX = Infinity, minY = Infinity, maxX = 0, maxY = 0;
            for (const seat of data.seats) {
                const angle = Number(seat.angle || 0) * Math.PI / 180;
                const width = Number(seat.width || seat.size), height = Number(seat.height || seat.size);
                const halfX = (Math.abs(Math.cos(angle)) * width + Math.abs(Math.sin(angle)) * height) / 2;
                const halfY = (Math.abs(Math.sin(angle)) * width + Math.abs(Math.cos(angle)) * height) / 2;
                minX = Math.min(minX, seat.x - halfX); minY = Math.min(minY, seat.y - halfY);
                maxX = Math.max(maxX, seat.x + halfX); maxY = Math.max(maxY, seat.y + halfY);
            }
            const hasDrawing = data.canvas.background || data.canvas.outline?.length || data.canvas.objects?.length;
            const bounds = data.seats.length && (!hasDrawing || data.zoneFocused) ? [minX - 45, minY - 30, Math.max(180, maxX - minX + 80), Math.max(120, maxY - minY + 60)]
                : [0, 0, data.canvas.width, data.canvas.height];
            svg.setAttribute('viewBox', bounds.join(' '));
            aspect = bounds[2] / bounds[3];
            zoom = 1;
            resize();
            const element = (tag, attributes, value = '') => {
                const node = document.createElementNS(ns, tag);
                Object.entries(attributes).forEach(([key, value]) => node.setAttribute(key, String(value)));
                node.textContent = value; return node;
            };
            if (data.canvas.background) {
                const imageUrl = new URL(data.canvas.background, location.href);
                if (imageUrl.origin === location.origin) svg.append(element('image', {href: imageUrl.href,
                    x: 0, y: 0, width: data.canvas.width, height: data.canvas.height,
                    opacity: .5, preserveAspectRatio: 'xMidYMid meet', 'pointer-events': 'none'}));
            }
            if (data.canvas.outline?.length) {
                const points = data.canvas.outline;
                let path = `M ${points[0].x} ${points[0].y}`;
                points.forEach((point, index) => {
                    const next = points[(index + 1) % points.length];
                    path += Number.isFinite(point.cx) && Number.isFinite(point.cy)
                        ? ` Q ${point.cx} ${point.cy} ${next.x} ${next.y}` : ` L ${next.x} ${next.y}`;
                });
                svg.append(element('path', {d: path + ' Z', fill: '#eaf0f6', 'fill-opacity': .12, stroke: '#315e7c', 'stroke-width': 1}));
            }
            (data.canvas.objects || []).forEach(item => {
                const group = element('g', {class: 'seatplan-public-decoration', 'pointer-events': 'none',
                    transform: `translate(${item.x},${item.y}) rotate(${item.angle || 0})`});
                window.JemPlanShapes.decoration(group, item);
                group.append(element('text', {x: 0, y: 0, 'font-size': 14}, item.label)); svg.append(group);
            });
            if (data.zoneFocused) navigation.drawZoneHighlight(svg, zone.value);
            const rowLabels = new Map();
            for (const seat of data.seats) {
                knownSeats.set(seat.id, seat);
                const button = document.createElementNS(ns, 'g');
                const rect = document.createElementNS(ns, 'rect');
                const text = document.createElementNS(ns, 'text');
                const fixed = !config.manage && (owned.has(seat.id) || seat.state === 'owned');
                const available = (seat.selectable ?? (seat.state === 'available' || (config.manage && seat.state === 'owned'))) && !fixed;
                button.dataset.seatId = String(seat.id);
                button.dataset.state = fixed ? 'owned' : seat.state;
                for (const name of ['fill', 'stroke']) {
                    if (/^#[0-9a-f]{6}$/i.test(seat[name])) button.style.setProperty('--seat-' + name, seat[name]);
                }
                button.setAttribute('transform', `rotate(${Number(seat.angle || 0)},${seat.x},${seat.y})`);
                button.classList.toggle('is-selected', selected.has(seat.id));
                button.setAttribute('role', 'button');
                button.setAttribute('tabindex', available ? '0' : '-1');
                button.setAttribute('aria-disabled', available ? 'false' : 'true');
                button.setAttribute('aria-pressed', selected.has(seat.id) ? 'true' : 'false');
                const label = `${seat.zone ? config.labels.zone + ' ' + seat.zone + ', ' : ''}${config.labels.row} ${seat.row}, ${config.labels.seat} ${seat.label}, ${config.types?.[seat.type] || seat.type}`;
                const title = document.createElementNS(ns, 'title');
                title.textContent = label + (seat.restricted_view ? ', ' + config.labels.restricted_view : '')
                    + ': ' + config.labels[fixed ? 'owned' : seat.state];
                button.setAttribute('aria-label', title.textContent);
                const width = Number(seat.width || seat.size), height = Number(seat.height || seat.size);
                rect.setAttribute('x', seat.x - width / 2);
                rect.setAttribute('y', seat.y - height / 2);
                rect.setAttribute('width', width);
                rect.setAttribute('height', height);
                rect.setAttribute('rx', 3);
                text.setAttribute('x', seat.x);
                text.setAttribute('y', seat.y);
                text.setAttribute('font-size', Math.min(width, height) * 0.45);
                text.setAttribute('transform', `rotate(${-Number(seat.angle || 0)},${seat.x},${seat.y})`);
                text.textContent = seat.state === 'blocked' ? '\u00d7' : seat.label;
                button.append(title, rect);
                if (window.JemPlanShapes.seat(button, seat.symbol, seat.x, seat.y, width, height)) rect.classList.add('jem-seat-hitbox');
                if (seat.restricted_view) button.append(element('path', {
                    d: `M${seat.x},${seat.y - height / 2} h${width / 2} v${height / 2} Z`, fill: '#9a4f00', 'aria-hidden': 'true'
                }));
                if (specialLabel(seat)) {
                    const badge = element('text', {x: seat.x - width * .30, y: seat.y - height * .27,
                        'font-size': Math.min(width, height) * .32, 'aria-hidden': 'true'}, markers[seat.type]);
                    button.append(badge);
                }
                button.append(text);
                const toggle = () => {
                    if (!available) return;
                    if (selected.has(seat.id)) selected.delete(seat.id);
                    else selected.set(seat.id, data.area);
                    button.classList.toggle('is-selected', selected.has(seat.id));
                    button.setAttribute('aria-pressed', selected.has(seat.id) ? 'true' : 'false');
                    synchronise();
                    form.dispatchEvent(new Event('change', {bubbles: true}));
                };
                button.addEventListener('click', toggle);
                button.addEventListener('keydown', (event) => {
                    if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) {
                        event.preventDefault();
                        const horizontal = ['ArrowLeft', 'ArrowRight'].includes(event.key);
                        const sign = ['ArrowLeft', 'ArrowUp'].includes(event.key) ? -1 : 1;
                        const next = data.seats.map(candidate => {
                            const dx = candidate.x - seat.x, dy = candidate.y - seat.y;
                            const forward = (horizontal ? dx : dy) * sign;
                            const cross = Math.abs(horizontal ? dy : dx);
                            return {candidate, forward, score: Math.hypot(dx, dy) + cross * 2};
                        }).filter(item => item.forward > .01 && (item.candidate.selectable ?? item.candidate.state === 'available'))
                            .sort((a, b) => a.score - b.score)[0];
                        const target = next && svg.querySelector(`[data-seat-id="${next.candidate.id}"]`);
                        target?.focus(); target?.scrollIntoView({block: 'nearest', inline: 'nearest'}); return;
                    }
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        toggle();
                    }
                });
                svg.append(button);
                const rowKey = JSON.stringify([seat.zone || '', seat.row]);
                if (!rowLabels.has(rowKey)) rowLabels.set(rowKey, []);
                rowLabels.get(rowKey).push(seat);
            }
            const types = [...new Set(data.seats.map(seat => seat.type))].filter(type => Object.hasOwn(markers, type));
            if (typeLegend) {
                typeLegend.textContent = types.map(type => markers[type] + ' ' + (config.types?.[type] || type)).join(' · ');
                typeLegend.hidden = types.length === 0;
            }
            // Extend the physical row, not the screen's horizontal axis. Curved labels retain the row radius.
            for (const row of rowLabels.values()) {
                row.sort((a, b) => a.x - b.x || a.y - b.y);
                const seat = row[0];
                const neighbour = row.slice(1).sort((a, b) => Math.hypot(a.x - seat.x, a.y - seat.y)
                    - Math.hypot(b.x - seat.x, b.y - seat.y))[0];
                const gap = Number(seat.width || seat.size) / 2 + 12;
                const origin = data.canvas.row_origin;
                let x, y;
                if (Array.isArray(origin) && origin.length === 2 && neighbour) {
                    const dx = seat.x - origin[0], dy = seat.y - origin[1];
                    const radius = Math.hypot(dx, dy);
                    const sign = Math.sign(dx * (neighbour.y - origin[1]) - dy * (neighbour.x - origin[0])) || 1;
                    const angle = Math.atan2(dy, dx) - sign * gap / Math.max(radius, 1);
                    x = origin[0] + radius * Math.cos(angle); y = origin[1] + radius * Math.sin(angle);
                } else {
                    const angle = neighbour ? Math.atan2(neighbour.y - seat.y, neighbour.x - seat.x)
                        : Number(seat.angle || 0) * Math.PI / 180;
                    x = seat.x - gap * Math.cos(angle); y = seat.y - gap * Math.sin(angle);
                }
                svg.append(element('text', {x, y, 'font-size': 10, 'data-row-label': seat.row,
                    'text-anchor': 'middle', 'dominant-baseline': 'central', 'pointer-events': 'none'}, seat.row));
            }
        }

        /** Keep quantities and choices across zones; only the visible drawing is narrowed. */
        function showZone() {
            svg.replaceChildren();
            detail.hidden = true;
            if (!areaData) return;
            if (zoneLabels.length > 1 && zone.value === '') {
                feedback.textContent = config.labels.zone_select;
                return;
            }
            const label = zoneLabels[Number(zone.value)];
            const seats = zoneLabels.length > 1 ? areaData.seats.filter(seat => (seat.zone || '') === label) : areaData.seats;
            detail.hidden = false;
            root.querySelector('[data-seat-detail-caption]').textContent = config.labels.seat_map + ' — '
                + (area.selectedOptions[0]?.textContent || '') + (zoneLabels.length > 1 ? ' / ' + (label || config.labels.zone_unassigned) : '');
            navigation.highlightZone(zone.value);
            draw({...areaData, seats, zoneFocused: zoneLabels.length > 1});
            feedback.textContent = '';
        }

        /** Refresh availability; late responses from a previously selected sector are ignored. */
        async function load() {
            const serial = ++request;
            loaded = false;
            areaData = null;
            detail.hidden = true;
            navigation.clearZones();
            svg.replaceChildren();
            feedback.textContent = config.labels.loading;
            try {
                const url = new URL(config.url, window.location.href);
                url.searchParams.set('area', area.value);
                const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store'});
                const result = await response.json();
                if (serial !== request) return;
                if (!response.ok || !result.success) throw new Error(result.message || config.labels.load_failed);
                for (const seat of result.data.seats) {
                    if (seat.state === 'owned' && !config.manage) {
                        owned.add(seat.id);
                        selected.set(seat.id, result.data.area);
                    } else if (seat.selectable === false || ['unavailable', 'occupied', 'blocked'].includes(seat.state)) selected.delete(seat.id);
                }
                areaData = result.data;
                areaData.seats.forEach(seat => knownSeats.set(seat.id, seat));
                zoneLabels = [...new Set(areaData.seats.map(seat => seat.zone || ''))].sort((a, b) => a.localeCompare(b, undefined, {numeric: true}));
                zone.replaceChildren(new Option(config.labels.zone_select, ''));
                zoneLabels.forEach((label, index) => zone.add(new Option(label || config.labels.zone_unassigned, String(index))));
                navigation.zones(areaData, zoneLabels, index => {
                    zone.value = String(index);
                    showZone();
                });
                zone.value = zoneLabels.length < 2 ? '0' : '';
                loaded = true;
                showZone();
                synchronise();
            } catch (error) {
                if (serial === request) feedback.textContent = error.message || config.labels.load_failed;
            }
        }
        /** Load public area outlines first; seat inventory is fetched only for the chosen area. */
        async function loadOverview() {
            if (overviewReady) {
                if (area.value) {
                    navigation.highlightArea(area.value);
                    load();
                }
                return;
            }
            const serial = ++overviewRequest;
            feedback.textContent = config.labels.loading;
            try {
                const url = new URL(config.url, window.location.href);
                url.searchParams.set('overview', '1');
                const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store'});
                const result = await response.json();
                if (serial !== overviewRequest) return;
                if (!response.ok || !result.success) throw new Error(result.message || config.labels.load_failed);
                const allowed = new Set([...area.options].map(option => option.value));
                const maps = result.data.map(map => ({...map, areas: map.areas.filter(item => allowed.has(item.key))}))
                    .filter(map => map.areas.length);
                navigation.overview(maps, key => {
                    area.value = key;
                    navigation.highlightArea(key);
                    load();
                });
                overviewReady = true;
                feedback.textContent = config.labels.area_select;
                const areas = maps.flatMap(map => map.areas);
                if (areas.length === 1 || areas.some(item => item.key === area.value)) {
                    if (areas.length === 1) area.value = areas[0].key;
                    navigation.highlightArea(area.value);
                    load();
                }
            } catch (error) {
                if (serial === overviewRequest) feedback.textContent = error.message || config.labels.load_failed;
            }
        }
        manual.addEventListener('change', () => {
            if (order) {
                form.querySelector('[data-order-quantities]').hidden = manual.checked;
                priceField.disabled = !manual.checked;
                root.querySelectorAll('[data-seat-price]').forEach(input => { input.disabled = !manual.checked || owned.has(Number(input.dataset.seatPrice)); });
            }
            field.disabled = !manual.checked;
            if (manual.checked) field.name = 'seat_selection';
            else field.removeAttribute('name');
            panel.hidden = !manual.checked;
            form.querySelectorAll('[name^="capacity_areas["]').forEach((input) => { input.readOnly = manual.checked; });
            if (manual.checked) loadOverview();
            else request++;
        });
        // The server identifies the affected sector. Only the visitor chooses the actual positions.
        function openManualArea(key) {
            if (![...area.options].some(option => option.value === key)) return;
            area.value = key;
            manual.checked = true;
            manual.dispatchEvent(new Event('change', {bubbles: true}));
            manual.focus();
        }
        form.addEventListener('jem:manual-seats', event => openManualArea(event.detail));
        if (config.manualArea) openManualArea(config.manualArea);
        area.addEventListener('change', () => { navigation.highlightArea(area.value); load(); });
        zone.addEventListener('change', showZone);
        form.addEventListener('submit', (event) => {
            const cancelling = form.querySelector('[name="reg_check"]:checked')?.value === '-1';
            field.disabled = !manual.checked || cancelling;
            if (field.disabled) field.removeAttribute('name');
            else field.name = 'seat_selection';
            if (manual.checked && !cancelling && !loaded) {
                event.preventDefault();
                feedback.textContent = config.labels.load_failed;
            }
        });
    });
})();
