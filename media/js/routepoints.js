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
                        result.push([a[0] + fraction * (b[0] - a[0]), lng, 'KM ' + km]);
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

    function badge(km) {
        const label = document.createElement('span');
        label.textContent = km;
        return L.divIcon({className: 'jr-km', html: label, iconSize: [28, 24]});
    }

    return {kilometre, milestones, terrain, bindTerrain, badge};
})();
