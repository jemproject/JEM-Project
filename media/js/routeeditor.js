/** JEM GPX editor. The original XML stays on the server until an authorised download. */
(() => {
    'use strict';
    let leaflet;
    function loadMap(base) {
        if (window.L) return Promise.resolve(window.L);
        if (!leaflet) {
            leaflet = new Promise((resolve, reject) => {
                const css = document.createElement('link');
                css.rel = 'stylesheet';
                css.href = base + 'css/leaflet.css';
                const js = document.createElement('script');
                js.src = base + 'js/leaflet.js';
                js.onload = () => resolve(window.L);
                js.onerror = reject;
                document.head.append(css, js);
            });
        }
        return leaflet;
    }

    document.querySelectorAll('[data-route-editor]').forEach(root => {
        const cfg = JSON.parse(root.dataset.routeEditor);
        const words = cfg.words;
        const feedback = root.querySelector('[data-feedback]');
        const changes = {};
        let counter = 0;
        function sync() {
            root.querySelector('[name="jem_gpx_changes"]').value = JSON.stringify(changes);
            feedback.textContent = words.UNSAVED;
        }

        function card(data, fresh = false) {
            if (root.querySelectorAll('.jr-card').length >= cfg.max) {
                feedback.textContent = words.LIMIT;
                return;
            }
            const key = ++counter;
            const el = root.querySelector('template').content.firstElementChild.cloneNode(true);
            const find = sel => el.querySelector(sel);
            const file = find('input[type=file]');
            const panel = find('[data-panel]');
            const select = find('[data-point]');
            const fields = [...el.querySelectorAll('[data-coordinate]')];
            const action = name => find('[data-act="' + name + '"]');
            const title = find('[data-field=title]');
            const colour = find('[data-field=colour]');
            let map, group, L, busy = false, mode = 'draw', chosen = null, points = [], revision = 0;
            let drawing = {segments: [[]], waypoints: []};
            const undo = [], redo = [];
            const update = () => {
                changes[key] = data;
                find('summary').textContent = title.value || words.POINT + ' ' + key;
                sync();
            };
            file.name = 'jem_tracks[' + key + ']';
            el.querySelectorAll('[data-field]').forEach(input => {
                const name = input.dataset.field;
                if (input.type === 'checkbox') input.checked = !!Number(data[name]);
                else input.value = data[name] ?? '';
                input.addEventListener('input', () => {
                    data[name] = input.type === 'checkbox' ? Number(input.checked) : input.value;
                    update();
                    if (input === colour && map) render();
                });
            });
            find('summary').textContent = title.value || words.POINT + ' ' + key;
            el.open = fresh;
            root.querySelector('[data-routes]').append(el);
            el.addEventListener('toggle', () => { if (map && el.open) map.invalidateSize(); });
            action('remove').onclick = () => {
                if (!confirm(words.QUESTION)) return;
                revision++;
                if (map) map.remove();
                if (data.id) changes[key] = {id: data.id, remove: 1};
                else delete changes[key];
                el.remove();
                sync();
            };

            function setMode(next) {
                mode = next;
                for (const name of ['draw','stop','waypoint']) {
                    action(name).setAttribute('aria-pressed', name === mode ? 'true' : 'false');
                }
                fields[3].parentElement.hidden = mode !== 'waypoint' && !chosen?.poi;
            }
            function choose(index) {
                chosen = points[index];
                select.selectedIndex = index;
                const p = chosen?.point || [];
                fields.forEach((f, i) => { f.value = i === 3 ? (chosen?.poi ? p[2] : '') : (i === 2 && chosen?.poi ? '' : p[i] ?? ''); });
                fields[2].parentElement.hidden = !!chosen?.poi;
                fields[3].parentElement.hidden = !chosen?.poi && mode !== 'waypoint';
                action('apply').disabled = action('delete').disabled = !chosen;
            }
            select.onchange = () => {
                choose(select.selectedIndex);
                if (chosen) {
                    if (chosen.list.length > 250) render(chosen.point);
                    map.panTo(chosen.point.slice(0, 2));
                }
            };
            function commit(point) {
                data.drawing = JSON.stringify(drawing);
                delete data.upload;
                delete data.library;
                file.value = '';
                update();
                render(point);
            }
            function change(fn) {
                undo.push(JSON.stringify(drawing));
                if (undo.length > 20) undo.shift();
                redo.length = 0;
                commit(fn());
            }
            function history(from, to) {
                if (!from.length) return;
                to.push(JSON.stringify(drawing));
                drawing = JSON.parse(from.pop());
                commit();
            }
            function add(p) {
                if (mode === 'waypoint') {
                    p[2] = fields[3].value || words.WAYPOINT + ' ' + (drawing.waypoints.length + 1);
                    drawing.waypoints.push(p);
                    setMode('stop');
                } else {
                    drawing.segments.at(-1).push(p);
                }
                return p;
            }
            function render(selected = chosen?.point) {
                group.clearLayers();
                points = [];
                let metres = 0;
                const opts = document.createDocumentFragment();
                function handle(list, point, index, label, poi) {
                    const n = points.push({point, index, list, poi}) - 1;
                    opts.append(new Option(label, n));
                    if (!poi && list.length > 250 && point !== selected && index && index !== list.length - 1) return;
                    const marker = L.marker(point.slice(0, 2), {draggable: true, title: label,
                        icon: L.divIcon({className: 'jr-node' + (poi ? ' jr-poi' : '') + (point === selected ? ' jr-active' : ''), iconSize: [14,14]})
                    }).addTo(group);
                    marker.on('click', () => choose(n));
                    marker.on('dragend', () => change(() => {
                        const pos = marker.getLatLng();
                        point.splice(0, 2, pos.lat, pos.lng);
                        if (!poi) point.length = 2;
                        return point;
                    }));
                }
                drawing.segments.forEach((segment, s) => {
                    const line = L.polyline(segment, {color: colour.value, weight: 5, bubblingMouseEvents: false}).addTo(group);
                    line.on('click', e => {
                        if (mode === 'waypoint') {
                            change(() => add([e.latlng.lat, e.latlng.lng]));
                            return;
                        }
                        if (mode === 'stop') return;
                        const at = e.layerPoint;
                        let best = Infinity, idx = 1;
                        for (let i = 1; i < segment.length; i++) {
                            const d = L.LineUtil.pointToSegmentDistance(at, map.latLngToLayerPoint(segment[i-1]), map.latLngToLayerPoint(segment[i]));
                            if (d < best) { best = d; idx = i; }
                        }
                        change(() => {
                            const p = [e.latlng.lat, e.latlng.lng];
                            segment.splice(idx, 0, p);
                            return p;
                        });
                    });
                    segment.forEach((p,i) => {
                        if (i) metres += map.distance(segment[i-1], p);
                        handle(segment, p, i, (s+1) + ' · ' + words.POINT + ' ' + (i+1), false);
                    });
                });
                drawing.waypoints.forEach((p,i) => handle(drawing.waypoints, p, i, p[2] || words.WAYPOINT, true));
                select.replaceChildren(opts);
                const index = points.findIndex(entry => entry.point === selected);
                choose(index < 0 ? points.length - 1 : index);
                action('undo').disabled = !undo.length;
                action('redo').disabled = !redo.length;
                action('segment').disabled = drawing.segments.at(-1).length < 2;
                find('[data-distance]').textContent = (metres/1000).toFixed(2) + ' km';
            }
            function fit() {
                const bounds = group.getBounds();
                if (bounds.isValid()) map.fitBounds(bounds, {padding:[28,28], maxZoom:16});
            }
            function coordinates(poi) {
                const [lat, lng, alt, label] = fields.map(f => f.value.trim());
                if (!lat || !lng || !(Math.abs(+lat) <= 90 && Math.abs(+lng) <= 180) ||
                    (!poi && alt && !(Math.abs(+alt) <= 12000))) return null;
                const p = [+lat,+lng];
                if (poi) p.push(label);
                else if (alt) p.push(+alt);
                return p;
            }
            action('apply').onclick = () => {
                if (!chosen) return;
                const p = coordinates(chosen.poi);
                if (!p) { feedback.textContent = words.INVALID; return; }
                change(() => (chosen.list[chosen.index] = p));
                map.panTo(p.slice(0,2));
            };
            action('addpoint').onclick = () => {
                const p = coordinates(mode === 'waypoint');
                if (!p) { feedback.textContent = words.INVALID; return; }
                change(() => add(p));
                map.panTo(p.slice(0,2));
            };
            action('delete').onclick = () => {
                if (chosen) change(() => {
                    chosen.list.splice(chosen.index,1);
                    if (!chosen.list.length && !chosen.poi && drawing.segments.length > 1) {
                        drawing.segments.splice(drawing.segments.indexOf(chosen.list),1);
                    }
                });
            };
            action('undo').onclick = () => history(undo,redo);
            action('redo').onclick = () => history(redo,undo);
            action('fit').onclick = fit;
            for (const name of ['draw','stop','waypoint']) action(name).onclick = () => setMode(name);
            action('segment').onclick = () => change(() => { drawing.segments.push([]); setMode('draw'); });
            async function request(extra) {
                const form = new FormData();
                form.append(cfg.token, '1');
                form.append('event_id', cfg.event);
                Object.entries(extra).forEach(([k,v]) => form.append(k,v));
                const response = await fetch(cfg.preview, {method:'POST', body:form, credentials:'same-origin'});
                if (!response.ok) throw Error();
                return response;
            }
            action('savefile').onclick = async () => {
                try {
                    const response = await request({drawing:JSON.stringify(drawing), title:title.value});
                    if (!response.headers.get('content-type')?.includes('application/gpx+xml')) throw Error();
                    const link = document.createElement('a');
                    link.href = URL.createObjectURL(await response.blob());
                    link.download = 'jem-route.gpx';
                    link.click();
                    setTimeout(() => URL.revokeObjectURL(link.href), 5000);
                } catch { feedback.textContent = words.INVALID; }
            };
            async function open(track) {
                if (busy) return;
                const current = ++revision;
                busy = true;
                file.disabled = true;
                feedback.textContent = words.LOADING;
                try {
                    L = await loadMap(cfg.assets);
                    const source = data.library || data.id;
                    let geometry;
                    if (track || (!map && source)) {
                        const payload = track ? {track} : {route_id:source,library:data.library ? 1 : 0};
                        geometry = await (await request(payload)).json();
                        if (!geometry.segments) throw Error();
                    }
                    if (revision !== current) return;
                    panel.hidden = false;
                    if (!map) {
                        map = L.map(find('[data-map]')).setView([46,6], 5);
                        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                            maxZoom:19, attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
                        }).addTo(map);
                        group = L.featureGroup().addTo(map);
                        map.on('click', e => {
                            if (mode !== 'stop') change(() => add([e.latlng.lat,e.latlng.lng]));
                        });
                    }
                    if (geometry) {
                        drawing = {segments:geometry.segments,waypoints:geometry.waypoints};
                        undo.length = redo.length = 0;
                    }
                    if (track) {
                        delete data.drawing;
                        delete data.library;
                        data.upload = 1;
                        if (!title.value) title.value = data.title = track.name.replace(/\.gpx$/i,'');
                        update();
                    }
                    feedback.textContent = '';
                    setMode(geometry ? 'stop' : 'draw');
                    map.invalidateSize();
                    render();
                    fit();
                } catch {
                    if (track) { file.value = ''; delete data.upload; }
                    feedback.textContent = words.INVALID;
                } finally {
                    busy = false;
                    file.disabled = false;
                }
            }
            action('edit').onclick = () => panel.hidden ? open() : (panel.hidden = true);
            file.onchange = () => {
                const track = file.files[0];
                if (!track) return;
                if ((data.drawing || data.id) && !confirm(words.REPLACE)) { file.value = ''; return; }
                open(track);
            };
            if (fresh) { update(); open(); }
        }
        cfg.existing.forEach(data => card(data));
        root.querySelector('[data-add]').onclick = () => card({...cfg.defaults, title:''},true);
        const library = root.querySelector('[data-library]');
        if (library) {
            root.querySelector('[data-use]').onclick = () => {
                if (library.value) card({...cfg.defaults,library:library.value,title:library.selectedOptions[0].text},true);
            };
            root.querySelector('[data-forget]').onclick = () => {
                if (library.value && confirm(words.QUESTION)) {
                    changes[++counter] = {remove_library:library.value};
                    library.selectedOptions[0].remove();
                    sync();
                }
            };
        }
    });
})();
