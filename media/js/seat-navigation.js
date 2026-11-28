/** Graphical area/zone navigation. It never assigns seats or changes area prices/capacity. */
(() => {
    'use strict';
    const ns = 'http://www.w3.org/2000/svg';
    const palette = ['#89bdcd', '#cfb4df', '#e5c58d', '#b1cea0', '#c4cbed', '#e2b9af'];

    /** Create an SVG node with plain-text labels, never embedded markup. */
    function node(tag, attributes = {}, text = '') {
        const value = document.createElementNS(ns, tag);
        Object.entries(attributes).forEach(([key, item]) => value.setAttribute(key, String(item)));
        value.textContent = text;
        return value;
    }

    /** Convert a validated polygon/curve to a closed SVG path. */
    function path(points) {
        if (points.length < 3) return '';
        let value = `M ${points[0].x} ${points[0].y}`;
        points.forEach((point, index) => {
            const next = points[(index + 1) % points.length];
            value += Number.isFinite(point.cx) && Number.isFinite(point.cy)
                ? ` Q ${point.cx} ${point.cy} ${next.x} ${next.y}` : ` L ${next.x} ${next.y}`;
        });
        return value + ' Z';
    }

    /** Enclose the seat footprints of a zone without changing their saved coordinates. */
    function hull(seats) {
        const points = seats.flatMap(seat => {
            const angle = Number(seat.angle || 0) * Math.PI / 180;
            const w = Number(seat.width || seat.size) / 2 + 3;
            const h = Number(seat.height || seat.size) / 2 + 3;
            return [[-w, -h], [w, -h], [w, h], [-w, h]].map(([x, y]) => ({
                x: seat.x + x * Math.cos(angle) - y * Math.sin(angle),
                y: seat.y + x * Math.sin(angle) + y * Math.cos(angle),
            }));
        }).sort((a, b) => a.x - b.x || a.y - b.y);
        const cross = (o, a, b) => (a.x - o.x) * (b.y - o.y) - (a.y - o.y) * (b.x - o.x);
        const half = items => {
            const result = [];
            for (const point of items) {
                while (result.length > 1 && cross(result.at(-2), result.at(-1), point) <= 0) result.pop();
                result.push(point);
            }
            result.pop();
            return result;
        };
        return [...half(points), ...half([...points].reverse())];
    }

    /** Create a responsive map in the source coordinate system with a local-only backdrop. */
    function canvas(data, label) {
        const svg = node('svg', {viewBox: `0 0 ${data.width} ${data.height}`, role: 'group', 'aria-label': label});
        if (data.background) {
            const url = new URL(data.background, location.href);
            if (url.origin === location.origin) svg.append(node('image', {href: url.href,
                width: data.width, height: data.height, opacity: .35, 'pointer-events': 'none'}));
        }
        return svg;
    }

    /** Build a map target plus its accessible text button; both activate the same selection. */
    function choice(svg, list, item, attribute, action, index) {
        const colour = /^#[a-f\d]{6}$/i.test(item.colour || '') ? item.colour : palette[index % palette.length];
        const button = document.createElement('button');
        button.type = 'button'; button.className = 'jem-seat-map-choice';
        button.setAttribute(attribute, item.key); button.setAttribute('aria-pressed', 'false');
        button.style.setProperty('--map-colour', colour); button.textContent = item.label;
        button.addEventListener('click', action); list.append(button);
        if (item.path.length < 3) return;
        const group = node('g', {[attribute]: item.key, role: 'button', tabindex: 0,
            'aria-label': item.label, 'aria-pressed': 'false', class: 'jem-seat-map-target'});
        group.style.setProperty('--map-colour', colour);
        group.append(node('title', {}, item.label));
        group.append(node('path', {d: path(item.path), class: 'jem-seat-map-outline'}));
        // An ordinal remains readable in small/curved sectors and matches the full label below.
        // Polygon area centroid avoids bias from densely sampled corners and long curved boundaries.
        let crossSum = 0, centreX = 0, centreY = 0;
        item.path.forEach((point, i) => {
            const next = item.path[(i + 1) % item.path.length];
            const cross = point.x * next.y - next.x * point.y;
            crossSum += cross; centreX += (point.x + next.x) * cross; centreY += (point.y + next.y) * cross;
        });
        const x = Math.abs(crossSum) > .001 ? centreX / (3 * crossSum) : item.path.reduce((sum, p) => sum + p.x, 0) / item.path.length;
        const y = Math.abs(crossSum) > .001 ? centreY / (3 * crossSum) : item.path.reduce((sum, p) => sum + p.y, 0) / item.path.length;
        const extentX = Math.max(...item.path.map(p => p.x)) - Math.min(...item.path.map(p => p.x));
        const extentY = Math.max(...item.path.map(p => p.y)) - Math.min(...item.path.map(p => p.y));
        const radius = Math.min(Number(svg.viewBox.baseVal.width) * .02, Math.min(extentX, extentY) * .12);
        group.append(node('circle', {cx: x, cy: y, r: radius, class: 'jem-seat-map-marker'}));
        group.append(node('text', {x, y, 'font-size': radius * 1.15}, String(index + 1)));
        button.textContent = `${index + 1}. ${item.label}`;
        group.addEventListener('click', action);
        group.addEventListener('keydown', event => {
            if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); action(); }
        });
        svg.append(group);
    }

    window.JemSeatNavigation = class {
        /** @param {HTMLElement} root Seat picker. @param {Object} labels Localised visible text. */
        constructor(root, labels) {
            this.root = root; this.labels = labels;
            this.overviewRoot = root.querySelector('[data-seat-overview]');
            this.zonesRoot = root.querySelector('[data-seat-zones-map]');
            this.zonesPanel = root.querySelector('[data-seat-zones-panel]');
        }

        /** Draw each pinned layout/floor separately so overlapping floors cannot mask areas. */
        overview(maps, select) {
            this.overviewRoot.replaceChildren();
            for (const map of maps) {
                const title = document.createElement('p'); title.className = 'jem-seat-map-caption';
                title.textContent = map.label + (maps.length > 1 ? ` — ${map.floor_label || this.labels.floor + ' ' + map.floor}` : '');
                const svg = canvas(map, title.textContent);
                const list = document.createElement('div'); list.className = 'jem-seat-map-choices';
                map.areas.forEach((area, index) => choice(svg, list, area, 'data-seat-area-choice', () => select(area.key), index));
                svg.hidden = !map.areas.some(area => area.path.length >= 3);
                if (svg.hidden) svg.style.display = 'none';
                this.overviewRoot.append(title, svg, list);
            }
        }

        /** Show zone envelopes in the selected area's canvas, retaining stage and orientation. */
        zones(data, labels, select) {
            this.clearZones();
            if (labels.length < 2) return;
            this.zonesPanel.hidden = false;
            const option = [...this.root.querySelector('[data-seat-area]').options].find(item => item.value === data.area);
            this.root.querySelector('[data-seat-area-caption]').textContent = option?.textContent || '';
            const svg = canvas(data.canvas, this.labels.zone_map);
            if (data.canvas.outline?.length) svg.append(node('path', {d: path(data.canvas.outline), class: 'jem-seat-zone-boundary'}));
            for (const item of data.canvas.objects || []) {
                const group = node('g', {'pointer-events': 'none', transform: `translate(${item.x},${item.y}) rotate(${item.angle || 0})`});
                window.JemPlanShapes.decoration(group, item);
                group.append(node('text', {x: 0, y: 0, 'font-size': 22}, item.label)); svg.append(group);
            }
            const list = document.createElement('div'); list.className = 'jem-seat-map-choices';
            labels.forEach((label, index) => choice(svg, list, {
                key: String(index), label: label || this.labels.zone_unassigned,
                path: hull(data.seats.filter(seat => (seat.zone || '') === label)),
            }, 'data-seat-zone-choice', () => select(index), index));
            this.zonesRoot.append(svg, list);
        }

        /** Reuse the chosen zone's geometry/colour under its seats without changing availability colours.
         * @param {SVGElement} target Detailed seat canvas in the same coordinate system.
         * @param {string} index Zone ordinal. No polygon is drawn for an unconfigured zone.
         */
        drawZoneHighlight(target, index) {
            const group = [...this.zonesRoot.querySelectorAll('g[data-seat-zone-choice]')]
                .find(item => item.getAttribute('data-seat-zone-choice') === String(index));
            const outline = group?.querySelector('.jem-seat-map-outline');
            if (!outline) return;
            const highlight = outline.cloneNode(false);
            highlight.setAttribute('class', 'jem-seat-detail-zone');
            highlight.setAttribute('aria-hidden', 'true');
            highlight.style.setProperty('--map-colour', group.style.getPropertyValue('--map-colour'));
            target.append(highlight);
        }

        /** Hide stale zone geometry immediately when another area begins loading. */
        clearZones() { this.zonesPanel.hidden = true; this.zonesRoot.replaceChildren(); }

        /** Mark both graphical and text targets without discarding any reserved seat choices. */
        highlight(attribute, key) {
            this.root.querySelectorAll(`[${attribute}]`).forEach(item => item.setAttribute('aria-pressed', String(item.getAttribute(attribute) === String(key))));
        }

        /** @param {string} key Area key from the event snapshot. */
        highlightArea(key) { this.highlight('data-seat-area-choice', key); }

        /** @param {string} index Zone ordinal within the current area, not a capacity identifier. */
        highlightZone(index) { this.highlight('data-seat-zone-choice', index); }
    };
})();
