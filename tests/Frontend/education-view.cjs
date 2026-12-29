const assert = require('node:assert/strict');
const { test } = require('node:test');
const path = require('node:path');
const Module = require('node:module');
const { buildSync } = require('esbuild');
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/portal/education/dashboard' });
for (const key of ['window', 'document', 'localStorage', 'HTMLElement', 'Event']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
const React = require('react');
const { act, createElement: h } = React;
const { createRoot } = require('react-dom/client');

const bundle = buildSync({
    stdin: { contents: `
        export { default as Layout } from "./resources/js/components/layout/EducationLayout";
        export { default as Dashboard } from "./resources/js/pages/portal/education/Dashboard";
    `, resolveDir: process.cwd() },
    bundle: true, write: false, format: 'cjs', platform: 'node', jsx: 'automatic',
    alias: { '@inertiajs/react': path.resolve('tests/Frontend/helpers/ep-inertia.cjs') },
    external: ['react', 'react-dom', 'lucide-react', '@/components/*', './UnifiedCrmIntro', '../admin/UserViewControls', '../hr/*'],
    loader: { '.css': 'empty' },
});
const mod = new Module(path.resolve('tests/Frontend/education-view-bundle.cjs'), module);
mod.paths = module.paths;
mod.require = id => {
    if (id === '../admin/UserViewControls') return { UserViewButton: () => null };
    if (id === '@/components/ui/Avatar') return { AvatarPhoto: ({children}) => children };
    if (id.startsWith('@/components/') || id.startsWith('../hr/') || id === './UnifiedCrmIntro') return () => null;
    return require(id);
};
mod._compile(bundle.outputFiles[0].text, mod.id);
const { Layout, Dashboard } = mod.exports;

test('Education view preserves drafts, navigation, totals and account-specific preferences', () => {
    const root = createRoot(document.getElementById('root'));
    const render = (id, role, modules) => {
        global.__epTestPage = { url: '/portal/education/dashboard', props: {
            auth: { user: { id, name: 'Test Staff', role }, modules, ai_enabled: false },
        } };
        act(() => root.render(h(Layout, { key: id }, h('input', { name: 'draft' }), h(Dashboard, {
            programStats: { total: 127 }, studentStats: { total_with_plan: 71, qualified: 22, enrolled: 8 },
        }))));
    };
    const toggle = () => document.querySelector('[role=switch]');
    const links = () => [...document.querySelectorAll('aside a')].map(a => a.getAttribute('href'));
    render(1, 'education', ['program_verification.proposal']);
    const before = links();
    assert.ok(before.includes('/program-verification'));
    assert.ok(!before.includes('/consultancy-verification'));
    assert.ok(document.querySelector('main a[href="/portal/education/programs"]'));
    assert.deepEqual([...document.querySelectorAll('.edu-stats strong')].map(n => n.textContent), ['127','71','22','8']);
    const draft = document.querySelector('[name=draft]');
    draft.value = 'unsaved';
    act(() => toggle().click());
    assert.equal(document.querySelector('[name=draft]').value, 'unsaved');
    assert.deepEqual(links(), before);
    assert.equal(document.querySelector('.edu-overview'), null);
    assert.deepEqual([...document.querySelectorAll('main p.text-3xl')].map(n => n.textContent), ['127','71','22','8']);
    render(2, 'super_admin', []);
    assert.equal(toggle().getAttribute('aria-checked'), 'false');
    assert.ok(document.querySelector('main a[href="/admin/programs"]'));
    assert.ok(!links().includes('/program-verification'));
    render(1, 'education', []);
    assert.equal(toggle().getAttribute('aria-checked'), 'true');
    act(() => toggle().click());
    assert.ok(document.querySelector('.edu-overview'));
    act(() => root.unmount());
});
