const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const Module = require('node:module');
const { build } = require('esbuild');
const { JSDOM } = require('jsdom');
const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/admin/dashboard' });
for (const key of ['window', 'document', 'HTMLElement', 'Event', 'CustomEvent', 'MouseEvent', 'MutationObserver']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
global.IS_REACT_ACT_ENVIRONMENT = true;
const React = require('react');
const { act } = React;
const { createRoot } = require('react-dom/client');
(async () => {
const result = await build({
    stdin: { contents: `export {default as AdminLayout} from './resources/js/components/layout/AdminLayout.jsx'; export {default as AccommodationLayout} from './resources/js/components/layout/AccommodationLayout.jsx'; export {default as AffiliateAdminLayout} from './resources/js/components/layout/AffiliateAdminLayout.jsx';`, resolveDir: process.cwd(), loader: 'jsx' }, bundle: true, write: false, format: 'cjs', platform: 'node', jsx: 'automatic',
    external: ['react', 'react-dom', 'lucide-react'], loader: { '.css': 'empty' },
    alias: { '@': path.resolve('resources/js'), '@inertiajs/react': path.resolve('tests/Frontend/helpers/ep-inertia.cjs') },
    plugins: [{ name: 'unrelated-chrome', setup(build) {
        build.onResolve({ filter: /UserViewControls|ProfileMenu|PreviewBanner|ClockWidget|NotificationBell|GlobalSearchBar|RequestTicketButton|\/ui\/Avatar$/ }, args => ({ path: args.path, namespace: 'chrome' }));
        build.onLoad({ filter: /.*/, namespace: 'chrome' }, () => ({ contents: 'export default function Stub(){return null;} export const UserViewButton=Stub, AvatarPhoto=Stub;' }));
    } }],
});
const compiled = new Module(path.resolve('tests/Frontend/admin-menu-groups-bundle.cjs'));
compiled.filename = compiled.id;
compiled.paths = Module._nodeModulePaths(process.cwd());
compiled._compile(result.outputFiles[0].text, compiled.filename);
const {AdminLayout, AccommodationLayout, AffiliateAdminLayout} = compiled.exports;
let root;
async function render(url, role = 'admin', Layout = AdminLayout, affiliates = false) {
    global.__epTestPage = { url, props: { auth: { user: { id: 1, role }, modules: affiliates ? ['agents'] : ['accommodation_finance'], can_manage_affiliates: affiliates, home_url: role === 'accommodation' ? '/portal/accommodation/dashboard' : '/admin/dashboard', portals: [], ai_enabled: false }, hr: null } };
    root ||= createRoot(document.getElementById('root'));
    await act(async () => root.render(React.createElement(Layout, null, 'Page content')));
}
const sidebar = () => document.querySelector('.md-workspace-sidebar');
const button = name => [...sidebar().querySelectorAll('button')].find(el => el.textContent.trim() === name);
const expanded = name => button(name)?.getAttribute('aria-expanded');
const visible = href => [...sidebar().querySelectorAll('a')].some(el => el.getAttribute('href') === href && !el.closest('[inert]'));
test.afterEach(async () => { if (root) await act(async () => root.unmount()); root = null; });
test('admin portal links stay available without duplicate shortcuts', async () => {
    for (const role of ['admin', 'super_admin']) {
        await render('/admin/system-tickets', role);
        assert.equal(button('Immigration'), undefined);
        assert.equal(sidebar().querySelector('a[href="/portal/accommodation/rent-utilities"]'), null);
        if (expanded('Portals') !== 'true') await act(async () => button('Portals').click());
        for (const path of ['immigration', 'accommodation']) {
            assert.ok(visible('/portal/' + path + '/dashboard'));
        }
    }
});
test('Document Queue is a single Leads child with its own active state for both admin roles', async () => {
    for (const role of ['admin', 'super_admin']) {
        await render('/admin/media-drive', role);
        assert.equal(visible('/admin/document-queue'), false);
        await act(async () => button('Leads').click());
        assert.equal(visible('/admin/document-queue'), true);
        for (const href of ['/admin/document-queue', '/admin/leads', '/admin/leads/proposals-agreements']) {
            await render(href + '?page=2', role);
            assert.equal(expanded('Leads'), 'true');
            assert.equal(sidebar().querySelectorAll('a[href="/admin/document-queue"]').length, 1);
            assert.deepEqual([...sidebar().querySelectorAll('a[aria-current="page"]')].map(a => a.getAttribute('href')), [href]);
        }
    }
});
test('Marketing opens active Social and Email descendants and preserves a single open sibling branch', async () => {
    await render('/social/compose');
    assert.equal(expanded('Marketing'), 'true');
    assert.equal(expanded('Social'), 'true');
    assert.equal(visible('/social/compose'), true);
    for (const href of ['/admin/user-reviews', '/admin/video-testimonials', '/admin/promos', '/admin/facebook-live', '/admin/events']) assert.equal(visible(href), true, href);
    await act(async () => button('Email').click());
    assert.equal(expanded('Marketing'), 'true');
    assert.equal(expanded('Social'), 'false');
    assert.equal(expanded('Email'), 'true');
    assert.equal(visible('/admin/email/compose'), true);
    await act(async () => button('Task Manager').click());
    assert.equal(expanded('Marketing'), 'false');
    assert.equal(visible('/admin/tasks'), true);
    assert.equal(visible('/admin/my-task-calendar'), true);
    await render('/admin/email/compose');
    assert.equal(expanded('Marketing'), 'true');
    assert.equal(expanded('Email'), 'true');
    assert.equal(expanded('Task Manager'), 'false');
});
test('task and Settings pages reopen their groups for Admin and Super Admin', async () => {
    for (const role of ['admin', 'super_admin']) {
        await render('/admin/tasks', role);
        assert.equal(expanded('Task Manager'), 'true');
        assert.equal(visible('/admin/tasks'), true);
        await render('/admin/users', role);
        assert.equal(expanded('Settings'), 'true');
        assert.equal(visible('/admin/users'), true);
    }
});

test('delegated affiliate staff keep Accommodation tasks and get only the affiliate workspace links', async () => {
    await render('/portal/accommodation/dashboard', 'accommodation', AccommodationLayout, true);
    assert.equal(visible('/admin/agents'), true);
    assert.equal(visible('/portal/accommodation/tasks'), true);
    assert.equal(visible('/admin/tasks'), false);
    await render('/admin/agents', 'accommodation', AffiliateAdminLayout, true);
    assert.equal(visible('/admin/agents'), true);
    assert.equal(visible('/admin/agents/agreements'), true);
    assert.equal(sidebar().querySelector('a[href="/admin/leads"]'), null);
    assert.equal(sidebar().querySelector('a[href="/admin/agents/applications"]'), null);
    assert.equal(visible('/portal/accommodation/dashboard'), true);
    await render('/portal/accommodation/dashboard', 'accommodation', AccommodationLayout, false);
    assert.equal(sidebar().querySelector('a[href="/admin/agents"]'), null);
});
})().catch(error => { console.error(error); process.exitCode = 1; });
