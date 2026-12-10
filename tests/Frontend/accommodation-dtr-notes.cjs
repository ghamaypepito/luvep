const assert = require('node:assert/strict');
const Module = require('node:module');
const { buildSync } = require('esbuild');
const { JSDOM } = require('jsdom');

const { window } = new JSDOM('<div id="root"></div>', { url: 'https://portal.test' });
global.window = window;
global.document = window.document;
Object.defineProperty(global, 'navigator', { value: window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
window.HTMLDialogElement.prototype.showModal = function () { this.open = true; };
window.HTMLDialogElement.prototype.close = function () { this.open = false; };

const React = require('react');
const { createRoot } = require('react-dom/client');
const { act } = React;
const compiled = buildSync({
    entryPoints: ['resources/js/pages/dtr/DtrNotes.jsx'],
    bundle: true, write: false, format: 'cjs', jsx: 'automatic', platform: 'node',
    external: ['react', 'react/jsx-runtime'],
}).outputFiles[0].text;
const loaded = new Module(__filename, module);
loaded.paths = module.paths;
loaded._compile(compiled, __filename);
const DtrNotes = loaded.exports.default;
const root = createRoot(document.getElementById('root'));
const date = '2026-12-08';
const saved = [];
const requests = [];
window.axios = { post: async (url, data) => {
    requests.push({ url, data });
    return { data: { id: requests.length, title: data.title, body: data.body } };
} };

const render = canAdd => act(async () => root.render(React.createElement(DtrNotes, {
    date, notes: [...saved], remarks: 'Original remarks', canAdd, onSaved: note => saved.push(note),
})));
const click = label => act(async () => {
    const button = [...document.querySelectorAll('button')].find(node => (node.getAttribute('aria-label') ?? node.textContent.trim()) === label);
    assert.ok(button, label);
    button.click();
});
const fill = (selector, value) => act(async () => {
    const node = document.querySelector(selector);
    assert.ok(node, selector);
    Object.getOwnPropertyDescriptor(Object.getPrototypeOf(node), 'value').set.call(node, value);
    node.dispatchEvent(new window.Event('input', { bubbles: true }));
});

(async () => {
    await render(true);
    for (const title of ['Referral', 'Inspection']) {
        await click('Add note');
        await fill('dialog input', title);
        await fill('dialog textarea', 'First paragraph\n\nSecond paragraph');
        await act(async () => document.querySelector('dialog form').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true })));
        await render(true);
    }
    assert.equal(requests[0].url, '/portal/accommodation/dtr/notes');
    assert.equal(requests[0].data.work_date, date);
    assert.notEqual(requests[0].data.request_id, requests[1].data.request_id);
    assert.equal(document.querySelectorAll('li').length, 3);
    assert.match(document.querySelector('li').textContent, /First paragraph Second paragraph/);
    await render(false);
    assert.doesNotMatch(document.querySelector('section').textContent, /Add note/);
    await click('Referral');
    assert.equal(document.querySelector('dialog p').textContent, 'First paragraph\n\nSecond paragraph');
    assert.ok(document.querySelector('dialog p').classList.contains('whitespace-pre-wrap'));
    assert.equal(document.querySelector('dialog time').getAttribute('datetime'), date);
    await click('Close');
    await click('Existing remarks');
    assert.equal(document.querySelector('dialog p').textContent, 'Original remarks');
    await act(async () => root.unmount());
    window.close();
    console.log('Accommodation DTR notes passed: saving separate notes, opening past-day notes and preserving paragraphs and remarks.');
})().catch(error => { console.error(error); process.exitCode = 1; });
