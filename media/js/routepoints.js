/** GPX distance markers and non-destructive elevation overlays. */
window.JemRoutePoints = (() => {
    'use strict';

    function kilometre(name) {
        const match = /^km\s*(\d{1,5})$/i.exec((name || '').trim());
        return match ? Number(match[1]) : null;
    }

    // Follow the track between samples. A transfer between segments adds no distance.
    function milestones(drawing, step, distance, remaining) {
        if (![1, 5, 10].includes(step)) return null;
        const existing = new Set(drawing.waypoints.map(p => kilometre(p[2])));
        const result = [];
        let metres = 0, km = step;
        for (const segment of drawing.segments) {
            for (let i = 1; i < segment.length; i++) {
                const a = segment[i - 1], b = segment[i];
                const length = distance(a, b);
                while (length && km * 1000 <= metres + length) {
                    if (!existing.has(km)) {
                        if (result.length >= remaining || km > 99999) return null;
                        const fraction = (km * 1000 - metres) / length;
                        const delta = ((b[1] - a[1] + 540) % 360) - 180;
                        const lng = ((a[1] + fraction * delta + 540) % 360) - 180;
                        const marker = [a[0] + fraction * (b[0] - a[0]), lng, 'KM ' + km];
                        if (fraction === 1 && Number.isFinite(b[2])) {
                            marker.push(b[2]);
                        } else if (Number.isFinite(a[2]) && Number.isFinite(b[2])) {
                            marker.push(Math.round((a[2] + fraction * (b[2] - a[2])) * 100) / 100);
                        }
                        result.push(marker);
                    }
                    km += step;
                }
                metres += length;
            }
        }
        return result;
    }

    // A flat summit or valley has one marker. Never infer heights across a gap.
    function terrain(segments) {
        const peaks = [], valleys = [];
        let low, high;
        for (const segment of segments) {
            for (let i = 0; i < segment.length; i++) {
                const start = i, height = segment[i][2];
                if (!Number.isFinite(height)) continue;
                while (segment[i + 1]?.[2] === height) i++;
                const point = segment[Math.floor((start + i) / 2)];
                if (!low || height < low[2]) low = point;
                if (!high || height > high[2]) high = point;
                const prev = segment[start - 1]?.[2], next = segment[i + 1]?.[2];
                if (!Number.isFinite(prev) || !Number.isFinite(next)) continue;
                if (prev < height && height > next) peaks.push(point);
                if (prev > height && height < next) valleys.push(point);
            }
        }
        return {low: low ? [low] : [], high: high ? [high] : [], peaks, valleys};
    }

    // A summit can also be the maximum. Deduplicate after GPX coordinate rounding.
    function extrema(values, enabled, saved, style, words, limit = 100) {
        const location = p => p[0].toFixed(7) + ',' + p[1].toFixed(7);
        const used = new Set(saved.filter(p => !kilometre(p[2]) && Number.isFinite(p[3]))
            .map(p => location(p) + ':' + p[2]));
        const seen = new Set();
        const result = [];
        for (const key of ['peaks', 'valleys', 'high', 'low']) {
            if (!enabled.includes(key)) continue;
            const symbol = ['peaks', 'high'].includes(key) ? style.peak_icon : style.valley_icon;
            for (const point of values[key]) {
                const xy = location(point);
                if (seen.has(xy)) continue;
                seen.add(xy);
                const name = words[{peaks:'PEAK', valleys:'VALLEY', high:'HIGH', low:'LOW'}[key]]
                    + ' ' + Math.round(point[2]) + ' m';
                if (used.has(xy + ':' + name)) continue;
                if (result.length >= limit) return null;
                result.push([point[0], point[1], name, point[2], symbol]);
            }
        }
        return result;
    }

    function bindTerrain(box, segments, layer) {
        const values = terrain(segments);
        const buttons = [...box.querySelectorAll('[data-terrain]')];
        const overlay = L.featureGroup().addTo(layer);
        function refresh() {
            overlay.clearLayers();
            const shown = new Set();
            for (const button of buttons) {
                if (button.getAttribute('aria-pressed') !== 'true') continue;
                const key = button.dataset.terrain;
                const up = key === 'high' || key === 'peaks';
                for (const point of values[key]) {
                    if (shown.has(point)) continue;
                    shown.add(point);
                    const text = document.createElement('span');
                    text.textContent = (up ? '▲ ' : '▼ ') + Math.round(point[2]) + ' m';
                    const colour = up ? '#993b12' : '#004e86';
                    L.circleMarker(point, {radius: 5, color: '#fff', weight: 2, fillOpacity: 1, fillColor: colour})
                        .bindTooltip(text, {permanent: key === 'low' || key === 'high', direction: up ? 'top' : 'bottom'})
                        .addTo(overlay);
                }
            }
        }
        for (const button of buttons) {
            const list = values[button.dataset.terrain];
            button.disabled = !list.length;
            if (button.disabled) button.setAttribute('aria-pressed', 'false');
            button.onclick = () => {
                button.setAttribute('aria-pressed', String(button.getAttribute('aria-pressed') !== 'true'));
                refresh();
            };
        }
        refresh();
        return !!values.low.length;
    }

    // Only text nodes reach Leaflet, including for third-party GPX symbols and labels.
    function badge(point, style, state = '') {
        const km = kilometre(point[2]);
        const label = document.createElement('span');
        const icons = {Summit:'▲', Valley:'▼', Flag:'⚑', Waypoint:'◆', Dot:'●', Star:'★', Number:''};
        const symbol = point[4] || (km ? style.km_icon || 'Flag' : 'Waypoint');
        const icon = Object.hasOwn(icons, symbol) ? icons[symbol] : icons.Waypoint;
        const shape = ['compact', 'rect'].includes(style.marker_shape) ? style.marker_shape : 'round';
        label.className = 'jr-label jr-' + shape;
        if (km && /^#[a-f0-9]{6}$/i.test(style.km_colour)) {
            label.style.backgroundColor = style.km_colour;
            const [r, g, b] = style.km_colour.slice(1).match(/../g).map(v => parseInt(v, 16));
            label.style.color = r * .299 + g * .587 + b * .114 > 150 ? '#102235' : '#fff';
        } else if (!km) {
            label.classList.add(symbol === 'Summit' ? 'jr-up' : symbol === 'Valley' ? 'jr-down' : 'jr-other');
        }
        const text = document.createElement('span');
        text.textContent = point[2] || '';
        label.append(icon, text);
        if (Number.isFinite(point[3]) && (!km || Number(style.km_height ?? 1))
            && !text.textContent.endsWith(' ' + Math.round(point[3]) + ' m')) {
            const height = document.createElement('small');
            height.textContent = Math.round(point[3]) + ' m';
            label.append(height);
        }
        const y = symbol === 'Summit' ? 34 : symbol === 'Valley' ? -12 : 12;
        return L.divIcon({className: 'jr-badge ' + state, html: label, iconSize: [32, 24], iconAnchor: [16, y]});
    }

    return {kilometre, milestones, terrain, extrema, bindTerrain, badge};
})();
