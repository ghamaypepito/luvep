const assert = require('node:assert/strict');
const { buildSync } = require('esbuild');
const { JSDOM } = require('jsdom');
const Module = require('node:module');
const path = require('node:path');
const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/portal/education/leads/7' });
for (const key of ['window', 'document', 'HTMLElement', 'Event', 'MouseEvent', 'File', 'FormData']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
const React = require('react'); const { act } = React; const { createRoot } = require('react-dom/client');
let pageUrl = ''; const requests = [];
const inertia = { Head: () => null, Link: ({ href, children }) => React.createElement('a', { href }, children),
    usePage: () => ({ url: pageUrl, props: {} }), useForm: (data = {}) => ({
        data, errors: {}, post: (url) => requests.push({url, data}),
    }),
    router: { post: (url, data, opts) => { requests.push({url, data}); opts?.onFinish?.(); } } };
const output = buildSync({ entryPoints: ['resources/js/pages/admin/LeadDetails.jsx'], bundle: true, write: false,
    format: 'cjs', platform: 'node', jsx: 'automatic', alias: { '@': path.resolve('resources/js'), '@assets': path.resolve('resources/assets') },
    loader: { '.css': 'empty', '.png': 'dataurl', '.jpg': 'dataurl' },
    external: ['react', 'react/jsx-runtime', 'react-dom', '@inertiajs/react'] }).outputFiles[0].text;
const loaded = new Module(path.resolve('parallel-stages-test.cjs'), module); loaded.filename = path.resolve('parallel-stages-test.cjs'); loaded.paths = module.paths;
loaded.require = name => name === '@inertiajs/react' ? inertia : module.require(name); loaded._compile(output, loaded.filename);
const Page = loaded.exports.default; const root = createRoot(document.getElementById('root'));
const lead = { id: 7, first_name: 'Synthetic', last_name: 'Lead', is_student: true, is_immigration_case: true,
    education_stage: 'School Enrolment', immigration_stage: 'Visa Lodged' };
const original = JSON.stringify(lead);
const render = async (portal, role, query = '', record = lead, studentEnrolmentProfile = null) => {
    pageUrl = `${portal}/leads/7${query}`; requests.length = 0;
    await act(async () => root.render(React.createElement(Page, { key: pageUrl, portalBase: portal, currentUser: {role}, lead: record,
        stageLists: { education: ['School Enrolment', 'Started Course'], immigration: ['For Assessment', 'Visa Lodged'], english: ['PTE Review'] },
        statuses: ['New Leads', 'Qualified'], studentEnrolmentProfile })));
};
const selectStage = async (title, stage, field) => {
    const picker = document.querySelector(`button[title="${title}"]`); assert.ok(picker, title);
    await act(async () => picker.click());
    const options = [...document.querySelectorAll('[role=option]')];
    assert.ok(options.length); assert.equal(options.some(b => b.textContent.trim() === 'Visa Lodged'), field === 'immigration_stage');
    await act(async () => options.find(b => b.textContent.trim() === stage).click());
    assert.deepEqual(requests, [{url: '/admin/leads/7/stage', data: {status: stage, field}}]);
};
(async () => {
    for (const [portal,role,query] of [['/portal/education','education',''], ['/admin','education',''], ['/admin','admin','?nav=students']]) {
        await render(portal,role,query);
        assert.match(document.body.textContent, /ImmigrationVisa Lodged/);
        await selectStage('Change Education stage','Started Course','education_stage');
    }
    await render('/portal/immigration','immigration_manager');
    assert.equal(document.querySelector('[title="Change Education stage"]'), null);
    await selectStage('Click to change stage','For Assessment','immigration_stage');
    await render('/admin','admin','', { id:7,first_name:'Synthetic',last_name:'Sales',status:'New Leads' });
    await selectStage('Click to change stage','Qualified','status');
    const profile = {
        records: [{ id: 13, version: 2, program_id: 5, school_id: 3, program: 'Confirmed Programme', school: 'Linked School',
            status: 'Currently Studying', intake: '2026-12-02', starts_on: '2026-12-03', ends_on: '2027-11-02' }],
        plan: { program: 'Planned Programme', intake: '2027-02-01' },
        schools: [{ id: 3, name: 'Linked School' }],
        programs: [{ id: 5, school_id: 3, title: 'Confirmed Programme' }],
        statuses: ['Enrolled', 'Currently Studying'],
    };
    await render('/portal/education','education','?nav=students',lead, { ...profile, records: [] });
    assert.match(document.querySelector('section[aria-label="School enrolment"]').textContent, /Study plan on file.*Planned Programme/);
    await render('/portal/education','education','?nav=students',lead,profile);
    const enrolment = document.querySelector('section[aria-label="School enrolment"]');
    assert.match(enrolment.textContent, /Confirmed Programme.*Linked School.*2 Dec 2026.*3 Dec 2026.*2 Nov 2027/);
    assert.equal(document.querySelector('h1').nextElementSibling.querySelector('button').title, 'Change Education stage');
    const edit = [...enrolment.querySelectorAll('button')].find(button => button.textContent === 'Edit enrolment');
    await act(async () => edit.click());
    const form = enrolment.querySelector('form[aria-label="Edit enrolment"]');
    assert.equal(form.querySelectorAll('input[type=date]')[1].value, '2027-11-02');
    await act(async () => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.equal(requests.at(-1).url, '/portal/education/students/7/enrolments/13');
    assert.equal(requests.at(-1).data.version, 2);
    assert.equal(JSON.stringify(lead), original, 'No source record or handoff fields mutated');
    await act(async () => root.unmount()); dom.window.close();
    console.log('Parallel Education/Immigration stages: actual React context, options, field-only payload and record immutability passed.');
})().catch(error => {console.error(error); process.exitCode=1;});
