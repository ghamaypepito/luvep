const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const Module = require('node:module');
const { transformSync } = require('esbuild');
const { JSDOM } = require('jsdom');
process.env.TZ = 'Asia/Manila';
const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/portal/education/leads' });
for (const key of ['window', 'document', 'HTMLElement', 'Event', 'MouseEvent']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
const React = require('react');
const { act } = React;
const { createRoot } = require('react-dom/client');
const requests = [];
const Empty = () => null;
const inertia = { Head: Empty, Link: ({ children, ...props }) => React.createElement('a', props, children),
    usePage: () => ({ props: { auth: { user: { role: 'education' } } } }),
    router: new Proxy({}, { get: () => (...args) => requests.push(args) }) };
const file = path.resolve('resources/js/pages/portal/sales/Leads.jsx');
// Render the actual page and inline filters; isolate unrelated external widgets.
const loaded = new Module(file, module); loaded.filename = file; loaded.paths = module.paths;
loaded.require = name => {
    if (name === '@inertiajs/react') return inertia;
    if (name === 'lucide-react') return new Proxy({}, { get: () => Empty });
    if (name === '@/utils/priority') return { priorityRank: () => 0, priorityRing: () => '' };
    if (name === 'sonner') return { toast: { success() {}, error() {} } };
    if (name.startsWith('@/') || name.startsWith('@dnd-kit/')) return { __esModule: true, default: Empty,
        AvatarPhoto: ({ children }) => children, PathwayDialog: Empty, NotePrograms: Empty };
    return module.require(name);
};
loaded._compile(transformSync(fs.readFileSync(file, 'utf8'), { loader: 'jsx', format: 'cjs', jsx: 'automatic' }).code, file);
const Page = loaded.exports.default;
const root = createRoot(document.getElementById('root'));
const statuses = ['New Leads', 'Contact Attempted', 'Qualified', 'Booked Consultation', 'Consultancy Agreement', 'Visa Process'];
const timestamps = ['2026-11-19T15:59:59Z', '2026-11-19T16:00:00Z', '2026-11-20T15:59:59Z',
    '2026-11-20T16:00:00Z', '2026-11-22T12:00:00Z', null];
const leads = statuses.map((status, i) => ({ id: i + 1, name: `Synthetic ${i + 1}`, status, updated_at: timestamps[i] }));
const original = JSON.stringify(leads);
const button = text => [...document.querySelectorAll('button')].find(b => b.textContent.trim() === text);
const render = portal => act(async () => root.render(React.createElement(Page, { key: portal, portal, leads, statuses })));
const setDate = (name, value) => act(async () => {
    const input = document.querySelector(`input[aria-label="Updated ${name}"]`);
    Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set.call(input, value);
    input.dispatchEvent(new Event('input', { bubbles: true }));
});
const rowCount = () => document.querySelectorAll('tbody tr').length;
(async () => {
    await render('education');
    for (const label of ['All', ...statuses.slice(0, 4)]) assert.ok(button(label), `${label} remains available`);
    const filterRow = button('All').parentElement;
    for (const label of statuses.slice(4)) assert.equal([...filterRow.querySelectorAll('button')].some(b => b.textContent === label), false);
    assert.equal(document.querySelectorAll('tbody tr').length, 6, 'All existing stages remain visible in All');
    assert.match(document.querySelector('tbody').textContent, /Consultancy Agreement/);
    assert.match(document.querySelector('tbody').textContent, /Visa Process/);
    await act(async () => button('Qualified').click());
    assert.equal(document.querySelectorAll('tbody tr').length, 1, 'Remaining filters still work');
    assert.match(document.querySelector('tbody').textContent, /Synthetic 3/);
    await act(async () => button('All').click());
    assert.equal(document.querySelectorAll('tbody tr').length, 6);
    await act(async () => button('Filters').click());
    await setDate('from', '2026-11-20');
    assert.equal(rowCount(), 4, 'From alone includes dates from midnight onward');
    await setDate('to', '2026-11-20');
    assert.equal(rowCount(), 2, 'Both local-day boundaries are inclusive');
    assert.match(document.querySelector('tbody').textContent, /Synthetic 2/);
    assert.match(document.querySelector('tbody').textContent, /Synthetic 3/);
    await act(async () => button('Qualified').click());
    assert.equal(rowCount(), 1, 'Date range intersects the stage filter');
    await act(async () => button('All').click());
    await setDate('from', '');
    assert.equal(rowCount(), 3, 'To alone includes all recorded dates up to and including that day');
    await setDate('from', '2026-11-21');
    assert.match(document.querySelector('[role=alert]').textContent, /on or after/);
    await act(async () => button('Clear all').click());
    assert.equal(rowCount(), 6);
    assert.equal(document.querySelector('input[aria-label="Updated from"]').value, '');
    assert.equal(document.querySelector('input[aria-label="Updated to"]').value, '');
    for (const portal of ['sales', 'admin', 'immigration', 'agent']) {
        await render(portal);
        const row = document.querySelector('[aria-label="Filter by stage"]');
        const stage = name => [...row.querySelectorAll('button')].find(b => b.firstChild.textContent === name);
        for (const label of ['All', ...statuses]) assert.ok(stage(label), `${portal} retains ${label}`);
        if (portal === 'admin') {
            assert.equal(stage('All').querySelector('strong').textContent, '6');
            await act(async () => stage('Qualified').click());
            assert.equal(rowCount(), 1);
            assert.equal(stage('Qualified').getAttribute('aria-pressed'), 'true');
            assert.equal(stage('All').querySelector('strong').textContent, '6');
            await act(async () => stage('All').click());
        } else assert.equal(row.querySelector('strong'), null);
        await act(async () => button('Filters').click());
        assert.equal(document.querySelector('input[type=date]'), null, `${portal} has no Education date filter`);
    }
    assert.equal(JSON.stringify(leads), original, 'No input records or statuses are modified');
    assert.equal(requests.length, 0, 'Filtering does not submit writes or navigation');
    await act(async () => root.unmount());
    console.log('Education Leads: date boundaries, open-ended ranges, combined stages, clear all, and other portal isolation passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
