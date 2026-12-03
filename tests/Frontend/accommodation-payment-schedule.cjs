const assert = require('node:assert/strict');
const Module = require('node:module');
const path = require('node:path');
const { buildSync } = require('esbuild');
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/portal/accommodation/payment-schedule' });
for (const key of ['window', 'document', 'Event']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
dom.window.HTMLDialogElement.prototype.showModal = function () { this.open = true; };

const React = require('react');
const { act } = React;
const { createRoot } = require('react-dom/client');
const requests = [];
const useForm = initial => {
    const [data, setData] = React.useState(initial);
    function submit(method, url, options) {
        requests.push({ method, url, data });
        options.onSuccess();
    }
    return {
        data, errors: {}, processing: false,
        setData: (key, value) => setData(previous => ({ ...previous, [key]: value })),
        post: (url, options) => submit('post', url, options),
        patch: (url, options) => submit('patch', url, options),
    };
};
const inertia = {
    Head: () => null, useForm,
    router: {
        delete(url, options) {
            requests.push({ method: 'delete', url, data: options.data });
            options.onFinish();
        },
    },
};
const output = buildSync({
    stdin: {
        contents: "export { default as Schedule } from './resources/js/pages/portal/accommodation/PaymentSchedule.jsx'; export { ConfirmHost } from './resources/js/components/ui/ConfirmDialog.jsx';",
        resolveDir: process.cwd(),
    },
    bundle: true, write: false, format: 'cjs', platform: 'node', jsx: 'automatic',
    alias: { '@': path.resolve('resources/js') },
    external: ['react', 'react/jsx-runtime', 'react-dom', 'lucide-react', 'sonner', '@inertiajs/react'],
}).outputFiles[0].text;
const loaded = new Module(path.resolve('payment-schedule-test.cjs'), module);
loaded.paths = module.paths;
loaded.require = name => name === '@inertiajs/react' ? inertia : module.require(name);
loaded._compile(output, loaded.id);

const { Schedule, ConfirmHost } = loaded.exports;
const root = createRoot(document.getElementById('root'));
const entry = { id: 1, address: '1 Test Rd', manager_email: 'test@example.com', payment_schedule: 'Legacy schedule', version: 'a'.repeat(64) };
const props = {
    properties: [entry],
    availableProperties: [{ id: 2, address: '2 Test Rd' }],
    scheduleOptions: ['Every Friday'],
};
const button = name => [...document.querySelectorAll('button')].find(node => (node.getAttribute('aria-label') || node.textContent).trim() === name);
const click = name => act(async () => { assert.ok(button(name), name); button(name).click(); });
const form = () => document.querySelector('form');
const submit = () => act(async () => form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));

async function run() {
    const render = canManage => act(async () => root.render(React.createElement(React.Fragment, null,
        React.createElement(Schedule, { ...props, canManage }),
        React.createElement(ConfirmHost),
    )));
    await render(false);
    assert.match(document.querySelector('tbody').textContent, /test@example.com/);
    for (const name of ['Add entry', 'Edit entry for 1 Test Rd', 'Delete entry for 1 Test Rd']) assert.equal(button(name), undefined);

    await render(true);
    await click('Add entry');
    const property = form().querySelector('select');
    assert.deepEqual([...property.options].map(option => option.text), ['Choose a property', '2 Test Rd']);
    await act(async () => {
        property.value = '2';
        property.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await submit();
    assert.equal(requests[0].method, 'post');
    assert.equal(requests[0].data.property_id, '2');

    await click('Edit entry for 1 Test Rd');
    assert.equal(form().querySelector('input[type=email]').value, 'test@example.com');
    assert.equal(form().querySelector('select').value, 'Legacy schedule');
    await submit();
    assert.equal(requests[1].method, 'patch');
    assert.equal(requests[1].data.version, entry.version);

    await click('Delete entry for 1 Test Rd');
    assert.match(document.querySelector('[aria-modal=true]').textContent, /The property will remain/);
    assert.equal(requests.length, 2);
    await click('Cancel');
    assert.equal(requests.length, 2);
    await click('Delete entry for 1 Test Rd');
    await click('Delete entry');
    assert.deepEqual(requests[2], {
        method: 'delete', url: '/portal/accommodation/payment-schedule/1',
        data: { confirmed: true, version: entry.version },
    });
    await act(async () => root.unmount());
    dom.window.close();
    console.log('PM Payment Schedule React checks passed: read-only view, Add and Edit, legacy option, cancel and confirmed Delete.');
}

run().catch(error => { console.error(error); process.exitCode = 1; });
