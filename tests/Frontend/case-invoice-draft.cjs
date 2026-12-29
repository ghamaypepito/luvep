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
const openInvoiceActions = (number) => act(async () => {
    const trigger = document.querySelector(`button[aria-label="Actions for ${number}"]`);
    assert.ok(trigger, `Expected an actions menu for ${number}`);
    trigger.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true }));
    trigger.click();
});
const invoiceMenu = () => document.querySelector('[role="menu"]');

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

    const current = { id: 15, number: 'INV-0150', issued: true, view_url: '/documents/15?inline=1', download_url: '/documents/15' };
    const previous = { id: 12, number: 'INV-0149', issued: true, superseded: true, view_url: '/documents/12?inline=1', download_url: '/documents/12' };
    const generated = [{ case_id: caseId, case_name: 'Test Client', invoices: [current, previous] }];
    await render([], { generated, canVoidCaseInvoices: true });
    assert.equal(document.querySelector('tbody a[href^="/documents/"]'), null);
    await openInvoiceActions(previous.number);
    assert.deepEqual([...invoiceMenu().querySelectorAll('a')].map((link) => link.getAttribute('href')), [previous.view_url, previous.download_url]);
    assert.equal(button('Remove invoice'), undefined, 'Superseded invoices cannot be removed');
    await openInvoiceActions(current.number);
    const [view, download] = invoiceMenu().querySelectorAll('a');
    assert.equal(view.textContent.trim(), 'View invoice');
    assert.equal(view.getAttribute('href'), current.view_url);
    assert.equal(view.target, '_blank');
    assert.equal(download.textContent.trim(), 'Download invoice');
    assert.equal(download.getAttribute('href'), current.download_url);
    assert.equal(download.target, '');

    const countBeforeCancel = calls.length;
    window.confirm = () => false;
    await click('Remove invoice');
    assert.equal(calls.length, countBeforeCancel);
    assert.equal(invoiceMenu(), null);
    await openInvoiceActions(current.number);
    window.confirm = (message) => {
        assert.match(message, /INV-0150.*void its linked Finance receivable/);
        return true;
    };
    await click('Remove invoice');
    assert.deepEqual(calls.at(-1), {
        method: 'delete', url: `${invoiceBase}/documents/15`, data: { invoice_number: current.number },
    });

    for (const props of [{ canVoidCaseInvoices: false }, { financeWorkspace: true, canVoidCaseInvoices: true }]) {
        await render([], { generated, ...props });
        await openInvoiceActions(current.number);
        assert.equal(button('Remove invoice'), undefined);
        await openInvoiceActions(current.number);
    }
    await act(async () => root.unmount());
    console.log('Case Invoice drafts, review, and per-invoice menu interactions passed.');
})().catch((error) => { console.error(error); process.exitCode = 1; });
