const assert = require('node:assert/strict');
const path = require('node:path');
const Module = require('node:module');
const { JSDOM } = require('jsdom');
const { buildSync } = require('esbuild');
const React = require('react');
const { act } = React;
const { createRoot } = require('react-dom/client');

const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/portal/accommodation/properties/15' });
for (const key of ['window', 'document', 'Event', 'FormData']) global[key] = dom.window[key];
global.IS_REACT_ACT_ENVIRONMENT = true;
const base = '/portal/accommodation/properties/15/details';
const statuses = {
    awaiting_documents: 'Awaiting documents', ready_for_review: 'Ready for review',
    follow_up_required: 'Follow-up required', reviewed: 'Reviewed',
};
const calls = [];
const fixture = {
    documentCategories: { assessment_report: 'Assessment report' },
    safetyCategories: { smoke_alarm_check: 'Smoke alarm check' },
    reviewStatuses: statuses,
    localDate: '2026-12-03',
    documents: [{ id: 6, category: 'assessment_report', name: 'Healthy Homes.pdf' }],
    safety: [{ id: 4, category: 'smoke_alarm_check', recorded_on: '2026-12-01', title: 'Alarm checked', details: 'Working.' }],
    reviews: [{ id: 7, status: 'follow_up_required', checked_on: '2026-12-01', staff_name: 'Reviewer', follow_up: 'Collect statement.' }],
};
const http = {
    async get(url) {
        calls.push(url);
        return { data: fixture };
    },
    async post(url, payload) {
        calls.push({ url, payload });
        if (payload.follow_up) {
            throw { response: { data: { errors: { follow_up: ['Clear outstanding follow-up before marking Reviewed.'] } } } };
        }
        return { data: { ...fixture.reviews[0], id: 8, status: payload.status, follow_up: null } };
    },
};
const empty = () => null;
const compiled = buildSync({
    entryPoints: ['resources/js/pages/portal/accommodation/PropertyDetail.jsx'], bundle: true, write: false,
    format: 'cjs', platform: 'node', jsx: 'automatic', alias: { '@': path.resolve('resources/js') },
    external: ['react', 'react/jsx-runtime', 'lucide-react', '@inertiajs/react', 'axios', 'sonner'],
}).outputFiles[0].text;
const loaded = new Module(path.resolve('property-records-test.cjs'), module);
loaded.filename = path.resolve('property-records-test.cjs');
loaded.paths = module.paths;
loaded.require = (name) => {
    if (name === 'axios') return http;
    if (name === '@inertiajs/react') return { Head: empty, Link: ({ children, ...props }) => React.createElement('a', props, children) };
    if (name === 'lucide-react') return new Proxy({}, { get: () => empty });
    if (name === 'sonner') return { toast: { success: () => {} } };
    return module.require(name);
};
loaded._compile(compiled, loaded.filename);

const Page = loaded.exports.default;
const root = createRoot(document.getElementById('root'));
const property = { id: 15, name: 'Test Property', is_active: true };
const buttons = () => [...document.querySelectorAll('button')];
const button = (text) => buttons().find((node) => node.textContent.trim() === text);
const click = (text) => act(async () => button(text).click());
const submit = (form) => act(async () => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));

(async () => {
    await act(async () => root.render(React.createElement(Page, { property, canViewPropertyRecords: true })));
    const tabs = buttons().filter((node) => ['Overview', 'Tenants', 'Activity', 'Property Details'].includes(node.textContent.trim()));
    assert.deepEqual(tabs.map((node) => node.textContent.trim()), ['Overview', 'Tenants', 'Activity', 'Property Details']);
    assert.equal(calls.length, 0, 'Opening Overview must not fetch private property records.');
    await click('Property Details');
    assert.deepEqual(calls, [base]);
    assert.deepEqual([...document.querySelectorAll('section h2')].map((node) => node.textContent), [
        'Healthy Homes Documents', 'Safety Records', 'Review & Follow-Up',
    ]);
    assert.equal(document.querySelector('a[aria-label="Open Healthy Homes.pdf"]').getAttribute('href'), base + '/documents/6');
    assert.match(document.body.textContent, /Alarm checked/);
    assert.match(document.body.textContent, /Checked by Reviewer/);
    const form = button('Save review update').closest('form');
    const select = form.querySelector('[name=status]');
    await act(async () => {
        select.value = 'reviewed';
        select.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await submit(form);
    assert.equal(document.querySelector('[role=alert]').textContent, 'Clear outstanding follow-up before marking Reviewed.');
    const followUp = form.querySelector('[name=follow_up]');
    followUp.value = '';
    await submit(form);
    assert.equal(calls.at(-1).url, base + '/reviews');
    assert.equal(calls.at(-1).payload.review_id, 7);
    assert.match(document.body.textContent, /Current status Reviewed/);
    await click('Activity');
    assert.equal(document.querySelector('a[aria-label="Open Healthy Homes.pdf"]'), null);
    await act(async () => root.unmount());
    dom.window.close();
    console.log('Property Details tab, private document link, safety records, and review save interactions passed.');
})().catch((error) => { console.error(error); process.exitCode = 1; });
