// Run: node --test tests/JavaScript/routepoints.test.cjs
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const window = {};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../media/js/routepoints.js'), 'utf8'), {window});
const {milestones, kilometre, terrain} = window.JemRoutePoints;

// Use a deterministic scale so tests can place a marker exactly on a vertex.
const distance = (a, b) => Math.abs(b[0] - a[0]) * 1000;
const route = {segments: [[[0, 0], [1, 1], [1, 1], [2, 2]], [[20, 0], [28, 8]]], waypoints: []};

test('1, 5 and 10 km ignore transfers and count a shared endpoint once', () => {
    for (const step of [1, 5, 10]) {
        const markers = milestones(route, step, distance, 100);
        assert.equal(markers.length, 10 / step);
        assert.deepEqual([...markers.at(-1)], [28, 8, 'KM 10']);
    }
    assert.deepEqual([...milestones(route, 5, distance, 100)[0]], [23, 3, 'KM 5']);
});

test('manual positions, other waypoints and the original track survive generation', () => {
    const drawing = {...route, waypoints: [[9, 9, ' Km05 '], [0, 0, 'Start']]};
    const before = JSON.stringify(drawing);
    const markers = milestones(drawing, 5, distance, 1);
    assert.equal(markers.length, 1);
    assert.equal(markers[0][2], 'KM 10');
    assert.equal(kilometre('5 km water stop'), null);
    assert.equal(JSON.stringify(drawing), before);
});

test('limits reject the whole batch and invalid intervals cannot loop', () => {
    assert.equal(milestones(route, 5, distance, 1), null);
    assert.equal(milestones(route, 0, distance, 10), null);
    assert.equal(milestones({segments: [[]], waypoints: []}, 1, distance, 100).length, 0);
});

test('a short date-line crossing does not put a marker near Greenwich', () => {
    const drawing = {segments: [[[0, 179.99], [0, -179.99]]], waypoints: []};
    const [marker] = milestones(drawing, 1, () => 2000, 5);
    assert.equal(Math.abs(marker[1]), 180);
});

test('flat summits and valleys count once, including zero and negative elevations', () => {
    const track = [0, 7, 7, 7, -3, -3, 0, -1].map((z, i) => [0, i, z]);
    const {low, high, peaks, valleys} = terrain([track]);
    assert.equal(low[0], track[4]);
    assert.equal(high[0], track[2]);
    assert.deepEqual([...peaks], [track[2], track[6]]);
    assert.deepEqual([...valleys], [track[4]]);
});

test('no extrema inferred across missing altitudes or segment boundaries', () => {
    const parts = [[[0, 0, 0], [1, 1, 20], [2, 2], [3, 3, -10]], [[4, 4, 4], [5, 5, 3]]];
    const {peaks, valleys} = terrain(parts);
    assert.equal(peaks.length + valleys.length, 0);
    for (const list of Object.values(terrain(route.segments))) assert.equal(list.length, 0);
});

test('milestones use local samples, including zero and missing elevations', () => {
    const drawing = {segments: [[[0,0,-10], [2,0,10], [4,0]], [[10,0], [11,0,20]]], waypoints: []};
    const markers = milestones(drawing, 1, distance, 10);
    assert.deepEqual(Array.from(markers, p => p[3]), [0, 10, undefined, undefined, 20]);
});

test('overlapping extrema are saved once without altering the track', () => {
    const track = [[0,0,1], [1,1,7], [2,2,0], [3,3,2]];
    const opts = {peak_icon:'Star', valley_icon:'Valley'};
    const selected = ['peaks','valleys','low','high'];
    const names = {PEAK:'Peak', VALLEY:'Valley'};
    const list = window.JemRoutePoints.extrema(terrain([track]), selected, [], opts, names);
    assert.equal(list.length, 2);
    assert.deepEqual([...list[0]], [1,1,'Peak 7 m',7,'Star']);
    assert.deepEqual([...list[1]], [2,2,'Valley 0 m',0,'Valley']);
    assert.equal(window.JemRoutePoints.extrema(terrain([track]), selected, list, opts, names).length, 0);
    assert.deepEqual(track[1], [1,1,7]);
});
