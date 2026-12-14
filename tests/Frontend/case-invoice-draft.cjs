const assert = require('node:assert/strict');
const path = require('node:path');
const Module = require('node:module');
const { JSDOM } = require('jsdom');
const { buildSync } = require('esbuild');
const React = require('react');
const { act } = React;
const { createRoot } = require('react-dom/client');

const dom = new JSDOM('<div id="root"></div>', { url: 'http://localhost' });
for (const key of ['window', 'document', 'HTMLElement', 'HTMLDialogElement', 'Event']) global[key] = dom.window[key];
global.IS_REACT_ACT_ENVIRONMENT = true;
// jsdom models the dialog state but does not implement its modal methods.
HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
HTMLElement.prototype.attachEvent = () => {};
HTMLElement.prototype.detachEvent = () => {};

const calls = [];
const caseId = 3;
const invoiceBase = '/admin/leads/3/invoice';
const draft = { draft_key: 'test-draft', revision: 'test-revision', lead_id: caseId, client_name: 'Test Client', total: 320 };
const review = { recipient: 'client@example.test', number: 'INV-0150', pdf_url: '/review.pdf', review: 'review-token' };
const axios = {
    async post(url, data) {
        calls.push({ method: 'post', url, data });
        if (url.endsWith('/generate')) {
            const { draft_key, revision, ...options } = data;
            Object.assign(draft, { options });
            return { data: { ...draft } };
        }
        return { data: {} };
    },
    async get(url) {
        calls.push({ method: 'get', url });
        return { data: review };
    },
};
const compiled = buildSync({
    entryPoints: ['resources/js/pages/portal/immigration/Invoice.jsx'], bundle: true, write: false,
    format: 'cjs', platform: 'node', jsx: 'automatic',
    external: ['react', 'react-dom', '@/*', '@inertiajs/react', 'axios', 'sonner', 'lucide-react'],
}).outputFiles[0].text;
const component = new Module(path.resolve('invoice-draft-test.cjs'), module);
const empty = () => null;
component.require = (name) => {
    if (name === '@inertiajs/react') return {
        Head: empty, Link: empty, router: {
            reload: () => {},
            delete: (url, options) => {
                calls.push({ method: 'delete', url, data: options.data });
                options.onFinish();
            },
        },
    };
    if (name === 'lucide-react') return new Proxy({}, { get: () => empty });
    if (name === 'sonner') return { toast: { success: () => {}, error: (message) => assert.fail(message) } };
    if (name === 'axios') return axios;
    if (name.startsWith('@/')) return { __esModule: true, default: empty, AvatarPhoto: empty };
    return module.require(name);
};
component.filename = path.resolve('invoice-draft-test.cjs');
component.paths = module.paths;
component._compile(compiled, component.filename);

const Page = component.exports.default;
const root = createRoot(document.getElementById('root'));
const cases = [{ id: caseId, name: 'Test Client', professional_fees: 300, inz_application_fee: 20 }];
const render = (drafts = [], props = {}) => act(async () => root.render(
    React.createElement(Page, { cases, drafts, nextNumber: 'INV-0150', ...props }),
));
const button = (name) => [...document.querySelectorAll('button')].find((item) => item.textContent.trim() === name);
const click = (name) => act(async () => {
    const item = button(name);
    assert.ok(item && !item.disabled, 'Expected enabled button ' + name);
    item.click();
});
const loadFrame = (title) => act(async () => {
    const iframe = document.querySelector('iframe[title="' + title + '"]');
    assert.ok(iframe);
    iframe.dispatchEvent(new Event('load'));
});
const sends = () => calls.filter(({ url }) => url.endsWith('/send'));

(async () => {
    await render();
    await click('New');
    await click('Test Client · No visa');
    assert.ok(button('Save as Draft').disabled);
    await click('Generate invoice');
    assert.deepEqual(calls, []);
    await loadFrame('Invoice preview');
    await click('Save as Draft');
    assert.equal(calls[0].url, invoiceBase + '/generate');
    assert.deepEqual(sends(), []);
    await click('Close');
    await render([draft]);
    await click('Open draft');
    assert.equal(document.querySelector('input[value="INV-0150"]').value, 'INV-0150');
    await click('Verify & Email');
    assert.match(document.querySelector('dialog').textContent, /client@example.test/);
    assert.ok(button('Confirm & Email').disabled);
    await loadFrame('Invoice PDF to email');
    await click('Cancel');
    assert.deepEqual(sends(), []);
    await click('Verify & Email');
    await loadFrame('Invoice PDF to email');
    await click('Confirm & Email');
    assert.deepEqual(sends(), [{ method: 'post', url: invoiceBase + '/drafts/test-draft/send', data: { review: 'review-token' } }]);
    await render([draft], { financeWorkspace: true });
    assert.equal(button('Delete draft'), undefined);
    await render([draft], { financeWorkspace: true, canDeleteInvoiceDrafts: true });
    window.confirm = () => false;
    await click('Delete draft');
    assert.equal(calls.some(({ method }) => method === 'delete'), false);
    window.confirm = (message) => {
        assert.match(message, /INV-0150/);
        return true;
    };
    await click('Delete draft');
    assert.deepEqual(calls.at(-1), {
        method: 'delete', url: '/portal/finance/invoice/drafts/3/test-draft', data: { revision: 'test-revision' },
    });
    await act(async () => root.unmount());
    console.log('Case Invoice draft and review interactions passed.');
})().catch((error) => { console.error(error); process.exitCode = 1; });
