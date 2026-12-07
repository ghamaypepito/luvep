const assert = require('node:assert/strict');
const { buildSync } = require('esbuild');
const { JSDOM } = require('jsdom');
const Module = require('node:module');
const path = require('node:path');

const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test' });
Object.assign(global, { window: dom.window, document: dom.window.document, Event: dom.window.Event });
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;

const React = require('react');
const { createRoot } = require('react-dom/client');
const inertia = { Head: () => null, usePage: () => ({ props: { auth: { user: { id: 1 } } } }) };
const file = path.resolve('resources/js/pages/portal/accommodation/Calendar.jsx');
const compiled = buildSync({
    entryPoints: [file], bundle: true, write: false, format: 'cjs', platform: 'node', jsx: 'automatic',
    alias: { '@': path.resolve('resources/js') },
    external: ['react', 'react/jsx-runtime', '@inertiajs/react', 'lucide-react', 'sonner'],
}).outputFiles[0].text;
const page = new Module(file, module);
page.paths = module.paths;
page.require = name => name === '@inertiajs/react' ? inertia : module.require(name);
page._compile(compiled, file);

const properties = [{ id: 1, address: '29 Vazey Way' }, { id: 2, address: '31 Vazey Way' }];
const inspection = {
    id: 'custom-1', source_type: 'custom', source_id: 1, title: 'Inspections',
    starts_at: '2026-12-13T21:00:00+00:00', ends_at: '2026-12-14T01:30:00+00:00',
    properties, meta: { created_by_user_id: 1 },
};
let saved = false;
let payload;
window.axios = {
    get: async () => ({ data: saved ? [inspection] : [] }),
    post: async (_url, data) => { payload = data; saved = true; return { data: inspection }; },
};
const root = createRoot(document.getElementById('root'));
const button = name => [...document.querySelectorAll('button')].find(element => element.textContent.trim() === name);
const click = target => React.act(async () => target.click());
const input = name => [...document.querySelectorAll('form label')].find(label => label.textContent.trim() === name).querySelector('input');

async function fill(name, value) {
    const element = input(name);
    await React.act(async () => {
        Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set.call(element, value);
        element.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

(async () => {
    await React.act(async () => root.render(React.createElement(page.exports.default, { properties })));
    await click(button('agenda'));
    await click(button('Add event'));
    assert.equal(document.querySelectorAll('form input[type="time"]').length, 2);
    await click(input('All day'));
    assert.equal(document.querySelectorAll('form input[type="time"]').length, 0);
    assert.equal(document.querySelectorAll('form input[type="date"]').length, 2);
    await click(input('All day'));
    await fill('Start date', '2026-12-14');
    await fill('Start time', '10:00');
    await fill('End date', '2026-12-14');
    await fill('End time', '14:30');
    await click(document.querySelector('form summary'));
    await click(input('29 Vazey Way'));
    await click(input('31 Vazey Way'));
    assert.match(document.querySelector('form summary').textContent, /2 properties selected/);
    await React.act(async () => document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.deepEqual(payload.property_ids, [1, 2]);
    assert.equal(payload.starts_at, '2026-12-14T10:00');
    assert.equal(payload.ends_at, '2026-12-14T14:30');
    assert.equal(payload.time_zone, 'Pacific/Auckland');
    const eventButton = [...document.querySelectorAll('button')].find(element => element.textContent.includes('Inspections'));
    await click(eventButton);
    assert.match(document.body.textContent, /10:00 am – 2:30 pm NZ time/);
    for (const property of properties) {
        assert.ok([...document.querySelectorAll('li')].some(element => element.textContent === property.address));
    }
    await click(button('Edit'));
    assert.equal(input('Start time').value, '10:00');
    assert.equal(input('End time').value, '14:30');
    assert.equal(input('29 Vazey Way').checked, true);
    await React.act(async () => root.unmount());
    dom.window.close();
    console.log('Accommodation Calendar passed: separate fields, all-day toggle, two-property save, NZ time display and edit.');
})().catch(error => { console.error(error); process.exitCode = 1; });
