const assert = require('node:assert/strict');
const path = require('node:path');
const Module = require('node:module');
const { transformSync } = require('esbuild');
const { readFileSync } = require('node:fs');
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<div id="root"></div>');
for (const key of ['window', 'document', 'HTMLElement', 'Event']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;

const React = require('react');
const { act } = React;
const { createRoot } = require('react-dom/client');

function component(name, inertia) {
    const filename = path.resolve('resources/js/components/immigration', `${name}.jsx`);
    const mod = new Module(filename, module);
    mod.paths = Module._nodeModulePaths(process.cwd());
    mod.require = (id) => id === '@inertiajs/react' ? inertia : require(id);
    mod._compile(transformSync(readFileSync(filename, 'utf8'), { loader: 'jsx', jsx: 'automatic', format: 'cjs' }).code, filename);
    return mod.exports.default;
}

async function main() {
    let request;
    const form = component('LeadFollowUpForm', {
        useForm(defaults) {
            const [data, set] = React.useState(defaults);
            return {
                data, setData: (key, value) => set({ ...data, [key]: value }),
                post: (url, options) => { request = { url, data }; options.onSuccess(); },
                patch: (url, options) => { request = { url, data }; options.onSuccess(); },
                reset: () => set(defaults), errors: {}, processing: false,
            };
        },
    });
    const root = createRoot(document.getElementById('root'));
    await act(async () => root.render(React.createElement(form, {
        leadId: 42,
        options: { days: [1, 4, 7], channels: { whatsapp: 'WhatsApp' }, activities: { follow_up: 'Follow-up made' }, today: '2026-12-07' },
    })));
    assert.deepEqual([...document.querySelector('[name="day"]').options].map((option) => option.value), ['', '1', '4', '7']);
    for (const [name, value] of Object.entries({ day: '4', channel: 'whatsapp', activity: 'follow_up' })) {
        await act(async () => {
            const select = document.querySelector(`[name="${name}"]`);
            select.value = value;
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }
    await act(async () => document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.deepEqual(request, {
        url: '/portal/immigration/leads/42/follow-up',
        data: { day: '4', channel: 'whatsapp', activity: 'follow_up', date: '2026-12-07', details: '' },
    });
    assert.equal(document.querySelector('[name="day"]').value, '');

    let closed = false;
    await act(async () => root.render(React.createElement(form, {
        key: 'existing-note', leadId: 42, noteId: 7,
        options: { days: [1, 4, 7], channels: { whatsapp: 'WhatsApp' }, activities: { response: 'Response received' }, today: '2026-12-07' },
        onClose: () => { closed = true; },
    })));
    assert.equal(document.querySelector('[name="date"]').value, '');
    assert.equal(document.querySelector('[name="details"]'), null);
    for (const [name, value] of Object.entries({ day: '7', channel: 'whatsapp', activity: 'response', date: '2026-12-06' })) {
        await act(async () => {
            const field = document.querySelector(`[name="${name}"]`);
            Object.getOwnPropertyDescriptor(Object.getPrototypeOf(field), 'value').set.call(field, value);
            field.dispatchEvent(new Event(field.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
        });
    }
    await act(async () => document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.deepEqual(request, {
        url: '/portal/immigration/leads/42/notes/7/follow-up',
        data: { day: '7', channel: 'whatsapp', activity: 'response', date: '2026-12-06', details: '' },
    });
    assert.equal(closed, true);

    const report = component('LeadFollowUpReport', { Link: 'a' });
    await act(async () => root.render(React.createElement(report, {
        report: {
            leadsContacted: 1, followUpsMade: 1, responsesReceived: 0,
            entries: [{ id: 1, leadId: 42, leadName: 'Synthetic lead', status: 'Contact Attempted', date: '2026-12-07', day: 4, channel: 'WhatsApp', activity: 'Follow-up made', details: 'Offered a time.' }],
        },
    })));
    assert.deepEqual([...document.querySelectorAll('dd')].map((node) => node.textContent), ['1', '1', '0']);
    assert.equal(document.querySelector('a').getAttribute('href'), '/portal/immigration/leads/42');
    assert.match(document.querySelector('tbody').textContent, /Day 4.*WhatsApp.*Contact Attempted.*Offered a time/);
    await act(async () => root.unmount());
    console.log('Immigration follow-up form and report passed.');
}

main().catch((error) => { console.error(error); process.exitCode = 1; });
