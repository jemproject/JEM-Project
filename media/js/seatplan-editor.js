/** JEM visual seat-plan editor. Geometry is revalidated by the server before saving. */
(() => {
    'use strict';
    const options = window.Joomla?.getOptions('com_jem.seatplan');
    if (!options?.overview || !document.getElementById('seatplan-canvas')) return;
    const get = (id) => document.getElementById(`seatplan-${id}`);
    const text = (key) => options.labels[key] || key;
    const namespace = 'http://www.w3.org/2000/svg';
    let overview = options.overview;
    let seats = [];
    let area = '';
    let canvas = {width: 1000, height: 700};
    let polygon = [];
    let dirty = false;
    let busy = false;
    let request = 0;
    let selection = new Set();
    const changedSeatFields = new Set();
    let history = [];
    let future = [];
    let svg;
    let dragging;
    let showingOverview = false;
    let drawingOutline = false;
    let viewport = null;
    let anchor = null;
    let drawing = {floor: 0, floor_label: '', outline: [], overview_path: [], objects: []};
    let editingShape = false;
    let selectedVertex = -1;
    let renderedItems = new Map();
    const natural = new Intl.Collator(undefined, {numeric: true, sensitivity: 'base'});

    /** Create an inert SVG node; labels never pass through innerHTML. */
    function node(tag, attrs = {}, content = '') {
        const result = document.createElementNS(namespace, tag);
        Object.entries(attrs).forEach(([name, value]) => result.setAttribute(name, String(value)));
        if (content) result.textContent = content;
        return result;
    }

    function editable() { return !!overview.plan && Number(overview.plan.published) === 0 && !busy; }
/** @return {string} Area image, falling back to its layout plan when absent. */
    function backgroundUrl() {
        return (!showingOverview && areaDefinition()?.background_url) || overview.layout.background_url || '';
    }
    function areaDefinition() { return overview.areas.find(item => item.code === area); }
    function uuid() { return crypto.randomUUID().replaceAll('-', ''); }

    function message(value, error = false) {
        const element = get('message');
        element.className = value ? `alert alert-${error ? 'danger' : 'info'}` : '';
        element.textContent = value;
    }

    /** Call only the fixed backend editor endpoint with a Joomla token for writes. */
    async function api(action, values = {}, mutation = true) {
        const params = new URLSearchParams({layout_id: String(overview.layout.id), ...values});
        let url = options.endpoint + action;
        const init = {credentials: 'same-origin', headers: {'Accept': 'application/json'}};
        if (mutation) {
            params.set(options.token, '1');
            init.method = 'POST';
            init.body = params;
        } else {
            url += '&' + params;
        }
        const response = await fetch(url, init);
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error(data.message || text('invalid'));
        return data.data;
    }

    /** @return {string} Current draft geometry for a bounded local history entry. */
    function snapshot() { return JSON.stringify({seats, canvas, polygon, drawing}); }

    /** @param {Array<string>} stack Undo or redo history. @param {string} state Draft snapshot. */
    function pushHistory(stack, state) {
        stack.push(state);
        while (stack.length > 10 || stack.reduce((sum, value) => sum + value.length, 0) > 10000000) stack.shift();
    }

    /** Record a new edit and discard the abandoned redo branch. */
    function remember() {
        pushHistory(history, snapshot()); future = []; dirty = true;
    }

    /** @param {string} state Draft snapshot to restore. @return {void} */
    function restore(state) {
        const previous = JSON.parse(state);
        seats = previous.seats; canvas = previous.canvas; polygon = previous.polygon; drawing = previous.drawing;
        get('floor').value = drawing.floor; get('floor-label').value = drawing.floor_label; syncAssignment(); fillFloors();
        get('width').value = canvas.width; get('height').value = canvas.height;
        selection.clear(); editingShape = false; drawingOutline = false; selectedVertex = -1; dirty = true; render();
    }

    function controls() {
        get('state').textContent = overview.plan
            ? `${text(Number(overview.plan.published) === 1 ? 'published' : 'draft')} \u00b7 v${overview.plan.revision}`
            : text('no_plan');
        get('canvas').classList.toggle('is-readonly', !editable());
        for (const [id, active] of [['overview', showingOverview], ['sector', !showingOverview]]) {
            get(id).classList.toggle('active', active);
            get(id).setAttribute('aria-pressed', String(active));
        }
        for (const id of ['fit', 'zoom-in', 'zoom-out', 'full']) {
            get(id).disabled = showingOverview || (id === 'fit' && !seats.length);
        }
        get('draft').disabled = busy || (overview.plan && Number(overview.plan.published) === 0);
        ['save', 'publish', 'generate-table', 'generate', 'edit', 'delete', 'undo', 'copy', 'resize', 'outline', 'outline-finish'].forEach(id => { get(id).disabled = !editable(); });
        ['generate', 'generate-table', 'edit', 'delete', 'copy'].forEach(id => { get(id).disabled ||= showingOverview; });
        ['edit', 'delete', 'copy'].forEach(id => { get(id).disabled ||= selection.size === 0; });
        ['edit', 'copy'].forEach(id => { get(id).disabled ||= !seats.some(seat => selection.has(seat.key)); });
        ['align-horizontal', 'align-vertical', 'distribute-horizontal', 'distribute-vertical'].forEach(id => {
            get(id).disabled = !editable() || showingOverview || editingShape || drawingOutline || selection.size < 2;
        });
        ['colour', 'add-label', 'add-stage', 'add-screen', 'add-rectangle', 'add-ellipse', 'add-line', 'add-stairs', 'shape-edit', 'shape-curve', 'shape-insert', 'shape-delete'].forEach(id => {
            get(id).disabled = !editable();
        });
        get('colour').disabled ||= selection.size === 0 || showingOverview;
        ['shape-curve', 'shape-insert', 'shape-delete'].forEach(id => { get(id).disabled ||= !editingShape || selectedVertex < 0; });
        get('edit-object').disabled = !editable() || !drawing.objects.some(item => selection.has(item.key));
        ['floor', 'floor-label', 'assignment-mode', 'assignment-rows', 'assignment-front', 'assignment-x', 'assignment-y', 'assignment-selected'].forEach(id => { get(id).disabled = !editable(); });
        get('assignment-selected').disabled ||= !seats.some(seat => selection.has(seat.key));
        get('area').disabled = busy || !overview.plan;
        get('undo').disabled = !editable() || history.length === 0;
        get('redo').disabled = !editable() || future.length === 0;
        get('outline').setAttribute('aria-pressed', String(drawingOutline));
        get('shape-edit').setAttribute('aria-pressed', String(editingShape));
        get('shape-curve').setAttribute('aria-pressed', String(editingShape && Number.isFinite(activePath()[selectedVertex]?.cx)));
        get('outline-finish').hidden = !drawingOutline;
        get('shape-insert').disabled ||= activePath().length >= 100;
        get('shape-delete').disabled ||= activePath().length <= 3;
        get('background-info').hidden = !!backgroundUrl() || get('background').getAttribute('aria-pressed') !== 'true';
        get('background-info').textContent = text('background_empty');
        get('transparency').disabled = !backgroundUrl() || get('background').getAttribute('aria-pressed') !== 'true';
        renderBlockPreview();
    }

    function fillAreas() {
        get('area').replaceChildren();
        overview.areas.forEach(item => {
            const option = document.createElement('option');
            option.value = item.code;
            option.textContent = `${item.name} (${item.capacity})`;
            get('area').append(option);
        });
        if (!overview.areas.some(item => item.code === area)) area = overview.areas[0]?.code || '';
        get('area').value = area;
    }

    /** Load the selected sector only; discard responses from a previous selection. */
    async function loadArea() {
        const serial = ++request;
        selection.clear(); anchor = null; history = []; future = []; dirty = false;
        seats = [];
        const geometry = overview.plan?.geometry?.areas?.[area] || {};
        canvas = {width: Number(geometry.width || 1000), height: Number(geometry.height || 700)};
        polygon = geometry.polygon || [];
        drawing = structuredClone(geometry.drawing || {floor: 0, floor_label: '', outline: [], overview_path: [], objects: []});
        drawing.objects ||= []; drawing.outline ||= []; drawing.overview_path ||= [];
        get('floor').value = drawing.floor || 0;
        get('floor-label').value = drawing.floor_label || '';
        syncAssignment();
        editingShape = false; drawingOutline = false; selectedVertex = -1; anchor = null;
        fillFloors();
        viewport = null;
        get('width').value = canvas.width;
        get('height').value = canvas.height;
        if (!overview.plan || !area) { render(); return; }
        busy = true; controls(); message(text('loading'));
        try {
            const result = await api('area', {plan_id: overview.plan.id, area_code: area}, false);
            if (serial !== request) return;
            seats = result;
            message('');
        } catch (error) {
            if (serial === request) message(error.message, true);
        } finally {
            if (serial === request) { busy = false; controls(); render(); }
        }
    }

    /** Highlight obvious duplicate labels and geometric collisions before submission. */
    function validateDrawing() {
        const errors = [];
        const labels = new Map();
        const grid = new Map();
        for (const [index, seat] of seats.entries()) {
            if (errors.length >= 100) break;
            const label = `${seat.row}\0${seat.label}`.toLocaleLowerCase();
            if (labels.has(label)) errors.push({code: 'label', seats: [labels.get(label), index]});
            labels.set(label, index);
            const halfX = extent(seat, 'x'), halfY = extent(seat, 'y');
            if (seat.x < halfX || seat.y < halfY || seat.x + halfX > canvas.width || seat.y + halfY > canvas.height) {
                errors.push({code: 'position', seats: [index]});
            }
            const gx = Math.floor(seat.x / 128), gy = Math.floor(seat.y / 128);
            for (let x = gx - 1; x <= gx + 1; x++) for (let y = gy - 1; y <= gy + 1; y++) {
                for (const other of grid.get(`${x}:${y}`) || []) {
                    if (errors.length >= 100) break;
                    if (overlaps(seat, seats[other])
                        && errors.length < 100) errors.push({code: 'overlap', seats: [other, index]});
                }
            }
            const key = `${gx}:${gy}`;
            if (!grid.has(key)) grid.set(key, []);
            grid.get(key).push(index);
        }
        errors.push(...capacityWarnings().map(detail => ({code: 'capacity', seats: [], detail})));
        return errors;
    }

    function capacityWarnings(added = 0) {
        const active = areaDefinition();
        if (!active) return [];
        const physical = seats.filter(seat => seat.counts_capacity !== false).length + added;
        const total = overview.areas.reduce((sum, item) =>
            sum + (item === active ? physical : Number(item.counts?.physical || 0)), 0);
        const warnings = [];
        const layout = overview.layout;
        const limits = [[active.name, physical, Number(active.capacity)], [layout.name, total, Number(layout.capacity)]];
        if (Number(layout.venue_capacity) > 0) limits.push([layout.venue, total, Number(layout.venue_capacity)]);
        for (const [name, count, limit] of limits) {
            if (count > limit) {
                warnings.push(capacityMessage(name, count, limit));
            }
        }
        return warnings;
    }

    function capacityMessage(name, count, limit) {
        const values = {name, count, limit, excess: count - limit};
        return text('capacity_exceeded').replace(/\{(name|count|limit|excess)\}/g, (_, key) => values[key]);
    }

    /** Rotated-rectangle separating-axis check, equivalent to the server validator. */
    function overlaps(a, b) {
        const aa = Number(a.angle || 0) * Math.PI / 180, ba = Number(b.angle || 0) * Math.PI / 180;
        return [[Math.cos(aa), Math.sin(aa)], [-Math.sin(aa), Math.cos(aa)], [Math.cos(ba), Math.sin(ba)], [-Math.sin(ba), Math.cos(ba)]].every(([nx, ny]) => {
            const radius = Number(a.width || a.size || 16) / 2 * Math.abs(nx * Math.cos(aa) + ny * Math.sin(aa))
                + Number(a.height || a.size || 16) / 2 * Math.abs(-nx * Math.sin(aa) + ny * Math.cos(aa))
                + Number(b.width || b.size || 16) / 2 * Math.abs(nx * Math.cos(ba) + ny * Math.sin(ba))
                + Number(b.height || b.size || 16) / 2 * Math.abs(-nx * Math.sin(ba) + ny * Math.cos(ba));
            return Math.abs((a.x - b.x) * nx + (a.y - b.y) * ny) < radius - 0.000001;
        });
    }

    function showErrors(errors) {
        get('errors').replaceChildren();
        if (!errors.length) return;
        const list = document.createElement('ul');
        list.className = 'alert alert-danger mt-3';
        const codes = new Set();
        errors.forEach(error => {
            const description = error.detail || (error.code === 'capacity' && error.actual > error.expected
                ? capacityMessage(error.name || areaDefinition()?.name || '', error.actual, error.expected)
                : text(`error_${error.code}`));
            if (codes.has(description)) return;
            codes.add(description);
            const li = document.createElement('li');
            li.textContent = description;
            list.append(li);
        });
        get('errors').append(list);
    }

    /** Objects share selection gestures but decorative objects never represent tickets. */
    function objects() { return [...seats, ...drawing.objects]; }
    function transform(item) { return `translate(${item.x},${item.y}) rotate(${Number(item.angle || 0)})`; }
    function extent(item, axis) {
        const angle = Number(item.angle || 0) * Math.PI / 180;
        const width = Number(item.width || item.size || 16), height = Number(item.height || item.size || 16);
        return axis === 'x' ? (Math.abs(Math.cos(angle)) * width + Math.abs(Math.sin(angle)) * height) / 2
            : (Math.abs(Math.sin(angle)) * width + Math.abs(Math.cos(angle)) * height) / 2;
    }

    /** Closed quadratic paths are built from validated numbers, never submitted SVG. */
    function pathData(points) {
        if (!points.length) return '';
        let value = `M ${points[0].x} ${points[0].y}`;
        points.forEach((point, index) => {
            const next = points[(index + 1) % points.length];
            value += Number.isFinite(point.cx) && Number.isFinite(point.cy)
                ? ` Q ${point.cx} ${point.cy} ${next.x} ${next.y}` : ` L ${next.x} ${next.y}`;
        });
        return value + ' Z';
    }
    function activePath() { return showingOverview ? drawing.overview_path : drawing.outline; }
    function initialisePath() {
        const points = activePath();
        if (points.length) return points;
        const width = showingOverview ? 1000 : canvas.width, height = showingOverview ? 700 : canvas.height;
        const initial = showingOverview && polygon.length >= 3 ? polygon.map(([x, y]) => ({x, y}))
            : [{x: 10, y: 10}, {x: width - 10, y: 10}, {x: width - 10, y: height - 10}, {x: 10, y: height - 10}];
        points.push(...initial);
        return points;
    }
    function shapeHandles() {
        if (!editingShape || !editable()) return;
        const points = activePath();
        points.forEach((point, index) => {
            if (Number.isFinite(point.cx)) {
                const next = points[(index + 1) % points.length];
                svg.append(node('polyline', {points: `${point.x},${point.y} ${point.cx},${point.cy} ${next.x},${next.y}`,
                    fill: 'none', stroke: '#8e5800', 'stroke-width': 1, 'pointer-events': 'none'}));
                svg.append(node('circle', {cx: point.cx, cy: point.cy, r: 5, 'data-control': index, class: 'seatplan-handle seatplan-control'}));
            }
            svg.append(node('circle', {cx: point.x, cy: point.y, r: selectedVertex === index ? 7 : 5,
                'data-vertex': index, class: 'seatplan-handle'}));
        });
    }
    function fillFloors() {
        const previous = get('floor-view').value;
        get('floor-view').replaceChildren();
        const all = document.createElement('option'); all.value = ''; all.textContent = text('all_floors'); get('floor-view').append(all);
        const floors = new Map();
        overview.areas.forEach(item => {
            const meta = item.code === area ? drawing : (overview.plan?.geometry?.areas?.[item.code]?.drawing || {});
            floors.set(Number(meta.floor || 0), meta.floor_label || '');
        });
        [...floors].sort((a, b) => a[0] - b[0]).forEach(([floor, label]) => {
            const option = document.createElement('option'); option.value = String(floor); option.textContent = label ? `${floor} \u00b7 ${label}` : String(floor);
            get('floor-view').append(option);
        });
        get('floor-view').value = [...get('floor-view').options].some(item => item.value === previous) ? previous : '';
    }

    /**
     * Map area coordinates onto the overview if the two outlines describe the
     * same placement. Independent detail drawings may have no such mapping.
     * @param {object} detail Area drawing
     * @param {Array} fallback Saved overview polygon
     * @returns {DOMMatrix|null} Detail-to-overview transform
     */
    function overviewPlacement(detail, fallback) {
        const local = detail?.outline || [];
        const general = detail?.overview_path?.length ? detail.overview_path
            : (fallback || []).map(([x, y]) => ({x, y}));
        if (local.length < 3 || local.length !== general.length) return null;
        function bounds(points) {
            return {
                x: Math.min(...points.map(p => p.x)), y: Math.min(...points.map(p => p.y)),
                right: Math.max(...points.map(p => p.x)), bottom: Math.max(...points.map(p => p.y))
            };
        }
        const from = bounds(local), to = bounds(general);
        const sx = (to.right - to.x) / (from.right - from.x), sy = (to.bottom - to.y) / (from.bottom - from.y);
        if (!Number.isFinite(sx) || !Number.isFinite(sy) || sx <= 0 || sy <= 0) return null;
        const tx = to.x - sx * from.x, ty = to.y - sy * from.y;
        // Stored outlines are rounded. Do not overlay unrelated or rotated detail drawings.
        const matches = local.every((p, i) => Math.abs(p.x * sx + tx - general[i].x) <= 0.5
            && Math.abs(p.y * sy + ty - general[i].y) <= 0.5);
        return matches ? new DOMMatrix([sx, 0, 0, sy, tx, ty]) : null;
    }

    /** Build one non-editable SVG path for the physical positions of a neighbouring area. */
    function seatSilhouettes(rows) {
        return rows.map(seat => {
            const w = Number(seat.width || seat.size || 16) / 2, h = Number(seat.height || seat.size || 16) / 2;
            const angle = Number(seat.angle || 0) * Math.PI / 180, cos = Math.cos(angle), sin = Math.sin(angle);
            const corners = [[-w, -h], [w, -h], [w, h], [-w, h]].map(([x, y]) =>
                (Number(seat.x) + x * cos - y * sin).toFixed(1) + ' ' + (Number(seat.y) + x * sin + y * cos).toFixed(1));
            return 'M' + corners.join('L') + 'Z';
        }).join('');
    }

    let contextRevision;
    const contextSeats = new Map();
    let contextQueue = Promise.resolve();

    /** Add context behind the active layer. One focus target opens each neighbouring area. */
    function renderNeighbours() {
        const plan = overview.plan, current = overviewPlacement(drawing, polygon);
        if (!plan || !current || overview.areas.length < 2) return;
        const revision = plan.id + ':' + plan.edit_version;
        if (contextRevision !== revision) { contextSeats.clear(); contextRevision = revision; }
        const toActive = current.inverse();
        for (const item of overview.areas) {
            if (item.code === area) continue;
            const geometry = plan.geometry?.areas?.[item.code], source = geometry?.drawing;
            if (!source || Number(source.floor || 0) !== Number(drawing.floor || 0)) continue;
            const placement = overviewPlacement(source, geometry.polygon);
            if (!placement) continue;
            const group = node('g', {'data-area': item.code, tabindex: 0, role: 'button',
                'aria-label': item.name, class: 'seatplan-neighbour', transform: toActive.multiply(placement).toString()});
            group.append(node('title', {}, item.name), node('path', {d: pathData(source.outline), fill: 'transparent'}));
            svg.append(group);
            let entry = contextSeats.get(item.code);
            if (!entry) {
                entry = {group, path: null};
                contextSeats.set(item.code, entry);
                // Limit concurrent reads on large venues. A failed preview never affects the editable inventory.
                contextQueue = contextQueue.then(async () => {
                    if (contextRevision !== revision) return;
                    const rows = await api('area', {plan_id: plan.id, area_code: item.code}, false);
                    entry.path = node('path', {d: seatSilhouettes(rows), class: 'seatplan-neighbour-seats',
                        'data-count': rows.length, 'pointer-events': 'none'});
                    entry.group.append(entry.path);
                }).catch(() => { if (contextSeats.get(item.code) === entry) contextSeats.delete(item.code); });
            } else {
                entry.group = group;
                if (entry.path) group.append(entry.path);
            }
        }
    }

    function render() {
        renderedItems = new Map();
        const focusedSeat = document.activeElement?.closest('[data-key]')?.dataset.key;
        const bounds = showingOverview ? [0, 0, 1000, 700] : (viewport || [0, 0, canvas.width, canvas.height]);
        svg = node('svg', {viewBox: bounds.join(' '), 'aria-label': areaDefinition()?.name || ''});
        if (get('background').getAttribute('aria-pressed') === 'true') {
            const background = backgroundUrl();
            if (background) svg.append(node('image', {href: background, x: 0, y: 0,
                width: showingOverview ? 1000 : canvas.width, height: showingOverview ? 700 : canvas.height,
                preserveAspectRatio: 'xMidYMid meet', opacity: (100 - Number(get('transparency').value)) / 100, 'pointer-events': 'none'}));
        }
        if (showingOverview) {
            [...overview.areas].sort((a, b) => Number(overview.plan?.geometry?.areas?.[a.code]?.drawing?.floor || 0) - Number(overview.plan?.geometry?.areas?.[b.code]?.drawing?.floor || 0)).forEach((item, index) => {
                const meta = item.code === area ? drawing : (overview.plan?.geometry?.areas?.[item.code]?.drawing || {});
                if (get('floor-view').value !== '' && Number(get('floor-view').value) !== Number(meta.floor || 0)) return;
                let points = item.code === area ? polygon : (overview.plan?.geometry?.areas?.[item.code]?.polygon || []);
                if (points.length < 3) {
                    const x = 30 + (index % 3) * 320, y = 30 + Math.floor(index / 3) * 160;
                    points = [[x, y], [x + 280, y], [x + 280, y + 120], [x, y + 120]];
                }
                const group = node('g', {'data-area': item.code, role: 'button', tabindex: 0, 'aria-label': `${item.name}, ${meta.floor_label || meta.floor || 0}`});
                group.append(node('path', {d: pathData(meta.overview_path?.length >= 3 ? meta.overview_path : points.map(([x, y]) => ({x, y}))),
                    fill: /^#[0-9a-f]{6}$/i.test(item.color) ? item.color : '#7295b1', 'fill-opacity': 0.35,
                    stroke: item.code === area ? '#155dd6' : '#315e7c', 'stroke-width': 3}));
                const center = points.reduce((p, next) => [p[0] + next[0] / points.length, p[1] + next[1] / points.length], [0, 0]);
                group.append(node('text', {x: center[0], y: center[1], 'text-anchor': 'middle', fill: '#10253b'}, item.name));
                svg.append(group);
            });
            if (drawingOutline && activePath().length) {
                svg.append(node('polyline', {points: activePath().map(point => `${point.x},${point.y}`).join(' '),
                    fill: 'none', stroke: '#d45500', 'stroke-width': 4, 'pointer-events': 'none'}));
            }
            shapeHandles(); get('canvas').replaceChildren(svg); controls(); return;
        }
        renderNeighbours();
        if (drawing.outline.length) svg.append(node('path', {d: pathData(drawing.outline), fill: '#7295b1',
            'fill-opacity': .12, stroke: '#315e7c', 'stroke-width': 2, 'pointer-events': 'none'}));
        drawing.objects.forEach(item => {
            const group = node('g', {'data-key': item.key, transform: transform(item), tabindex: 0,
                role: 'button', 'aria-label': item.label, 'aria-pressed': String(selection.has(item.key)),
                class: `seatplan-decoration${selection.has(item.key) ? ' is-selected' : ''}`});
            window.JemPlanShapes.decoration(group, item);
            group.append(node('text', {}, item.label));
            svg.append(group); renderedItems.set(item.key, group);
        });
        const errors = validateDrawing();
        const bad = new Set(errors.flatMap(error => error.seats));
        if (get('row-guides').checked) {
            const rows = new Map();
            seats.forEach(seat => { if (!rows.has(seat.row)) rows.set(seat.row, []); rows.get(seat.row).push(seat); });
            rows.forEach(row => {
                row.sort((a, b) => natural.compare(a.label, b.label));
                svg.append(node('polyline', {points: row.map(seat => `${seat.x},${seat.y}`).join(' '),
                    class: 'seatplan-row-guide', 'pointer-events': 'none'}));
            });
        }
        seats.forEach((seat, index) => {
            const width = Number(seat.width || seat.size || 16), height = Number(seat.height || seat.size || 16);
            const group = node('g', {'data-key': seat.key, transform: transform(seat), tabindex: 0,
                style: `--seat-fill:${seat.fill || '#dcebf6'};--seat-stroke:${seat.stroke || '#315e7c'}`,
                role: 'button', 'aria-pressed': selection.has(seat.key) ? 'true' : 'false',
                'aria-label': `${text('row')} ${seat.row}, ${text('seat')} ${seat.label}${seat.disabled ? ', ' + text('disabled') : ''}`
                    + (seat.restricted_view ? ', ' + text('restricted_view') : ''),
                class: ['seatplan-seat', seat.disabled ? 'is-disabled' : '', seat.counts_capacity === false ? 'is-auxiliary' : '',
                    selection.has(seat.key) ? 'is-selected' : '', bad.has(index) ? 'has-error' : ''].filter(Boolean).join(' ')});
            const rect = node('rect', {x: -width / 2, y: -height / 2, width, height, rx: 3});
            group.append(rect);
            if (window.JemPlanShapes.seat(group, seat.symbol, 0, 0, width, height)) rect.classList.add('jem-seat-hitbox');
            if (seat.restricted_view) group.append(node('path', {d: `M0,${-height / 2} h${width / 2} v${height / 2} Z`, fill: '#9a4f00'}));
            group.append(node('text', {x: 0, y: 0, transform: `rotate(${-Number(seat.angle || 0)})`, style: `font-size:${Math.min(width, height) * .5}px`}, seat.label));
            group.append(node('title', {}, `${seat.row} / ${seat.label} \u00b7 ${seat.type}`));
            svg.append(group); renderedItems.set(seat.key, group);
        });
        shapeHandles();
        if (editable() && selection.size === 1) {
            const item = objects().find(item => selection.has(item.key));
            if (item) {
                const size = Number(item.width || item.size || 16) / 2, height = Number(item.height || item.size || 16) / 2;
                const handle = node('g', {transform: transform(item)});
                handle.append(node('rect', {x: size - 4, y: height - 4, width: 8, height: 8,
                    'data-resize': item.key, class: 'seatplan-handle'}));
                svg.append(handle);
            }
        }
        get('canvas').replaceChildren(svg);
        selectionFrame();
        if (focusedSeat) svg.querySelector(`[data-key="${focusedSeat}"]`)?.focus({preventScroll: true});
        const physical = seats.filter(seat => seat.counts_capacity !== false).length;
        const disabled = seats.filter(seat => seat.counts_capacity !== false && seat.disabled).length;
        get('counts').textContent = `${text('physical')}: ${physical} / ${areaDefinition()?.capacity || 0} \u00b7 `
            + `${text('disabled')}: ${disabled} \u00b7 ${text('usable')}: ${physical - disabled} \u00b7 ${text('auxiliary')}: ${seats.length - physical}`;
        showErrors(errors);
        controls();
        selectedDetails();
    }

    function selectedDetails() {
        changedSeatFields.clear();
        const seat = seats.find(item => selection.has(item.key));
        get('selected').textContent = seat ? `${seat.row} / ${seat.label} (${selection.size})` : (get('help').getAttribute('aria-pressed') === 'true' ? text('select_seat') : text('no_selection'));
        const object = drawing.objects.find(item => selection.has(item.key));
        if (object) {
            get('selected').textContent = `${object.label} (${selection.size})`;
            ['label', 'x', 'y', 'width', 'height', 'angle'].forEach(field => { get('object-' + field).value = object[field] || 0; });
        }
        const first = seat || object;
        if (first) {
            ['x', 'y', 'angle'].forEach(field => { get('edit-' + field).value = first[field] || 0; });
            get('edit-fill').value = first.fill || '#dcebf6'; get('edit-stroke').value = first.stroke || '#315e7c';
        }
        get('edit-row').disabled = !seat || selection.size !== 1;
        get('edit-restricted').disabled = !seat || !editable();
        get('edit-label').disabled = !seat || selection.size !== 1;
        if (!seat) return;
        get('edit-zone').value = seat.zone || '';
        get('edit-row').value = seat.row;
        get('edit-label').value = seat.label;
        get('edit-type').value = seat.type;
        get('edit-width').value = seat.width || seat.size || 16;
        get('edit-height').value = seat.height || seat.size || 16;
        document.querySelectorAll('[name="seatplan-symbol"]').forEach(input => { input.checked = input.value === (seat.symbol || 'none'); });
        get('edit-disabled').checked = seat.disabled;
        const restricted = get('edit-restricted');
        restricted.checked = !!seat.restricted_view;
        restricted.indeterminate = seats.some(item => selection.has(item.key) && !!item.restricted_view !== restricted.checked);
        get('edit-counts').checked = seat.counts_capacity !== false;
    }

    /** Convert a one-based number to spreadsheet-style row/seat letters. */
    function letters(number) {
        let value = '';
        while (number > 0) { number--; value = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'[number % 26] + value; number = Math.floor(number / 26); }
        return value;
    }
    function rowName(first, offset) {
        if (/^\d+$/.test(first) && Number.isSafeInteger(Number(first) + offset)) return String(Number(first) + offset);
        if (/^[A-Za-z]+$/.test(first)) {
            const start = first.toUpperCase().split('').reduce((value, char) => value * 26 + char.charCodeAt(0) - 64, 0);
            if (Number.isSafeInteger(start + offset)) return letters(start + offset);
        }
        return offset ? `${first.slice(0, 22)}-${offset + 1}` : first;
    }

    /**
     * Calculate the exact pending block for both preview and insertion.
     * Anchor the rotated/curved block near the canvas origin with an eight-unit margin.
     * No IDs, capacity or saved drawing are changed until Add block is pressed.
     * @return {Array|null} Seat geometry without identities, or null for invalid settings.
     */
    function generatedBlock() {
        const value = id => Number(get(id).value);
        const rows = value('rows'), columns = value('columns'), spacing = value('spacing'), start = value('start');
        if (!Number.isInteger(rows) || !Number.isInteger(columns) || rows < 1 || columns < 1
            || rows * columns + seats.length > 20000 || !Number.isSafeInteger(start) || start < 1
            || !Number.isFinite(value('row-spacing')) || value('row-spacing') < 16 || value('row-spacing') > 20000
            || !Number.isFinite(spacing) || spacing < 16 || spacing > 20000) return null;
        const mode = get('numbering').value;
        const step = mode.startsWith('odd') || mode.startsWith('even') ? 2 : 1;
        const aisle = mode === 'centre_aisle';
        if (((mode.startsWith('odd') || aisle) && start % 2 !== 1) || (mode.startsWith('even') && start % 2 !== 0)) return null;
        const descending = mode.includes('descending');
        const last = start + (columns - 1) * step * (descending ? -1 : 1);
        if (!Number.isSafeInteger(last) || last < 1) return null;
        const rotation = value('rotation'), angle = rotation * Math.PI / 180;
        const curve = value('curve');
        if (![rotation, curve].every(Number.isFinite) || Math.abs(rotation) > 360
            || Math.abs(curve) > 20000) return null;
        const result = [];
        const leftSeats = Math.ceil(columns / 2);
        const span = columns - 1 + Number(aisle && columns > 1);
        for (let r = 0; r < rows; r++) for (let c = 0; c < columns; c++) {
            const position = c + Number(aisle && c >= leftSeats);
            const dx = position * spacing;
            const dy = r * Number(get('row-spacing').value) + (span ? curve * Math.pow((position / span - 0.5) * 2, 2) : 0);
            let number = start + c * step * (descending ? -1 : 1);
            if (aisle) number = c < leftSeats ? start + 2 * (leftSeats - 1 - c) : start + 1 + 2 * (c - leftSeats);
            result.push({row: rowName(get('first-row').value.trim() || 'A', r),
                label: mode.startsWith('letters') ? letters(number) : String(number), type: 'standard', size: 16,
                x: Math.round((dx * Math.cos(angle) - dy * Math.sin(angle)) * 100) / 100,
                y: Math.round((dx * Math.sin(angle) + dy * Math.cos(angle)) * 100) / 100,
                disabled: false, counts_capacity: true});
        }
        // Use the whole block's bounds: rotation or curvature may make its first seat
        // a different corner. Keep every seat footprint inside the top and left edges.
        const bounds = groupBounds(result);
        result.forEach(seat => {
            seat.x = Math.round((seat.x - bounds.x[0] + 8) * 100) / 100;
            seat.y = Math.round((seat.y - bounds.y[0] + 8) * 100) / 100;
        });
        return result;
    }

    let previewSignature = '';
    const generationFields = ['rows', 'columns', 'start', 'spacing', 'row-spacing', 'rotation', 'curve', 'first-row', 'numbering'];

    /** Draw every pending seat in a bounded thumbnail without creating SVG/DOM per seat. */
    function renderBlockPreview() {
        const added = Number(get('rows').value) * Number(get('columns').value);
        const warnings = editable() ? capacityWarnings(added) : [];
        const signature = JSON.stringify([area, seats.length, warnings, ...generationFields.map(id => get(id).value)]);
        if (signature === previewSignature) return;
        previewSignature = signature;
        const pending = generatedBlock(), surface = get('preview'), ctx = surface.getContext('2d');
        ctx.clearRect(0, 0, surface.width, surface.height);
        get('preview-info').textContent = pending ? [text('preview_count').replace('%d', String(pending.length)), ...warnings].join(' ') : text('invalid');
        get('preview-info').classList.toggle('text-danger', !pending || warnings.length > 0);
        surface.dataset.count = String(pending?.length || 0);
        if (!pending) return;
        const bounds = groupBounds(pending), padding = 32;
        const scale = Math.min((surface.width - 2 * padding) / (bounds.x[2] - bounds.x[0]),
            (surface.height - 2 * padding) / (bounds.y[2] - bounds.y[0]));
        const ox = (surface.width - (bounds.x[2] - bounds.x[0]) * scale) / 2 - bounds.x[0] * scale;
        const oy = (surface.height - (bounds.y[2] - bounds.y[0]) * scale) / 2 - bounds.y[0] * scale;
        ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
        pending.forEach(seat => {
            const x = seat.x * scale + ox, y = seat.y * scale + oy, size = seat.size * scale;
            ctx.fillStyle = '#dcebf6'; ctx.strokeStyle = '#315e7c';
            ctx.fillRect(x - size / 2, y - size / 2, size, size);
            ctx.strokeRect(x - size / 2, y - size / 2, size, size);
            if (size >= 12) {
                ctx.fillStyle = '#10253b'; ctx.font = `${Math.min(16, size * .45)}px sans-serif`;
                ctx.fillText(seat.label, x, y, size - 2);
            }
        });
    }
    let previewTimer;
    generationFields.forEach(id => get(id).addEventListener('input', () => {
        clearTimeout(previewTimer); previewTimer = setTimeout(renderBlockPreview, 100);
    }));

    get('generate').addEventListener('click', () => {
        if (!editable() || showingOverview) return;
        const pending = generatedBlock();
        if (!pending) { message(text('invalid'), true); return; }
        const warnings = capacityWarnings(pending.length);
        if (warnings.length) { message(warnings.join(' '), true); return; }
        remember(); selection.clear(); editingShape = false; drawingOutline = false;
        viewport = null; // Keep the newly inserted block visible even after zooming elsewhere.
        pending.forEach(item => {
            const seat = {...item, key: uuid()};
            seats.push(seat); selection.add(seat.key);
        });
        render();
    });

    /** Generate individually bookable seats around a non-capacity table, with a unique row label. */
    get('generate-table').addEventListener('click', () => {
        if (!editable() || showingOverview) return;
        const count = Number(get('table-places').value), width = Number(get('table-width').value);
        const shape = get('table-shape').value;
        const height = shape === 'rectangle' ? Number(get('table-height').value) : width;
        if (!Number.isInteger(count) || count < 1 || count > 100 || seats.length + count > 20000
            || drawing.objects.length >= 100 || ![width, height].every(v => Number.isFinite(v) && v >= 40 && v <= 1000)
            || width + 80 > canvas.width || height + 80 > canvas.height) { message(text('invalid'), true); return; }
        const warnings = capacityWarnings(count);
        if (warnings.length) { message(warnings.join(' '), true); return; }
        const used = new Set([...seats.map(seat => seat.row.toLowerCase()), ...drawing.objects.map(item => item.label.toLowerCase())]);
        let number = 1; while (used.has('t' + number)) number++;
        const row = 'T' + number, cx = width / 2 + 40, cy = height / 2 + 40;
        const pending = [];
        for (let index = 0; index < count; index++) {
            let x, y, angle;
            if (shape === 'round') {
                const radians = -Math.PI / 2 + index * 2 * Math.PI / count;
                x = cx + (width / 2 + 22) * Math.cos(radians);
                y = cy + (height / 2 + 22) * Math.sin(radians);
                angle = radians * 180 / Math.PI - 90;
            } else {
                const w = width + 44, h = height + 44;
                let distance = (index + .5) * 2 * (w + h) / count;
                if (distance < w) { x = cx - w / 2 + distance; y = cy - h / 2; angle = 180; }
                else if ((distance -= w) < h) { x = cx + w / 2; y = cy - h / 2 + distance; angle = -90; }
                else if ((distance -= h) < w) { x = cx + w / 2 - distance; y = cy + h / 2; angle = 0; }
                else { distance -= w; x = cx - w / 2; y = cy + h / 2 - distance; angle = 90; }
            }
            pending.push({key: uuid(), row, label: String(index + 1), type: 'standard',
                x: Math.round(x * 100) / 100, y: Math.round(y * 100) / 100, angle,
                size: 16, width: 16, height: 16, symbol: 'chair', disabled: false, counts_capacity: true});
        }
        // Too many chairs around a small table must not create an unusable block.
        if (pending.some((seat, i) => pending.slice(i + 1).some(other => overlaps(seat, other)))) {
            message(text('error_overlap'), true); return;
        }
        remember(); selection.clear(); editingShape = false; drawingOutline = false; viewport = null;
        const table = {key: uuid(), kind: shape === 'round' ? 'ellipse' : 'rectangle', label: row,
            x: cx, y: cy, width, height, angle: 0, fill: '#f2e8d8', stroke: '#9e835d'};
        drawing.objects.push(table); selection.add(table.key);
        pending.forEach(seat => { seats.push(seat); selection.add(seat.key); });
        render();
    });

    get('edit').closest('details').addEventListener('change', event => {
        changedSeatFields.add(event.target.id || event.target.name);
    });
    get('edit').addEventListener('click', () => {
        if (!editable() || !selection.size) return;
        // A bulk edit must preserve the individual properties of the other seats.
        const applyField = field => selection.size === 1 || changedSeatFields.has('seatplan-edit-' + field);
        const width = Number(get('edit-width').value), height = Number(get('edit-height').value), angle = Number(get('edit-angle').value);
        if (![width, height].every(value => Number.isFinite(value) && value >= 8 && value <= 64) || !Number.isFinite(angle) || Math.abs(angle) > 360
            || !['x', 'y'].every(key => Number.isFinite(Number(get('edit-' + key).value)))) {
            message(text('invalid'), true); return;
        }
        remember();
        seats.forEach(seat => {
            if (!selection.has(seat.key)) return;
            if (selection.size === 1) { seat.row = get('edit-row').value.trim(); seat.label = get('edit-label').value.trim(); }
            if (applyField('zone')) seat.zone = get('edit-zone').value.trim();
            if (applyField('type')) seat.type = get('edit-type').value;
            if (applyField('width') || applyField('height')) {
                if (applyField('width')) seat.width = width;
                if (applyField('height')) seat.height = height;
                seat.size = Math.max(seat.width || seat.size || 16, seat.height || seat.size || 16);
            }
            if (selection.size === 1 || changedSeatFields.has('seatplan-symbol')) {
                seat.symbol = document.querySelector('[name="seatplan-symbol"]:checked')?.value || 'none';
            }
            if (applyField('angle')) seat.angle = angle;
            if (selection.size === 1) { seat.x = Number(get('edit-x').value); seat.y = Number(get('edit-y').value); }
            if (applyField('disabled')) seat.disabled = get('edit-disabled').checked;
            if (applyField('restricted')) seat.restricted_view = get('edit-restricted').checked;
            if (applyField('counts') || applyField('type')) {
                seat.counts_capacity = seat.type === 'stroller' ? get('edit-counts').checked : true;
            }
        });
        render();
    });
    get('delete').addEventListener('click', () => {
        if (!editable() || !selection.size) return;
        remember(); seats = seats.filter(seat => !selection.has(seat.key)); drawing.objects = drawing.objects.filter(item => !selection.has(item.key)); selection.clear(); render();
    });
    get('undo').addEventListener('click', () => {
        if (!editable() || !history.length) return;
        pushHistory(future, snapshot()); restore(history.pop());
    });
    get('redo').addEventListener('click', () => {
        if (!editable() || !future.length) return;
        pushHistory(history, snapshot()); restore(future.pop());
    });
    get('help').addEventListener('click', () => {
        const visible = get('help').getAttribute('aria-pressed') !== 'true';
        get('help').setAttribute('aria-pressed', String(visible));
        document.querySelectorAll('.jem-seatplan-editor .seatplan-help').forEach(element => { element.hidden = !visible; });
        selectedDetails();
    });

    get('copy').addEventListener('click', () => {
        if (!editable() || !selection.size || showingOverview) return;
        const selected = seats.filter(seat => selection.has(seat.key));
        if (seats.length + selected.length > 20000) { message(text('error_limit'), true); return; }
        remember(); selection.clear();
        const usedRows = new Set(seats.map(seat => seat.row.toLowerCase()));
        const copiedRows = new Map();
        selected.forEach(source => {
            const seat = {...source, key: uuid(), x: source.x + 28, y: source.y + 28};
            if (!copiedRows.has(source.row)) {
                let offset = 1, candidate;
                do { candidate = rowName(source.row, offset++); } while (usedRows.has(candidate.toLowerCase()));
                copiedRows.set(source.row, candidate);
                usedRows.add(candidate.toLowerCase());
            }
            seat.row = copiedRows.get(source.row);
            seats.push(seat); selection.add(seat.key);
        });
        render();
    });
    get('overview').addEventListener('click', () => { showingOverview = true; editingShape = false; drawingOutline = false; selection.clear(); get('outline-finish').hidden = true; render(); });
    get('sector').addEventListener('click', () => { showingOverview = false; drawingOutline = false; editingShape = false; get('outline-finish').hidden = true; render(); });
    get('background').addEventListener('click', () => {
        const button = get('background');
        button.setAttribute('aria-pressed', String(button.getAttribute('aria-pressed') !== 'true'));
        render();
    });
    get('row-guides').addEventListener('change', render);
    get('transparency').addEventListener('input', () => {
        const value = Number(get('transparency').value);
        get('transparency-value').value = `${value}%`;
        // A viewing aid only; do not redraw thousands of seats or modify the plan.
        svg?.querySelector('image')?.setAttribute('opacity', String((100 - value) / 100));
    });
    get('resize').addEventListener('click', () => {
        if (!editable()) return;
        const width = Number(get('width').value), height = Number(get('height').value);
        if (![width, height].every(value => Number.isFinite(value) && value >= 100 && value <= 20000)) { message(text('error_canvas'), true); return; }
        remember(); canvas = {width, height}; viewport = null; render();
    });
    get('outline').addEventListener('click', () => {
        if (!editable()) return;
        remember(); drawingOutline = true; editingShape = false; selection.clear(); activePath().length = 0;
        get('outline-finish').hidden = false; message(text('polygon_help')); render();
    });
    get('outline-finish').addEventListener('click', () => {
        if (activePath().length < 3) { message(text('polygon_help'), true); return; }
        drawingOutline = false; editingShape = true; get('outline-finish').hidden = true; message(''); render();
    });
    get('shape-edit').addEventListener('click', () => {
        if (!editable()) return;
        if (!activePath().length) { remember(); initialisePath(); }
        editingShape = !editingShape; drawingOutline = false; selection.clear(); selectedVertex = 0; render();
    });
    get('shape-curve').addEventListener('click', () => {
        if (!editable() || selectedVertex < 0) return;
        remember(); const points = activePath(), point = points[selectedVertex], next = points[(selectedVertex + 1) % points.length];
        if (Number.isFinite(point.cx)) { delete point.cx; delete point.cy; }
        else { point.cx = (point.x + next.x) / 2; point.cy = (point.y + next.y) / 2; }
        render();
    });
    get('shape-insert').addEventListener('click', () => {
        const points = activePath();
        if (!editable() || selectedVertex < 0 || points.length >= 100) return;
        remember(); const p = points[selectedVertex], q = points[(selectedVertex + 1) % points.length];
        let middle = {x: (p.x + q.x) / 2, y: (p.y + q.y) / 2};
        if (Number.isFinite(p.cx)) {
            const a = {x: (p.x + p.cx) / 2, y: (p.y + p.cy) / 2}, b = {x: (q.x + p.cx) / 2, y: (q.y + p.cy) / 2};
            middle = {x: (a.x + b.x) / 2, y: (a.y + b.y) / 2, cx: b.x, cy: b.y}; p.cx = a.x; p.cy = a.y;
        }
        points.splice(selectedVertex + 1, 0, middle); selectedVertex++; render();
    });
    get('shape-delete').addEventListener('click', () => {
        const points = activePath();
        if (!editable() || selectedVertex < 0 || points.length <= 3) return;
        remember(); points.splice(selectedVertex, 1); selectedVertex = Math.min(selectedVertex, points.length - 1); render();
    });
    /** Refresh policy fields after area loading or undo/redo without changing physical seat identities. */
    function syncAssignment() {
        get('assignment-mode').value = drawing.assignment?.mode || 'front_left';
        get('assignment-rows').value = drawing.assignment?.rows || 'straight';
        get('assignment-front').value = drawing.assignment?.front || 0;
        get('assignment-x').value = drawing.assignment?.centre?.[0] ?? '';
        get('assignment-y').value = drawing.assignment?.centre?.[1] ?? '';
    }
    ['assignment-mode', 'assignment-rows', 'assignment-front', 'assignment-x', 'assignment-y'].forEach(id => get(id).addEventListener('change', () => {
        if (!editable() || !['assignment-front', 'assignment-x', 'assignment-y'].every(id => get(id).reportValidity())) return;
        const x = get('assignment-x').value, y = get('assignment-y').value;
        if ((x === '') !== (y === '') || (get('assignment-rows').value === 'concentric' && x === '')) {
            message(text('invalid'), true); return;
        }
        remember();
        drawing.assignment = {mode: get('assignment-mode').value, rows: get('assignment-rows').value, front: Number(get('assignment-front').value),
            centre: get('assignment-x').value !== '' && get('assignment-y').value !== ''
                ? [Number(get('assignment-x').value), Number(get('assignment-y').value)] : null};
        dirty = true; render();
    }));
    get('assignment-selected').addEventListener('click', () => {
        const selected = seats.filter(seat => selection.has(seat.key));
        if (!editable() || !selected.length) return;
        get('assignment-x').value = selected.reduce((sum, seat) => sum + seat.x, 0) / selected.length;
        get('assignment-y').value = selected.reduce((sum, seat) => sum + seat.y, 0) / selected.length;
        get('assignment-x').dispatchEvent(new Event('change'));
    });
    ['floor', 'floor-label'].forEach(id => get(id).addEventListener('change', () => {
        if (!editable()) return;
        const floor = Number(get('floor').value);
        if (!Number.isInteger(floor) || floor < -99 || floor > 999) { message(text('invalid'), true); return; }
        remember(); drawing.floor = floor; drawing.floor_label = get('floor-label').value.trim(); fillFloors(); render();
    }));
    get('floor-view').addEventListener('change', () => { showingOverview = true; editingShape = false; drawingOutline = false; render(); });
    get('colour').addEventListener('click', () => {
        if (!editable() || !selection.size) return;
        remember(); objects().filter(item => selection.has(item.key)).forEach(item => {
            item.fill = get('edit-fill').value; item.stroke = get('edit-stroke').value;
        }); render();
    });
    ['label', 'stage', 'screen', 'rectangle', 'ellipse', 'line', 'stairs'].forEach(kind => get('add-' + kind).addEventListener('click', () => {
        if (!editable() || drawing.objects.length >= 100) return;
        remember(); const object = {key: uuid(), kind, label: get('object-label').value.trim() || text(kind),
            fill: get('edit-fill').value, stroke: get('edit-stroke').value};
        ['x', 'y', 'width', 'height', 'angle'].forEach(field => { object[field] = Number(get('object-' + field).value); });
        drawing.objects.push(object); selection = new Set([object.key]); showingOverview = false; render();
    }));
    get('edit-object').addEventListener('click', () => {
        if (!editable()) return;
        remember(); drawing.objects.filter(item => selection.has(item.key)).forEach(item => {
            item.label = get('object-label').value.trim();
            ['x', 'y', 'width', 'height', 'angle'].forEach(field => { item[field] = Number(get('object-' + field).value); });
        }); render();
    });
    get('background-edit').addEventListener('click', event => {
        if (dirty && !window.confirm(text('unsaved'))) event.preventDefault();
    });
    function fit() {
        if (!seats.length || showingOverview) return;
        const minX = Math.min(...seats.map(seat => seat.x - extent(seat, 'x'))) - 20;
        const minY = Math.min(...seats.map(seat => seat.y - extent(seat, 'y'))) - 20;
        const maxX = Math.max(...seats.map(seat => seat.x + extent(seat, 'x'))) + 20;
        const maxY = Math.max(...seats.map(seat => seat.y + extent(seat, 'y'))) + 20;
        const width = Math.max(150, maxX - minX), height = Math.max(100, maxY - minY);
        viewport = [minX, minY, width, height]; render();
    }
    function zoom(factor) {
        if (showingOverview) return;
        const previous = viewport || [0, 0, canvas.width, canvas.height];
        const width = Math.max(100, Math.min(40000, previous[2] * factor));
        const height = Math.max(100, Math.min(40000, previous[3] * factor));
        viewport = [previous[0] + (previous[2] - width) / 2, previous[1] + (previous[3] - height) / 2, width, height]; render();
    }
    get('fit').addEventListener('click', fit);
    get('zoom-in').addEventListener('click', () => zoom(0.75));
    get('zoom-out').addEventListener('click', () => zoom(1.33));
    get('full').addEventListener('click', () => { viewport = null; render(); });

    function point(event) {
        const position = new DOMPoint(event.clientX, event.clientY).matrixTransform(svg.getScreenCTM().inverse());
        return {x: position.x, y: position.y};
    }
    /** Select an interval in the area's natural row/seat order, never database ID order. */
    function selectSeat(key, event) {
        editingShape = false; selectedVertex = -1;
        const additive = event.ctrlKey || event.metaKey;
        if (event.shiftKey && anchor) {
            const ordered = [...seats].sort((a, b) => natural.compare(a.row, b.row) || natural.compare(a.label, b.label));
            const first = ordered.findIndex(seat => seat.key === anchor), last = ordered.findIndex(seat => seat.key === key);
            if (first >= 0 && last >= 0) {
                if (!additive) selection.clear();
                ordered.slice(Math.min(first, last), Math.max(first, last) + 1).forEach(seat => selection.add(seat.key));
                return;
            }
        }
        if (additive) {
            if (selection.has(key)) selection.delete(key); else selection.add(key);
        } else if (!selection.has(key)) selection = new Set([key]);
        anchor = key;
    }

    /** Move or distribute selected centres, retaining identities and reservation metadata. */
    function arrange(axis, distribute) {
        if (!editable() || showingOverview || selection.size < 2) return;
        const selected = objects().filter(seat => selection.has(seat.key)).sort((a, b) => a[axis] - b[axis]);
        remember();
        const first = selected[0][axis], last = selected[selected.length - 1][axis];
        selected.forEach((seat, index) => { seat[axis] = Math.round((distribute
            ? first + (last - first) * index / (selected.length - 1)
            : (first + last) / 2) * 100) / 100; });
        render();
    }
    get('align-horizontal').addEventListener('click', () => arrange('y', false));
    get('align-vertical').addEventListener('click', () => arrange('x', false));
    get('distribute-horizontal').addEventListener('click', () => arrange('x', true));
    get('distribute-vertical').addEventListener('click', () => arrange('y', true));

    /** Centres and outside edges of the moving group, measured in canvas coordinates. */
    function groupBounds(items) {
        const left = Math.min(...items.map(seat => seat.x - extent(seat, 'x')));
        const right = Math.max(...items.map(seat => seat.x + extent(seat, 'x')));
        const top = Math.min(...items.map(seat => seat.y - extent(seat, 'y')));
        const bottom = Math.max(...items.map(seat => seat.y + extent(seat, 'y')));
        return {x: [left, (left + right) / 2, right], y: [top, (top + bottom) / 2, bottom]};
    }

    /**
     * Draw a dashed box around a multiple seat selection and a proportional resize handle.
     * The box is an editor aid; it does not create a stored group or alter seat identities.
     * @return {void}
     */
    function selectionFrame() {
        svg.querySelector('[data-selection-frame]')?.remove();
        if (showingOverview || editingShape || drawingOutline || selection.size < 2) return;
        const items = seats.filter(seat => selection.has(seat.key));
        if (items.length !== selection.size) return;
        const bounds = groupBounds(items), matrix = svg.getScreenCTM();
        const scale = Math.abs(matrix?.a || get('canvas').clientWidth / (viewport?.[2] || canvas.width)) || 1;
        const frame = node('g', {'data-selection-frame': ''});
        frame.append(node('rect', {x: bounds.x[0], y: bounds.y[0], width: bounds.x[2] - bounds.x[0],
            height: bounds.y[2] - bounds.y[0], class: 'seatplan-group-border'}));
        if (editable()) {
            const size = 10 / scale;
            const handle = node('rect', {x: bounds.x[2] - size / 2, y: bounds.y[2] - size / 2,
                width: size, height: size, 'data-group-resize': '', class: 'seatplan-handle seatplan-group-handle'});
            handle.append(node('title', {}, text('resize_group'))); frame.append(handle);
        }
        svg.append(frame);
    }

    /**
     * Resize the selected seats uniformly about the fixed top-left corner.
     * Clamp the whole block to allowed seat sizes and canvas boundaries, preserving
     * angles, spacing ratios, row/seat labels and stable keys. One gesture is one Undo.
     * @param {{x:number,y:number}} current Pointer position in canvas units.
     * @return {void}
     */
    function resizeSelection(current) {
        const {bounds, originals, start} = dragging;
        const width = bounds.x[2] - bounds.x[0], height = bounds.y[2] - bounds.y[0];
        const dx = width + current.x - start.x, dy = height + current.y - start.y;
        let factor = (dx * width + dy * height) / (width * width + height * height);
        let minimum = 0, maximum = Math.min((canvas.width - bounds.x[0]) / width, (canvas.height - bounds.y[0]) / height);
        originals.forEach(item => { minimum = Math.max(minimum, 8 / item.width, 8 / item.height); maximum = Math.min(maximum, 64 / item.width, 64 / item.height); });
        if (bounds.x[0] < 0 || bounds.y[0] < 0 || maximum < minimum) return;
        factor = Math.max(minimum, Math.min(maximum, factor));
        if (!Number.isFinite(factor) || (!dragging.changed && Math.abs(factor - 1) < .000001)) return;
        if (!dragging.changed) { remember(); dragging.changed = true; }
        seats.forEach(item => {
            const original = originals.get(item.key);
            if (!original) return;
            item.x = bounds.x[0] + (original.x - bounds.x[0]) * factor;
            item.y = bounds.y[0] + (original.y - bounds.y[0]) * factor;
            item.width = original.width * factor; item.height = original.height * factor;
            item.size = Math.max(item.width, item.height);
        });
        render();
    }

    /** Show alignment hints within four screen pixels; hints do not silently move seats. */
    function drawGuides() {
        svg.querySelector('[data-guides]')?.remove();
        if (!get('guides').checked) return;
        const selected = objects().filter(seat => selection.has(seat.key));
        if (!selected.length) return;
        const bounds = groupBounds(selected), tolerance = 4 / svg.getScreenCTM().a;
        const guides = node('g', {'data-guides': '', 'pointer-events': 'none'});
        for (const axis of ['x', 'y']) {
            let match = null, distance = tolerance;
            for (const seat of objects()) {
                if (selection.has(seat.key)) continue;
                for (const target of [seat[axis] - extent(seat, axis), seat[axis], seat[axis] + extent(seat, axis)]) {
                    for (const value of bounds[axis]) {
                        const gap = Math.abs(value - target);
                        if (gap <= distance) { match = target; distance = gap; }
                    }
                }
            }
            if (match !== null) guides.append(node('line', axis === 'x'
                ? {x1: match, x2: match, y1: 0, y2: canvas.height, class: 'seatplan-guide'}
                : {x1: 0, x2: canvas.width, y1: match, y2: match, class: 'seatplan-guide'}));
        }
        svg.append(guides);
    }

    /**
     * Show horizontal/vertical hints against other vertices in the active outline.
     * The four-screen-pixel tolerance stays constant at any zoom level. Curve control
     * points may align with any vertex; a moving vertex never aligns with itself.
     * @param {number} index Moving vertex or outgoing curve index.
     * @param {boolean} control Whether the curve control point is being moved.
     */
    function drawVertexGuides(index, control) {
        svg.querySelector('[data-guides]')?.remove();
        if (!get('guides').checked) return;
        const points = activePath(), point = points[index], matrix = svg.getScreenCTM();
        if (!point || !matrix) return;
        const width = showingOverview ? 1000 : canvas.width, height = showingOverview ? 700 : canvas.height;
        const guides = node('g', {'data-guides': '', 'pointer-events': 'none'});
        for (const axis of ['x', 'y']) {
            const scale = Math.abs(axis === 'x' ? matrix.a : matrix.d);
            if (!scale) continue;
            const value = point[control ? 'c' + axis : axis];
            let match = null, distance = 4 / scale;
            points.forEach((other, otherIndex) => {
                if (!control && otherIndex === index) return;
                const gap = Math.abs(value - other[axis]);
                if (gap <= distance) { match = other[axis]; distance = gap; }
            });
            if (match !== null) guides.append(node('line', axis === 'x'
                ? {x1: match, x2: match, y1: 0, y2: height, class: 'seatplan-guide'}
                : {x1: 0, x2: width, y1: match, y2: match, class: 'seatplan-guide'}));
        }
        svg.append(guides);
    }

    get('canvas').addEventListener('pointerdown', event => {
        if (![0, 2].includes(event.button)) return;
        get('canvas').focus({preventScroll: true});
        if (drawingOutline && editable() && event.button === 0) {
            const position = point(event), width = showingOverview ? 1000 : canvas.width, height = showingOverview ? 700 : canvas.height;
            if (position.x < 0 || position.y < 0 || position.x > width || position.y > height) return;
            if (activePath().length < 100) activePath().push({x: Math.round(position.x * 100) / 100, y: Math.round(position.y * 100) / 100});
            dirty = true; render(); return;
        }
        const vertex = event.target.closest('[data-vertex], [data-control]');
        if (vertex && editable() && event.button === 0) {
            event.preventDefault(); selectedVertex = Number(vertex.dataset.vertex ?? vertex.dataset.control);
            dragging = {vertex: selectedVertex, control: vertex.hasAttribute('data-control'), changed: false};
            get('canvas').setPointerCapture(event.pointerId); controls(); return;
        }
        if (event.target.closest('[data-group-resize]') && editable() && event.button === 0) {
            const items = seats.filter(seat => selection.has(seat.key));
            if (items.length < 2 || items.length !== selection.size) return;
            event.preventDefault();
            dragging = {groupResize: true, bounds: groupBounds(items), start: point(event), changed: false,
                originals: new Map(items.map(item => [item.key, {...item, width: Number(item.width || item.size || 16), height: Number(item.height || item.size || 16)}]))};
            get('canvas').setPointerCapture(event.pointerId); return;
        }
        const resize = event.target.closest('[data-resize]')?.dataset.resize;
        if (resize && editable() && event.button === 0) {
            event.preventDefault(); dragging = {resize, changed: false}; get('canvas').setPointerCapture(event.pointerId); return;
        }
        const targetArea = event.target.closest('[data-area]')?.dataset.area;
        if (showingOverview || (targetArea && !editingShape)) {
            if (targetArea && event.button === 0 && !busy) {
                if (targetArea !== area && dirty && !window.confirm(text('unsaved'))) return;
                showingOverview = false;
                if (targetArea !== area) { area = targetArea; get('area').value = area; loadArea(); } else render();
            }
            return;
        }
        event.preventDefault();
        editingShape = false; selectedVertex = -1;
        const target = event.target.closest('[data-key]');
        if (!target) {
            if (event.button !== 0) return;
            const preserved = event.ctrlKey || event.metaKey || event.shiftKey ? new Set(selection) : new Set();
            selection = new Set(preserved);
            render();
            dragging = {marquee: true, start: point(event), preserved};
            get('canvas').setPointerCapture(event.pointerId);
            return;
        }
        if (event.button === 2 && !selection.has(target.dataset.key)) selection = new Set([target.dataset.key]);
        else if (event.button === 0) selectSeat(target.dataset.key, event);
        render();
        if (editable() && selection.has(target.dataset.key)) {
            const items = objects().filter(item => selection.has(item.key)), bounds = groupBounds(items);
            dragging = {start: point(event), positions: new Map(items.map(item => [item.key, [item.x, item.y, Number(item.angle || 0)]])),
                rotate: event.button === 2, center: {x: bounds.x[1], y: bounds.y[1]}, changed: false};
            get('canvas').setPointerCapture(event.pointerId);
        }
    });
    get('canvas').addEventListener('pointermove', event => {
        if (!dragging) return;
        const current = point(event);
        if (dragging.groupResize) { resizeSelection(current); return; }
        if (dragging.vertex !== undefined) {
            if (!dragging.changed) { remember(); dragging.changed = true; }
            const p = activePath()[dragging.vertex], width = showingOverview ? 1000 : canvas.width, height = showingOverview ? 700 : canvas.height;
            p[dragging.control ? 'cx' : 'x'] = Math.round(Math.max(0, Math.min(width, current.x)) * 100) / 100;
            p[dragging.control ? 'cy' : 'y'] = Math.round(Math.max(0, Math.min(height, current.y)) * 100) / 100;
            render(); drawVertexGuides(dragging.vertex, dragging.control); return;
        }
        if (dragging.resize) {
            if (!dragging.changed) { remember(); dragging.changed = true; }
            const item = objects().find(item => item.key === dragging.resize);
            const angle = -Number(item.angle || 0) * Math.PI / 180, dx = current.x - item.x, dy = current.y - item.y;
            const x = dx * Math.cos(angle) - dy * Math.sin(angle), y = dx * Math.sin(angle) + dy * Math.cos(angle);
            if (item.kind) { item.width = Math.max(8, Math.min(canvas.width, x * 2)); item.height = Math.max(8, Math.min(canvas.height, y * 2)); }
            else {
                item.width = Math.round(Math.max(8, Math.min(64, x * 2)) * 100) / 100;
                item.height = Math.round(Math.max(8, Math.min(64, y * 2)) * 100) / 100;
                item.size = Math.max(item.width, item.height);
            }
            render(); return;
        }
        const dx = current.x - dragging.start.x, dy = current.y - dragging.start.y;
        if (dragging.marquee) {
            const x = Math.min(current.x, dragging.start.x), y = Math.min(current.y, dragging.start.y);
            const right = Math.max(current.x, dragging.start.x), bottom = Math.max(current.y, dragging.start.y);
            selection = new Set(dragging.preserved);
            objects().forEach(seat => {
                if (seat.x - extent(seat, 'x') >= x && seat.y - extent(seat, 'y') >= y && seat.x + extent(seat, 'x') <= right && seat.y + extent(seat, 'y') <= bottom) selection.add(seat.key);
                renderedItems.get(seat.key)?.classList.toggle('is-selected', selection.has(seat.key));
            });
            svg.querySelector('[data-marquee]')?.remove();
            svg.append(node('rect', {x, y, width: right - x, height: bottom - y,
                'data-marquee': '', class: 'seatplan-marquee', 'pointer-events': 'none'}));
            return;
        }
        if (Math.abs(dx) + Math.abs(dy) < 1) return;
        if (!dragging.changed) { remember(); dragging.changed = true; }
        objects().forEach(seat => {
            const original = dragging.positions.get(seat.key);
            if (!original) return;
            if (dragging.rotate) {
                const center = dragging.center;
                const radians = Math.atan2(current.y - center.y, current.x - center.x) - Math.atan2(dragging.start.y - center.y, dragging.start.x - center.x);
                seat.x = Math.round((center.x + (original[0] - center.x) * Math.cos(radians) - (original[1] - center.y) * Math.sin(radians)) * 100) / 100;
                seat.y = Math.round((center.y + (original[0] - center.x) * Math.sin(radians) + (original[1] - center.y) * Math.cos(radians)) * 100) / 100;
                seat.angle = Math.round(((original[2] + radians * 180 / Math.PI) % 360) * 100) / 100;
            } else {
                seat.x = Math.round((original[0] + dx) * 100) / 100;
                seat.y = Math.round((original[1] + dy) * 100) / 100;
            }
            renderedItems.get(seat.key)?.setAttribute('transform', transform(seat));
        });
        selectionFrame(); drawGuides();
    });
    get('canvas').addEventListener('contextmenu', event => { if (editable()) event.preventDefault(); });
    ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(name => get('canvas').addEventListener(name, () => {
        if (dragging) { dragging = null; render(); }
    }));
    get('canvas').addEventListener('keydown', event => {
        if (event.target.closest('input, select, textarea, [contenteditable]')) return;
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'a' && !showingOverview) {
            event.preventDefault(); editingShape = false; drawingOutline = false; selectedVertex = -1;
            selection = new Set(objects().map(seat => seat.key)); render(); return;
        }
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'z') {
            event.preventDefault(); get(event.shiftKey ? 'redo' : 'undo').click(); return;
        }
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'y') {
            event.preventDefault(); get('redo').click(); return;
        }
        if (event.key === 'Delete' && editable() && !showingOverview) {
            event.preventDefault(); get('delete').click(); return;
        }
        if (event.key === 'Escape') { selection.clear(); render(); return; }
        const targetArea = event.target.closest('[data-area]')?.dataset.area;
        if (targetArea && ['Enter', ' '].includes(event.key) && !busy && !drawingOutline && !editingShape) {
            event.preventDefault();
            if (targetArea !== area && dirty && !window.confirm(text('unsaved'))) return;
            showingOverview = false;
            if (targetArea !== area) { area = targetArea; get('area').value = area; loadArea(); } else render();
            return;
        }
        const key = event.target.closest('[data-key]')?.dataset.key;
        if (key && ['Enter', ' '].includes(event.key)) { event.preventDefault(); selectSeat(key, event); render(); return; }
        if (!editable() || !selection.size || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) return;
        event.preventDefault(); remember();
        const step = event.shiftKey ? 10 : 1;
        objects().filter(seat => selection.has(seat.key)).forEach(seat => {
            seat.x += event.key === 'ArrowLeft' ? -step : event.key === 'ArrowRight' ? step : 0;
            seat.y += event.key === 'ArrowUp' ? -step : event.key === 'ArrowDown' ? step : 0;
        });
        render();
    });

    get('area').addEventListener('change', async () => {
        if (dirty && !window.confirm(text('unsaved'))) { get('area').value = area; return; }
        area = get('area').value; await loadArea();
    });
    get('draft').addEventListener('click', async () => {
        busy = true; controls();
        try { overview = await api('draft'); fillAreas(); await loadArea(); }
        catch (error) { message(error.message, true); }
        finally { busy = false; controls(); }
    });
    get('save').addEventListener('click', async () => {
        if (!editable()) return;
        busy = true; controls();
        try {
            const result = await api('save', {plan_id: overview.plan.id, edit_version: overview.plan.edit_version,
                area_code: area, document: JSON.stringify({canvas, polygon, seats, drawing})});
            if (!result.saved) { showErrors(result.validation.errors); message(text('invalid'), true); return; }
            overview = result.overview; dirty = false; message(text('saved'));
        } catch (error) { message(error.message, true); }
        finally { busy = false; controls(); }
    });
    get('publish').addEventListener('click', async () => {
        if (!editable()) return;
        if (dirty) { message(text('unsaved'), true); return; }
        if (!window.confirm(text('publish_confirm'))) return;
        busy = true; controls();
        try {
            const result = await api('publish', {plan_id: overview.plan.id, edit_version: overview.plan.edit_version});
            if (!result.published) {
                showErrors(Object.entries(result.errors).flatMap(([code, errors]) => errors.map(error => ({
                    ...error, name: error.name || overview.areas.find(item => item.code === code)?.name || overview.layout.name
                }))));
                message(text('incomplete'), true);
                return;
            }
            overview = result.overview; message(text('published')); render();
        } catch (error) { message(error.message, true); }
        finally { busy = false; controls(); }
    });
    window.addEventListener('beforeunload', event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
    document.querySelectorAll('[data-symbol-preview]').forEach(preview => {
        if (!window.JemPlanShapes.seat(preview, preview.dataset.symbolPreview, 16, 16, 24, 24)) {
            preview.append(node('rect', {x: 4, y: 4, width: 24, height: 24, rx: 3, class: 'jem-seat-symbol'}));
        }
    });
    fillAreas(); controls(); loadArea();
})();
