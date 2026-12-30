const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const script = fs.readFileSync(path.join(__dirname, '../../media/js/routeeditor.js'), 'utf8');
const drawing = JSON.stringify({segments: [[[1, 2], [3, 4]]], waypoints: []});

function editor(draft, window = {}) {
    const cards = [];
    function element() {
        const children = new Map();
        return {
            closest() { return null; }, focus() {}, setAttribute() {}, addEventListener() {}, remove() { cards.splice(cards.indexOf(this), 1); },
            querySelector(selector) {
                if (!children.has(selector)) children.set(selector, element());
                return children.get(selector);
            },
            querySelectorAll(selector) {
                if (selector === '.jr-card') return cards;
                if (selector !== '[data-field]') return [];
                const title = this.querySelector('[data-field=title]');
                title.dataset = {field: 'title'};
                return [title];
            },
        };
    }
    const root = element();
    const library = root.querySelector('[data-library]');
    library.options = [{value: '8', remove() { library.options = []; }}];
    root.dataset = {routeEditor: JSON.stringify({
        existing: [{id: 1, title: 'First'}, {id: 2, title: 'Second'}, {id: 3, title: 'Third'}],
        defaults: {}, words: {RESELECT: 'Select again', TITLE_REQUIRED: 'Name required', LOADING: 'Loading'}, max: 3, draft,
    })};
    root.querySelector('template').content = {firstElementChild: {cloneNode: element}};
    root.querySelector('[data-routes]').append = card => cards.push(card);
    vm.runInNewContext(script, {
        window, document: {querySelectorAll: () => [root]}, confirm: () => true,
        FormData: window.FormData, fetch: window.fetch,
    });
    const changes = () => Object.values(JSON.parse(root.querySelector('[name="jem_gpx_changes"]').value || '{}'));
    return {cards, changes, library, validate: () => root.validateRoutes(), feedback: root.querySelector('[data-feedback]')};
}

test('retry replaces existing cards, respects removals at capacity and resubmits only pending edits', () => {
    const draft = [{title: 'New', drawing}, {id: 2, remove: 1}, {id: 1, title: 'Changed', drawing}];
    const {cards, changes} = editor(draft);
    assert.deepEqual(cards.map(card => card.querySelector('[data-field=title]').value), ['Changed', 'Third', 'New']);
    assert.deepEqual(changes().sort((a,b) => (a.id || 0) - (b.id || 0)), [draft[0], draft[2], draft[1]]);
    cards[0].querySelector('[data-act="remove"]').onclick();
    assert.deepEqual(changes().find(change => change.id === 1), {id: 1, remove: 1});
});

test('unmatched ids never become new cards and untouched events submit nothing', () => {
    assert.deepEqual(editor([{id: 99, title: 'Other'}]).changes(), []);
    assert.deepEqual(editor([]).changes(), []);
});

test('file replacement requires reselection on the corresponding card', () => {
    const {cards, changes, validate, feedback} = editor([{id: 1, title: 'Replacement', upload: 1}]);
    assert.equal(cards[0].querySelector('[data-reselect]').textContent, 'Select again');
    assert.equal(changes()[0].upload, 1);
    assert.ok(!cards[0].querySelector('input[type=file]').required);
    cards[0].open = false;
    assert.equal(validate(), false);
    assert.equal(cards[0].open, true);
    assert.equal(feedback.textContent, 'Select again');
    assert.equal(cards[0].querySelector('input[type=file]').name, 'jem_tracks[1]');
    cards[0].querySelector('[data-act="remove"]').onclick();
    assert.equal(validate(), true);
    assert.deepEqual(changes(), [{id: 1, remove: 1}]);
});

test('only live pending cards need a title and a blank title opens the card', () => {
    const {cards, validate, feedback} = editor([{id: 2, title: '   ', drawing}]);
    cards[1].open = false;
    assert.equal(validate(), false);
    assert.equal(cards[1].open, true);
    assert.equal(feedback.textContent, 'Name required');
    cards[1].querySelector('[data-field=title]').value = 'Updated';
    assert.equal(validate(), true);
});

test('opening a restored drawing starts the map without requesting the saved route', async () => {
    let opened = false;
    const {cards} = editor([{id: 1, title: 'Changed', drawing}], {
        L: {map() { opened = true; throw Error('Stop before creating any tiles'); }},
    });
    cards[0].querySelector('[data-panel]').hidden = true;
    await cards[0].querySelector('[data-act="edit"]').onclick();
    assert.equal(opened, true);
});

test('deletion-only drafts survive another validation failure', () => {
    const draft = [{id: 2, remove: 1}, {remove_library: 8}];
    const {cards, changes, library} = editor(editor(draft).changes());
    assert.equal(cards.length, 2);
    assert.equal(library.options.length, 0);
    assert.deepEqual(changes(), draft);
});

test('save waits for a replacement preview even on a previously unchanged route', async () => {
    let finish;
    const {cards, changes, validate, feedback} = editor([], {
        L: {},
        FormData: class { append() {} },
        fetch: () => new Promise(resolve => { finish = resolve; }),
    });
    const file = cards[0].querySelector('input[type=file]');
    file.files = [{name: 'replacement.gpx'}];
    file.onchange();
    assert.equal(file.disabled, true);
    assert.deepEqual(changes(), []);
    assert.equal(validate(), false);
    assert.equal(feedback.textContent, 'Loading');

    // A failed preview must release the form and leave the stored route untouched.
    finish({ok: false});
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(file.disabled, false);
    assert.equal(validate(), true);
    assert.deepEqual(changes(), []);
});
