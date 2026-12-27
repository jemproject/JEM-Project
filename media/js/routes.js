/** GPX layers for JEM's existing OSM canvas. */
(() => {
    'use strict';
    function start(el) {
        const map = el.jemLeafletMap;
        const container = el.closest('[data-jem-routes]');
        if (!container || !map || container.dataset.ready) return;
        container.dataset.ready = '1';
        const L = window.L;
        const data = JSON.parse(container.dataset.jemRoutes);
        const root = container.closest('.jr-public');
        const layers = [];
        const checks = [];
        const pin = el.jemMarker;
        const marker = (layer, point, text, colour) => {
            const label = document.createElement('span');
            label.textContent = text;
            L.circleMarker(point.slice(0,2), {radius:6, weight:2, color:'#fff', fillColor:colour, fillOpacity:1})
                .bindTooltip(label).addTo(layer);
        };
        function refresh(focus) {
            const bounds = L.latLngBounds([]);
            let meeting = false;
            layers.forEach((layer,i) => {
                if (checks[i].checked) {
                    layer.addTo(map);
                    if (focus === undefined || focus === i) bounds.extend(layer.getBounds());
                    meeting ||= !!data.routes[i].meeting;
                } else layer.remove();
            });
            if (pin && data.meeting && meeting) {
                pin.addTo(map);
                if (focus === undefined) bounds.extend(pin.getLatLng());
            } else pin?.remove();
            if (bounds.isValid()) map.fitBounds(bounds, {padding:[28,28],maxZoom:17});
        }
        if (pin) pin.bindTooltip(data.MEETING);
        data.routes.forEach((route,i) => {
            const layer = L.featureGroup();
            const label = document.createElement('span');
            label.textContent = route.title;
            L.polyline(route.segments,{color:route.colour,weight:5,opacity:0.88,smoothFactor:1.2}).bindTooltip(label).addTo(layer);
            if (route.ends) {
                marker(layer,route.segments[0][0],route.circular ? data.LOOP : data.START,'#087946');
                if (!route.circular) marker(layer,route.segments.at(-1).at(-1),data.END,'#ba3029');
            }
            const tools = window.JemRoutePoints;
            route.waypoints.forEach(p => {
                const km = tools.kilometre(p[2]);
                if (km || p[4] || Number.isFinite(p[3])) {
                    L.marker(p.slice(0, 2), {title: p[2], icon: tools.badge(p, route)}).addTo(layer);
                } else {
                    marker(layer, p, p[2] || route.title, '#8e44ad');
                }
            });
            const controls = root.querySelector('[data-heights="' + i + '"]');
            if (controls) tools.bindTerrain(controls, route.segments, layer);
            layers.push(layer);
            const check = root.querySelector('[data-toggle-route="' + i + '"]');
            checks.push(check);
            check.onchange = () => refresh();
            root.querySelector('[data-fit-route="' + i + '"]').onclick = () => {
                check.checked = true;
                refresh(i);
            };
            const svg = root.querySelector('[data-profile="' + i + '"]');
            if (svg) {
                const {low,high} = route.elevation;
                let metres = 0;
                const path = document.createElementNS(svg.namespaceURI,'path');
                const parts = [];
                for (const segment of route.segments) {
                    segment.forEach((p,j) => {
                        if (j) metres += map.distance(segment[j-1],p);
                        const x = 4 + 592 * metres / Math.max(1,route.metres);
                        const y = 93 - 85 * (p[2]-low) / Math.max(1,high-low);
                        parts.push((j ? 'L' : 'M') + x.toFixed(1) + ' ' + y.toFixed(1));
                    });
                }
                path.setAttribute('d',parts.join(' '));
                path.setAttribute('stroke',route.colour);
                path.setAttribute('stroke-width','2.5');
                path.setAttribute('fill','none');
                svg.append(path);
            }
        });
        refresh();
    }
    document.addEventListener('jem:mapready', e => start(e.target));
    document.querySelectorAll('[data-jem-routes] .jem-osm-map').forEach(start);
})();
