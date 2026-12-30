/** JEM GPX editor. The original XML stays on the server until an authorised download. */
(() => {
    'use strict';
    const tools = window.JemRoutePoints;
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

        // Only validate live cards on save. Hidden native required fields can also block cancellation.
        root.validateRoutes = () => [...root.querySelectorAll('.jr-card')].every(el => el.validateRoute());

        function card(data, fresh = false, retry = false) {
            if (root.querySelectorAll('.jr-card').length >= cfg.max) {
                feedback.textContent = words.LIMIT;
                return;
            }
            const key = ++counter;
            const el = root.querySelector('template').content.firstElementChild.cloneNode(true);
            const find = sel => el.querySelector(sel);
            const file = find('input[type=file]');
            const panel = find('[data-panel]');
            const edit = find('[data-act="edit"]');
            const importer = find('.jr-import');
            importer.open = !data.id && !data.library;
            panel.id = 'jem-route-map-' + key;
            edit.setAttribute('aria-controls', panel.id);
            function showEditor(visible) {
                panel.hidden = !visible;
                edit.setAttribute('aria-expanded', String(visible));
                find('[data-open-label]').hidden = visible;
                find('[data-close-label]').hidden = !visible;
            }
            const kmField = find('[data-km]');
            const notice = find('[data-notice]');
            const canvas = find('[data-map]');
            const select = find('[data-point]');
            const fields = [...el.querySelectorAll('[data-coordinate]')];
            const action = name => find('[data-act="' + name + '"]');
            const title = find('[data-field=title]');
            const colour = find('[data-field=colour]');
            let map, group, L, busy = false, mode = 'draw', chosen = null, points = [], revision = 0;
            let reselect = retry && !!data.upload;
            el.validateRoute = () => {
                if (busy && file.files?.length) {
                    feedback.textContent = words.LOADING;
                    return false;
                }
                if (!changes[key]) return true;
                const missingFile = data.upload && !data.drawing && (reselect || !file.files?.length);
                if (title.value.trim() && !missingFile) return true;
                const tab = el.closest('joomla-tab-element');
                if (tab) tab.closest('joomla-tab')?.activateTab(tab, false);
                el.open = true;
                if (missingFile) importer.open = true;
                feedback.textContent = missingFile ? words.RESELECT : words.TITLE_REQUIRED;
                (missingFile ? file : title).focus();
                return false;
            };
            let original;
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
                    if (map && (input === colour || input.closest('[data-style]'))) render();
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

            const modes = {stop:'MOVE_HELP', modify:'MODIFY_HELP', draw:'TRACE_HELP', waypoint:'POI_HELP', km_pin:'KM_PLACE'};
            const terrainButtons = [...panel.querySelectorAll('[data-terrain]')];
            const stylePanel = find('[data-style]');
            const toolbar = find('.jr-bar');
            const symbol = find('[data-symbol]');
            const step = find('[data-step]');
            let preview = [], interval = 0, trackCount = 0;
            toolbar.id = panel.id + '-tools';
            stylePanel.id = panel.id + '-style';
            action('toggle').setAttribute('aria-controls', toolbar.id);
            action('style').setAttribute('aria-controls', stylePanel.id);
            action('style').setAttribute('aria-expanded', 'false');

            function setMode(next, point = null) {
                mode = next;
                notice.textContent = '';
                render(point);
            }

            function choose(index) {
                chosen = points[index] || null;
                select.value = chosen ? String(index) : '';
                const p = chosen?.point || [];
                const poi = chosen ? chosen.poi : ['waypoint','km_pin'].includes(mode);
                fields[0].value = p[0] ?? '';
                fields[1].value = p[1] ?? '';
                fields[2].value = p[poi ? 3 : 2] ?? '';
                fields[3].value = poi ? p[2] ?? '' : '';
                fields[3].parentElement.hidden = !poi || mode === 'km_pin';
                symbol.parentElement.hidden = !poi;
                symbol.querySelector('[data-imported]')?.remove();
                const icon = p[4] || (mode === 'km_pin' || tools.kilometre(fields[3].value) ? data.km_icon : 'Waypoint');
                if (poi && ![...symbol.options].some(option => option.value === icon)) {
                    const imported = new Option(icon, icon);
                    imported.dataset.imported = '1';
                    symbol.add(imported);
                }
                symbol.value = icon;
                const canAdd = mode === 'draw' || mode === 'waypoint' || mode === 'km_pin';
                for (const field of [...fields, symbol]) field.disabled = !chosen && !canAdd;
                action('apply').disabled = !chosen || (chosen.preview && remaining() <= 0);
                action('apply').textContent = chosen?.preview ? words.SAVE_PREVIEW : words.APPLY;
                action('addpoint').disabled = !canAdd || (poi ? remaining() <= 0 : trackCount + drawing.waypoints.length >= cfg.maxPoints);
                const editable = mode === 'modify' && chosen && !chosen.preview;
                action('delete').disabled = !editable || (!poi && chosen.list.length <= 2);
                action('delete_segment').disabled = !editable || poi || drawing.segments.length < 2;
            }

            select.onchange = () => {
                const entry = points[Number(select.value)];
                if (!select.value || !entry) return setMode('modify');
                setMode('modify', entry.point);
                map.panTo(entry.point.slice(0, 2));
            };

            function commit(point) {
                data.drawing = JSON.stringify(drawing);
                // Undoing all point edits keeps the original GPX, including device metadata.
                if (data.drawing === original) delete data.drawing;
                notice.textContent = '';
                update();
                render(point ?? null);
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
                mode = drawing.segments.at(-1).length < 2 ? 'draw' : 'modify';
                commit();
            }

            function remaining() {
                return Math.min(cfg.maxWaypoints - drawing.waypoints.length,
                    cfg.maxPoints - trackCount - drawing.waypoints.length);
            }

            function hideLayers() {
                interval = 0;
                for (const button of terrainButtons) button.setAttribute('aria-pressed', 'false');
            }

            function refreshPreview() {
                const heights = tools.terrain(drawing.segments);
                const enabled = [];
                for (const button of terrainButtons) {
                    const kind = button.dataset.terrain;
                    button.disabled = !heights[kind].length;
                    if (button.disabled) button.setAttribute('aria-pressed', 'false');
                    if (button.getAttribute('aria-pressed') === 'true') enabled.push(kind);
                }
                const extrema = tools.extrema(heights, enabled, drawing.waypoints, data, words, cfg.maxWaypoints);
                const km = interval ? tools.milestones(drawing, interval, (a, b) => map.distance(a, b), cfg.maxWaypoints) : [];
                if (km) for (const point of km) {
                    point[3] ??= null;
                    point[4] = data.km_icon;
                }
                preview = [...(extrema || []), ...(km || [])];
                const overflow = !km || !extrema || preview.length > remaining();
                if (overflow) notice.textContent = words.KM_FULL;
                else if (interval && !km.length) notice.textContent = words.KM_EMPTY;
                else if (enabled.length && !preview.length) notice.textContent = words.NO_MARKERS;
                action('save').disabled = overflow || !preview.length;
                action('clear').disabled = !enabled.length && !interval;
                action('km_auto').setAttribute('aria-pressed', String(!!interval));
                find('[data-preview-count]').textContent = overflow ? '!' : preview.length;
                find('[data-count]').textContent = drawing.waypoints.length + ' / ' + cfg.maxWaypoints;
            }

            function duplicate(point, except) {
                const km = tools.kilometre(point[2]);
                if (!km || !drawing.waypoints.some(p => p !== except && tools.kilometre(p[2]) === km)) return false;
                notice.textContent = words.KM_DUPLICATE;
                return true;
            }

            function place(p) {
                const marker = mode === 'km_pin' || mode === 'waypoint';
                if (!marker && mode !== 'draw') return;
                if (trackCount + drawing.waypoints.length >= cfg.maxPoints || (marker && remaining() <= 0)) {
                    notice.textContent = words.KM_FULL;
                    return;
                }
                if (marker) {
                    const label = fields[3].value.trim() || words.WAYPOINT + ' ' + (drawing.waypoints.length + 1);
                    const km = tools.kilometre('KM ' + kmField.value);
                    if (mode === 'km_pin' && !km) {
                        notice.textContent = kmField.getAttribute('aria-label') + ' (1–99999)';
                        kmField.focus();
                        return;
                    }
                    p = [p[0], p[1], mode === 'km_pin' ? 'KM ' + km : label, p[2] ?? null, symbol.value];
                    if (duplicate(p)) return;
                    if (mode === 'km_pin' && km < 99999) kmField.value = String(km + 1);
                    mode = 'modify';
                }
                change(() => {
                    (marker ? drawing.waypoints : drawing.segments.at(-1)).push(p);
                    return p;
                });
            }

            function render(selected = chosen?.point) {
                group.clearLayers();
                points = [];
                let metres = 0;
                let selection = -1;
                trackCount = drawing.segments.reduce((count, segment) => count + segment.length, 0);
                refreshPreview();
                const opts = document.createDocumentFragment();
                opts.append(new Option(words.SELECT, ''));
                function handle(list, point, index, label, poi) {
                    const temporary = list === preview;
                    const entry = {point, index, list, poi, preview:temporary};
                    const n = points.push(entry) - 1;
                    opts.append(new Option(label, n));
                    const active = point === selected || (temporary && chosen?.preview && selected === chosen.point
                        && point.every((value, i) => value === selected[i]));
                    if (active) selection = n;
                    if (!poi && (mode === 'stop' || list.length > 250) && !active && index && index !== list.length - 1) return;
                    const state = (temporary ? 'jr-preview-pin' : 'jr-saved-pin') + (active ? ' jr-selected' : '');
                    const icon = poi ? tools.badge(point, data, state) : L.divIcon({
                        className: 'jr-node' + (active ? ' jr-active' : ''), iconSize: [14, 14]
                    });
                    const marker = L.marker(point.slice(0, 2), {
                        draggable: mode === 'modify' && !temporary, title: label, alt: label, icon,
                        zIndexOffset: active ? 1500 : (poi ? 500 : 0)
                    }).addTo(group);
                    marker.on('click', () => {
                        if (!poi && (mode === 'waypoint' || mode === 'km_pin')) return place([...point]);
                        if (temporary) {
                            mode = 'modify';
                            chosen = entry;
                            render(point);
                        } else if (mode === 'modify' || poi) setMode('modify', point);
                    });
                    marker.on('dragend', () => {
                        const pos = marker.getLatLng().wrap();
                        change(() => {
                            point.splice(0, 2, pos.lat, pos.lng);
                            if (poi) point[3] = null;
                            else point.length = 2;
                            return point;
                        });
                        notice.textContent = words.MOVED;
                    });
                }

                const samples = [];
                drawing.segments.forEach((segment, s) => {
                    if (!segment.length) return;
                    const highlight = mode === 'modify' && segment.includes(selected);
                    const line = L.polyline(segment, {
                        color: colour.value, weight: highlight ? 7 : 5, bubblingMouseEvents: false
                    }).addTo(group);
                    line.on('click', e => {
                        if (mode === 'waypoint' || mode === 'km_pin') {
                            place([e.latlng.lat, e.latlng.lng]);
                            return;
                        }
                        if (mode === 'stop' || segment.length < 2) return;
                        const at = e.layerPoint;
                        let best = Infinity, idx = 1;
                        for (let i = 1; i < segment.length; i++) {
                            const d = L.LineUtil.pointToSegmentDistance(at, map.latLngToLayerPoint(segment[i-1]), map.latLngToLayerPoint(segment[i]));
                            if (d < best) { best = d; idx = i; }
                        }
                        if (mode === 'modify') {
                            const a = map.latLngToLayerPoint(segment[idx-1]), b = map.latLngToLayerPoint(segment[idx]);
                            setMode('modify', segment[at.distanceTo(a) < at.distanceTo(b) ? idx-1 : idx]);
                            return;
                        }
                        if (trackCount + drawing.waypoints.length >= cfg.maxPoints) {
                            notice.textContent = words.KM_FULL;
                            return;
                        }
                        change(() => {
                            const p = [e.latlng.lat, e.latlng.lng];
                            segment.splice(idx, 0, p);
                            return p;
                        });
                    });
                    segment.forEach((p,i) => {
                        if (i) metres += map.distance(segment[i-1], p);
                        samples.push({point:p, metres, segment:s});
                        handle(segment, p, i, (s+1) + ' · ' + words.POINT + ' ' + (i+1), false);
                    });
                });
                drawing.waypoints.forEach((p,i) => handle(drawing.waypoints, p, i, p[2] || words.WAYPOINT, true));
                preview.forEach((p,i) => handle(preview, p, i, words.PREVIEWS + ' · ' + p[2], true));
                select.replaceChildren(opts);
                choose(selection);
                const incomplete = drawing.segments.some(segment => segment.length < 2);
                for (const name of Object.keys(modes)) action(name).setAttribute('aria-pressed', String(mode === name));
                panel.dataset.mode = mode;
                find('.jr-toolbar-header [data-mode]').textContent = action(mode).title;
                find('[data-hint]').textContent = trackCount && incomplete ? words.SHORT : words[modes[mode]];
                if (mode === 'modify' && chosen && !chosen.poi && chosen.list.length <= 2) {
                    find('[data-hint]').textContent = words.EDIT_ONLY;
                }
                find('[data-warning]').hidden = !data.drawing;
                action('undo').disabled = !undo.length;
                action('redo').disabled = !redo.length;
                action('fit').disabled = !trackCount && !drawing.waypoints.length;
                action('segment').disabled = mode !== 'draw' || incomplete || drawing.segments.length >= cfg.maxSegments;
                action('savefile').disabled = incomplete || !metres;
                action('km_auto').disabled = !interval && metres < Number(step.value) * 1000;
                find('[data-distance]').textContent = (metres/1000).toFixed(2) + ' km';
                drawProfile(samples, metres, selected);
            }

            // One SVG path and one click listener even for a 20,000-point recording.
            function drawProfile(samples, total, selected) {
                const svg = find('[data-profile]');
                svg.replaceChildren();
                let low = Infinity, high = -Infinity, ascent = 0, descent = 0, previous;
                const known = [];
                for (const sample of samples) {
                    const z = sample.point[2];
                    if (Number.isFinite(z)) {
                        known.push(sample);
                        low = Math.min(low, z);
                        high = Math.max(high, z);
                        if (previous?.segment === sample.segment && Number.isFinite(previous.point[2])) {
                            const delta = z - previous.point[2];
                            ascent += Math.max(0, delta);
                            descent -= Math.min(0, delta);
                        }
                    }
                    previous = sample;
                }
                find('[data-height-note]').textContent = !known.length ? words.NO_HEIGHT :
                    known.length < samples.length ? words.PARTIAL : '';
                find('[data-stats]').textContent = known.length ?
                    ' · ' + Math.round(low) + '–' + Math.round(high) + ' m · ↑ ' + Math.round(ascent)
                    + ' m ↓ ' + Math.round(descent) + ' m' : '';
                svg.toggleAttribute('hidden', !known.length);
                find('[data-chart-help]').hidden = !known.length;
                svg.onclick = null;
                if (!known.length) return;
                const path = document.createElementNS(svg.namespaceURI, 'path');
                const parts = [];
                let last, focus;
                for (const sample of samples) {
                    const z = sample.point[2];
                    if (Number.isFinite(z)) {
                        const x = 6 + 588 * sample.metres / (total || 1);
                        const y = high === low ? 65 : 122 - 114 * (z - low) / (high - low);
                        parts.push((last === sample.segment ? 'L' : 'M') + x.toFixed(2) + ' ' + y.toFixed(2));
                        if (selected === sample.point || known.length === 1) {
                            focus = document.createElementNS(svg.namespaceURI, 'circle');
                            focus.setAttribute('cx', x);
                            focus.setAttribute('cy', y);
                            focus.setAttribute('r', 6);
                            focus.setAttribute('fill', '#d86307');
                        }
                        last = sample.segment;
                    } else last = undefined;
                }
                path.setAttribute('d', parts.join(' '));
                path.setAttribute('stroke', colour.value);
                path.setAttribute('stroke-width', '3');
                path.setAttribute('fill', 'none');
                svg.append(path);
                if (focus) svg.append(focus);
                svg.onclick = e => {
                    const pos = new DOMPoint(e.clientX, e.clientY).matrixTransform(svg.getScreenCTM().inverse());
                    const distance = (pos.x - 6) * total / 588;
                    const nearest = known.reduce((a,b) => Math.abs(a.metres-distance) <= Math.abs(b.metres-distance) ? a : b);
                    setMode('modify', nearest.point);
                    map.panTo(nearest.point.slice(0, 2));
                };
            }

            function fit() {
                const bounds = group.getBounds();
                if (bounds.isValid()) map.fitBounds(bounds, {padding:[28,28], maxZoom:16});
            }
            function coordinates() {
                const [lat, lng, alt] = fields.map(f => f.value.trim());
                if (!lat || !lng || !(Math.abs(+lat) <= 90 && Math.abs(+lng) <= 180) ||
                    (alt && !(Math.abs(+alt) <= 12000))) return null;
                return alt ? [+lat, +lng, +alt] : [+lat, +lng];
            }
            action('apply').onclick = () => {
                if (!chosen) return;
                const p = coordinates();
                if (!p) { notice.textContent = words.INVALID; return; }
                if (chosen.poi) {
                    p.splice(2, 0, fields[3].value.trim());
                    p[3] ??= null;
                    p[4] = symbol.value;
                    if (duplicate(p, chosen.point)) return;
                }
                change(() => {
                    if (chosen.preview) drawing.waypoints.push(p);
                    else chosen.list[chosen.index] = p;
                    return p;
                });
                map.panTo(p.slice(0,2));
            };
            action('addpoint').onclick = () => {
                const p = coordinates();
                if (!p) { notice.textContent = words.INVALID; return; }
                place(p);
                map.panTo(p.slice(0,2));
            };
            action('delete').onclick = () => {
                if (action('delete').disabled || !chosen) return;
                change(() => { chosen.list.splice(chosen.index, 1); });
            };
            action('delete_segment').onclick = () => {
                if (action('delete_segment').disabled || !chosen) return;
                const index = drawing.segments.indexOf(chosen.list);
                if (index >= 0 && confirm(words.CONFIRM_SEGMENT.replace('%s', String(index + 1)))) {
                    change(() => { drawing.segments.splice(index, 1); });
                }
            };
            action('undo').onclick = () => history(undo,redo);
            action('redo').onclick = () => history(redo,undo);
            action('fit').onclick = fit;
            action('km_auto').onclick = () => {
                interval = interval ? 0 : Number(step.value);
                setMode('stop');
            };
            step.onchange = () => { interval = 0; setMode('stop'); };
            for (const button of terrainButtons) {
                button.onclick = () => {
                    button.setAttribute('aria-pressed', String(button.getAttribute('aria-pressed') !== 'true'));
                    setMode('stop');
                };
            }
            action('clear').onclick = () => { hideLayers(); setMode('stop'); };
            action('save').onclick = () => {
                if (action('save').disabled || !preview.length) return;
                change(() => {
                    drawing.waypoints.push(...preview);
                    hideLayers();
                    mode = 'modify';
                    return preview[0];
                });
            };
            function showStyle(open) {
                stylePanel.hidden = !open;
                action('style').setAttribute('aria-expanded', String(open));
                action('style').setAttribute('aria-pressed', String(open));
            }
            action('style').onclick = () => showStyle(stylePanel.hidden);
            action('toggle').onclick = () => {
                toolbar.hidden = !toolbar.hidden;
                action('toggle').setAttribute('aria-expanded', String(!toolbar.hidden));
                panel.classList.toggle('jr-expanded', toolbar.hidden);
                if (toolbar.hidden) {
                    showStyle(false);
                    setMode('stop');
                }
                map.invalidateSize();
            };
            for (const name of Object.keys(modes)) action(name).onclick = () => setMode(name);
            panel.addEventListener('keydown', e => {
                if (e.target.matches('input, select, textarea') || !map) return;
                if (e.key === 'Escape') setMode('stop');
                if (e.key === 'Delete') action('delete').click();
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') {
                    e.preventDefault();
                    action(e.shiftKey ? 'redo' : 'undo').click();
                }
            });
            // Accept only a pin dragged from this route's own toolbar.
            let dragged;
            for (const name of ['km_pin', 'waypoint']) {
                action(name).ondragstart = e => {
                    dragged = name;
                    e.dataTransfer.setData('text/plain', name);
                    e.dataTransfer.effectAllowed = 'copy';
                };
                action(name).ondragend = () => { dragged = null; };
            }
            canvas.ondragover = e => {
                if (dragged) e.preventDefault();
            };
            canvas.ondrop = e => {
                if (!dragged) return;
                e.preventDefault();
                const pos = map.mouseEventToLatLng(e);
                setMode(dragged);
                dragged = null;
                place([pos.lat, pos.wrap().lng]);
            };
            action('segment').onclick = () => change(() => { drawing.segments.push([]); });
            async function request(extra) {
                const form = new FormData();
                form.append(cfg.token, '1');
                form.append('event_id', cfg.event);
                Object.entries(extra).forEach(([k,v]) => form.append(k,v));
                const response = await fetch(cfg.preview, {method:'POST', body:form, mode:'same-origin', credentials:'same-origin'});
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
                file.disabled = edit.disabled = true;
                feedback.textContent = words.LOADING;
                try {
                    L = window.L;
                    if (!L) throw Error();
                    const source = data.library || data.id;
                    let geometry;
                    if (!map && !track && data.drawing) {
                        drawing = JSON.parse(data.drawing);
                    } else if (track || (!map && source)) {
                        const payload = track ? {track} : {route_id:source,library:data.library ? 1 : 0};
                        geometry = await (await request(payload)).json();
                        if (!geometry.segments) throw Error();
                    }
                    if (revision !== current) return;
                    showEditor(true);
                    if (!map) {
                        map = L.map(find('[data-map]')).setView([46,6], 5);
                        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                            maxZoom:19, attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
                        }).addTo(map);
                        group = L.featureGroup().addTo(map);
                        map.on('click', e => {
                            place([e.latlng.lat, e.latlng.wrap().lng]);
                        });
                    }
                    if (geometry) {
                        drawing = {segments:geometry.segments,waypoints:geometry.waypoints};
                        hideLayers();
                        original = JSON.stringify(drawing);
                        undo.length = redo.length = 0;
                    }
                    if (track) {
                        delete data.drawing;
                        delete data.library;
                        data.upload = 1;
                        find('[data-reselect]').textContent = '';
                        reselect = false;
                        if (!title.value) title.value = data.title = track.name.replace(/\.gpx$/i,'');
                        update();
                    }
                    feedback.textContent = '';
                    map.invalidateSize();
                    setMode(geometry || drawing.segments[0].length || toolbar.hidden ? 'stop' : 'draw');
                    fit();
                } catch {
                    if (track) file.value = '';
                    feedback.textContent = words.INVALID;
                } finally {
                    busy = false;
                    file.disabled = false;
                    edit.disabled = reselect;
                }
            }
            edit.onclick = () => panel.hidden ? open() : showEditor(false);
            file.onchange = () => {
                const track = file.files[0];
                if (!track) return;
                if (!reselect && (data.drawing || data.id) && !confirm(words.REPLACE)) { file.value = ''; return; }
                open(track);
            };
            if (retry && !title.value.trim()) el.open = true;
            if (reselect) {
                el.open = importer.open = true;
                edit.disabled = true;
                find('[data-reselect]').textContent = words.RESELECT;
            }
            if (retry) changes[key] = data;
            if (fresh) { update(); open(); }
        }
        // Rebuild keys alongside the file controls. Removed routes consume no card slots.
        const draft = cfg.draft || [];
        cfg.existing.forEach(data => {
            const change = draft.find(row => Number(row.id) === Number(data.id));
            if (change?.remove) {
                changes[++counter] = {id: data.id, remove: 1};
            } else {
                card({...cfg.defaults, ...data, ...change}, false, !!change);
            }
        });
        root.querySelector('[data-add]').onclick = () => card({...cfg.defaults, title:''},true);
        const library = root.querySelector('[data-library]');
        for (const row of draft) {
            if (row.remove_library) {
                changes[++counter] = {remove_library: row.remove_library};
                const option = library && [...library.options].find(item => item.value === String(row.remove_library));
                option?.remove();
            } else if (!row.id && !row.remove) {
                card({...cfg.defaults, ...row}, false, true);
            }
        }
        if (Object.keys(changes).length) sync();
        if (library) {
            root.querySelector('[data-use]').onclick = () => {
                if (library.value) card({
                    ...cfg.defaults, ...cfg.libraryStyles[library.value],
                    library: library.value, title: library.selectedOptions[0].text
                }, true);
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
