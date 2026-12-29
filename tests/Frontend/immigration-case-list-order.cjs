const assert = require('node:assert/strict');
const path = require('node:path');
const Module = require('node:module');
const { JSDOM } = require('jsdom');
const { buildSync } = require('esbuild');

const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/portal/immigration/cases' });
for (const name of ['window', 'document', 'HTMLElement', 'Event', 'MouseEvent']) global[name] = dom.window[name];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
const React = require('react');
const { act } = React;
const { createRoot } = require('react-dom/client');

const built = buildSync({
    entryPoints: ['resources/js/pages/portal/immigration/Cases.jsx'], bundle: true, write: false,
    format: 'cjs', platform: 'node', jsx: 'automatic', alias: { '@': path.resolve('resources/js') },
    external: ['react', 'react-dom', 'lucide-react', '@inertiajs/react', 'sonner', '@/components/immigration/CaseFilesModal'],
}).outputFiles[0].text;
const empty = () => null;
const stagePosts = [];
const moduleFixture = new Module(path.resolve('case-list-order.cjs'), module);
moduleFixture.filename = path.resolve('case-list-order.cjs');
moduleFixture.paths = module.paths;
moduleFixture.require = (name) => {
    if (name === '@inertiajs/react') return {
        useRemember: React.useState, Head: empty, Link: ({ children, ...props }) => React.createElement('a', props, children),
        router: { post: (url, data, options) => { stagePosts.push({ url, data }); options.onSuccess(); } },
    };
    if (name === 'lucide-react') return new Proxy({}, { get: () => empty });
    if (name === 'sonner') return { toast: { success: empty } };
    if (name.startsWith('@/')) return { __esModule: true, default: empty, AvatarPhoto: empty };
    return module.require(name);
};
moduleFixture._compile(built, moduleFixture.filename);

const records = [
    [1, 'Zulu Sample', 'urgent', 'Agreement Sent', 'Beta', 'France', '2026-12-03T01:00:00+13:00'],
    [2, 'Alpha Marker', null, 'For Agreement & Invoice', 'Alpha', 'New Zealand', '2026-08-13T03:00:00Z'],
    [3, 'Bravo Marker', 'high', 'Visa Lodged', 'Zeta', 'Canada', '2026-09-03T04:00:00Z'],
    [4, 'Echo Sample', 'low', 'Agreement Signed', 'Delta', 'Denmark', '2026-12-02T13:00:00Z'],
    [5, 'Delta Sample', 'urgent', 'Visa Lodged', 'Gamma', 'Australia', '2026-08-06T06:00:00Z'],
    [6, 'Charlie Sample', 'medium', 'Request to Lodge', 'Epsilon', 'Belgium', '2026-11-05T05:00:00Z'],
].map(([id, name, immigration_priority, immigration_stage, inz_visa_type, country, updated_at]) => ({
    id, name, immigration_priority, immigration_stage, inz_visa_type, country, updated_at, avatar_url: '/photo/' + id,
}));
const stages = [
    'For Assessment', 'Endorsed', 'For Agreement & Invoice', 'Agreement Sent',
    'Agreement Signed', 'Invoice Paid', 'Request to Lodge', 'Visa Lodged',
];
const orderedIds = () => [...document.querySelectorAll('tbody tr a[href$="/profile"]')]
    .map((link) => Number(link.getAttribute('href').split('/').at(-2)));
const header = (label) => [...document.querySelectorAll('thead button')].find((item) => item.textContent.trim() === label);
const clickHeader = (label) => act(async () => header(label).click());
const tab = (label) => act(async () =>
    [...document.querySelectorAll('button')].find((item) => item.firstElementChild?.textContent === label).click()
);
const searchFor = (value) => act(async () => {
    const input = document.querySelector('input[placeholder^="Search by name"]');
    Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set.call(input, value);
    input.dispatchEvent(new Event('input', { bubbles: true }));
});
const root = createRoot(document.getElementById('root'));

(async () => {
    const Cases = moduleFixture.exports.default;
    await act(async () => root.render(React.createElement(Cases, {
        cases: records, stages, canManageCaseArchive: true, archivedCaseCount: 4,
    })));

    assert.equal(document.querySelectorAll('tbody img[loading="lazy"][src^="/photo/"]').length, records.length);
    assert.deepEqual(orderedIds(), [1, 5, 3, 6, 4, 2], 'Initial priority order stays in place until a column is selected');
    assert.equal(document.querySelector('[aria-sort]'), null);
    assert.match(document.querySelector('a[href="/portal/immigration/cases/archived"]').textContent, /Archived Cases\s*4/);

    const sorts = [
        ['Case', 'ascending', [2, 3, 6, 5, 4, 1], [1, 4, 5, 6, 3, 2]],
        ['Stage', 'ascending', [2, 1, 4, 6, 3, 5], [3, 5, 6, 4, 1, 2]],
        ['Visa', 'ascending', [2, 1, 4, 6, 5, 3], [3, 5, 6, 4, 1, 2]],
        ['Country', 'ascending', [5, 6, 3, 4, 1, 2], [2, 1, 4, 3, 6, 5]],
        // The two December timestamps have different offsets; compare instants.
        ['Updated', 'descending', [4, 1, 6, 3, 2, 5], [5, 2, 3, 6, 1, 4]],
    ];
    for (const [label, direction, first, reverse] of sorts) {
        await clickHeader(label);
        assert.deepEqual(orderedIds(), first, label + ' first direction');
        assert.equal(header(label).closest('th').getAttribute('aria-sort'), direction);
        await clickHeader(label);
        assert.deepEqual(orderedIds(), reverse, label + ' reverse');
    }

    await clickHeader('Stage');
    await tab('Advisers');
    assert.deepEqual(orderedIds(), [2, 1, 4, 6], 'A pinned adviser stage must follow the selected stage sort');
    await tab('All Assessments');
    await clickHeader('Stage');
    await searchFor('Marker');
    assert.deepEqual(orderedIds(), [3, 2], 'The search keeps the selected sort direction');
    await searchFor('');
    assert.deepEqual(orderedIds(), [3, 5, 6, 4, 1, 2]);

    for (const stage of ['Agreement Sent', 'Visa Lodged']) {
        const trigger = [...document.querySelectorAll('tbody button')].find((button) => button.textContent.trim() === stage);
        assert.ok(trigger);
        await act(async () => trigger.click());
        const options = [...document.querySelectorAll('[role=listbox] button')].map((button) => button.textContent.trim());
        assert.deepEqual(options.slice(0, 6), stages.slice(0, 6));
        await act(async () => trigger.click());
    }

    const trigger = [...document.querySelectorAll('tbody button')].find((button) => button.textContent.trim() === 'Agreement Sent');
    const selectStage = async (label) => {
        await act(async () => trigger.click());
        const item = [...document.querySelectorAll('[role=listbox] button')].find((button) => button.textContent.trim() === label);
        await act(async () => item.click());
        return document.querySelector('[role=dialog]');
    };
    const submitButton = (dialog, stage) => [...dialog.querySelectorAll('button')].find((button) => button.textContent.trim() === 'Move to ' + stage);
    for (const [label, notify] of [['Send Email', true], ['Do Not Send Email', false]]) {
        const dialog = await selectStage('Visa Lodged');
        const submit = submitButton(dialog, 'Visa Lodged');
        assert.equal(submit.disabled, true, 'Visa Lodged requires an explicit email choice');
        const option = [...dialog.querySelectorAll('label')].find((item) => item.textContent.trim() === label);
        await act(async () => option.querySelector('input').click());
        assert.equal(submit.disabled, false);
        await act(async () => submit.click());
        assert.deepEqual(stagePosts.at(-1), { url: '/portal/immigration/cases/1/stage', data: { immigration_stage: 'Visa Lodged', stage_note: '', notify } });
    }
    const requestDialog = await selectStage('Request to Lodge');
    assert.equal(requestDialog.querySelector('fieldset'), null);
    await act(async () => submitButton(requestDialog, 'Request to Lodge').click());
    assert.equal(Object.hasOwn(stagePosts.at(-1).data, 'notify'), false);

    // A late record must be searchable and sortable before it ever mounts.
    let observe;
    window.IntersectionObserver = class {
        constructor(callback) { observe = callback; }
        observe(target) { assert.ok(target); }
        disconnect() {}
    };
    const many = Array.from({ length: 123 }, (_, i) => ({
        ...records[0], id: i + 1, name: i === 0 ? 'Before everyone' : 'Sample ' + i,
        passport_number: 'TEST-' + (i + 1) + '-X',
    }));
    await act(async () => root.render(React.createElement(Cases, { key: 'many', cases: many, stages })));
    assert.deepEqual(orderedIds(), Array.from({ length: 40 }, (_, i) => 123 - i));
    await searchFor('TEST-1-X');
    assert.ok(orderedIds().includes(1));
    await searchFor('');
    await clickHeader('Case');
    assert.equal(orderedIds()[0], 1);
    const initial = orderedIds();
    await act(async () => observe([{ isIntersecting: true }]));
    assert.equal(orderedIds().length, 80);
    assert.deepEqual(orderedIds().slice(0, 40), initial);
    await act(async () => [...document.querySelectorAll('button')].find(button => button.textContent.includes('Show all 123')).click());
    assert.equal(new Set(orderedIds()).size, many.length);

    await act(async () => root.unmount());
    dom.window.close();
    console.log('List of Cases passed both directions for all five columns, stage menus, archive badge, and search/tab sorting.');
})().catch((error) => { console.error(error); process.exitCode = 1; });
