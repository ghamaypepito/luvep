const assert = require('node:assert/strict');
const { build } = require('esbuild');
const Module = require('node:module');
const path = require('node:path');
const { JSDOM } = require('jsdom');
const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/portal/education/leads' });
for (const key of ['window', 'document', 'HTMLElement', 'Event', 'MouseEvent']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
const React = require('react');
const { act } = React;
const { createRoot } = require('react-dom/client');
const posts = [];
const patches = [];
const empty = () => null;
const fragment = ({ children }) => React.createElement(React.Fragment, null, children);
Object.assign(empty, { PathwayDialog: empty, NotePrograms: empty, AvatarPhoto: empty });
let pageUrl = '/portal/education/leads';
const inertia = { Head: empty, Link: ({ children, ...props }) => React.createElement('a', props, children),
    usePage: () => ({ url: pageUrl, props: { flash: {}, auth: { user: { id: 71, role: 'education' }, modules: ['leads'] } } }),
    router: { post: (...args) => posts.push(args), patch: (...args) => patches.push(args) } };
async function load(file, exportName = 'default') {
    const code = (await build({ entryPoints: [file], bundle: true, write: false, format: 'cjs', platform: 'node', jsx: 'automatic',
        alias: { '@': path.resolve('resources/js') },
        external: ['react', 'react-dom', 'react/jsx-runtime', '@inertiajs/react', 'lucide-react', 'sonner', '@dnd-kit/core', '@dnd-kit/utilities'],
        plugins: [{ name: 'unrelated-leaves', setup(build) {
            build.onResolve({ filter: /^(?:@\/components\/)|[\\/]resources[\\/]js[\\/]components[\\/]/ }, args => {
                if (args.kind === 'entry-point' || /(?:LeadOverviewStrips|StudentEnrolmentProfile|educationDocumentSections)$/.test(args.path)) return;
                return { path: args.path, external: true };
            });
            build.onResolve({ filter: /[\\/]resources[\\/]js[\\/]lib[\\/]http/ }, args => ({ path: args.path, external: true }));
        } }],
    })).outputFiles[0].text;
    const loaded = new Module(path.resolve('education-leads-test.cjs'), module);
    loaded.filename = path.resolve('education-leads-test.cjs'); loaded.paths = module.paths;
    loaded.require = name => {
        if (name === '@inertiajs/react') return inertia;
        if (name === 'lucide-react') return new Proxy({}, { get: () => empty });
        if (name === 'sonner') return { toast: { success() {}, error() {} } };
        if (name === '@dnd-kit/core') return { DndContext: fragment, DragOverlay: fragment, useSensor: () => ({}), useSensors: () => [] };
        if (name === '@dnd-kit/utilities') return { CSS: { Transform: { toString: () => '' } } };
        if (name.includes('/components/')) return empty;
        if (name.includes('/lib/http')) return { getJson: async () => ({}) };
        return module.require(name);
    };
    loaded._compile(code, loaded.filename);
    return loaded.exports[exportName];
}
const root = createRoot(document.getElementById('root'));
const click = node => act(async () => { assert.ok(node); node.click(); });
const button = text => [...document.querySelectorAll('button')].find(node => node.textContent.trim() === text);
const render = (Page, props) => act(async () => root.render(React.createElement(Page, props)));
(async () => {
    const AgentLeads = await load('resources/js/pages/portal/education/AgentLeads.jsx');
    const row = { id: 901, name: 'Synthetic Referral', status: 'New Leads', created_at: '2026-01-01T12:00:00Z',
        updated_at: '2026-11-20T12:00:00Z', updated_by: 'Synthetic Staff', updated_desc: 'Updated notes' };
    const props = { agent: { id: 9, name: 'Synthetic Affiliate' }, leads: [row], statuses: ['New Leads', 'Contact Attempted'] };
    for (const portalBase of ['/portal/education', '/portal/sales', '/admin', '/portal/immigration-adviser']) {
        await render(AgentLeads, { ...props, portalBase });
        assert.equal(document.querySelector(`a[href="${portalBase}/leads/901"]`)?.textContent, row.name);
    }
    await render(AgentLeads, { ...props, portalBase: '/portal/education' });
    const headers = [...document.querySelectorAll('th')].map(node => node.textContent.trim());
    assert.ok(headers.includes('Added'));
    assert.ok(headers.includes('Updated'));
    const updatedCell = () => document.querySelector('tbody tr').children[headers.indexOf('Updated')];
    assert.match(updatedCell().textContent, /Synthetic Staff/);
    assert.match(updatedCell().textContent, /Updated notes/);
    const before = updatedCell().textContent;
    await click(button('New Leads'));
    await click(button('Contact Attempted'));
    assert.equal(posts.at(-1)[0], '/portal/education/leads/901');
    assert.equal(posts.at(-1)[1].status, 'Contact Attempted');
    await act(async () => posts.at(-1)[2].onFinish());
    assert.equal(updatedCell().textContent, before, 'Failed request retains the saved date');
    await render(AgentLeads, { ...props, portalBase: '/portal/education', leads: [{ ...row, status: 'Contact Attempted',
        updated_at: '2026-11-21T12:00:00Z', updated_desc: 'Stage → Contact Attempted' }] });
    assert.match(updatedCell().textContent, /Stage → Contact Attempted/);
    assert.notEqual(updatedCell().textContent, before, 'New server props replace stale row dates');
    assert.ok(button('Contact Attempted'));
    const visaReferral = { ...row, department_stages: { Education: 'School Enrolment', Immigration: 'Visa Lodged' } };
    await render(AgentLeads, { ...props, portalBase: '/portal/education', leads: [visaReferral] });
    const stageCell = () => document.querySelector('tbody tr').children[headers.indexOf('Stage')];
    assert.match(stageCell().textContent, /Education: School Enrolment.*Immigration: Visa Lodged/);
    assert.equal(stageCell().querySelector('button'), null);
    await render(AgentLeads, { ...props, portalBase: '/portal/education', leads: [{
        ...visaReferral, department_stages: { ...visaReferral.department_stages, Immigration: 'Approved Visa' },
    }] });
    assert.match(stageCell().textContent, /Immigration: Approved Visa/);
    await render(AgentLeads, { ...props, portalBase: '/portal/sales', leads: [visaReferral] });
    assert.ok(button('New Leads'));

    const Leads = await load('resources/js/pages/portal/education/Leads.jsx');
    const agreementRows = [
        { id: 1, name: 'Legacy Agreement', status: 'Consultancy Agreement' },
        { id: 2, name: 'Sent Agreement', status: 'Consultancy Agreement Sent' },
        { id: 3, name: 'Signed Agreement', status: 'Consultancy Agreement Signed' },
        { id: 4, name: 'Other Prospect', status: 'New Leads' },
    ];
    const agreementStatuses = ['New Leads', 'Consultancy Agreement', 'Consultancy Agreement Sent', 'Consultancy Agreement Signed'];
    await render(Leads, { portal: 'education', leads: agreementRows, statuses: agreementStatuses });
    const educationHeadings = [...button('All').parentElement.querySelectorAll('button')].map(node => node.textContent.trim());
    assert.ok(!educationHeadings.includes('Consultancy Agreement'), 'Education intentionally omits the agreement quick heading');
    assert.ok(!educationHeadings.includes('Visa Process'), 'Education intentionally omits the Visa Process quick heading');
    for (const name of ['Legacy Agreement', 'Sent Agreement', 'Signed Agreement', 'Other Prospect']) {
        assert.match(document.querySelector('tbody').textContent, new RegExp(name), 'Removing headings does not hide records under All');
    }
    // The shared grouping behavior is still available in Sales. Keep that
    // interaction covered while Education has its narrower heading row.
    const SalesLeads = await load('resources/js/pages/portal/sales/Leads.jsx');
    await render(SalesLeads, { portal: 'sales', leads: agreementRows, statuses: agreementStatuses });
    await click(button('Consultancy Agreement'));
    for (const name of ['Legacy Agreement', 'Sent Agreement', 'Signed Agreement']) assert.match(document.querySelector('tbody').textContent, new RegExp(name));
    assert.doesNotMatch(document.querySelector('tbody').textContent, /Other Prospect/);
    await click(button('All'));
    assert.match(document.querySelector('tbody').textContent, /Other Prospect/);

    const Students = await load('resources/js/pages/portal/education/Students.jsx');
    const beforeRender = posts.length;
    await render(Students, { students: [
        { id: 11, name: 'Recorded Decline', status: 'Declined Visa', education_stage: null, education_stage_hint: 'Declined Visa', immigration_stage: 'Decline Visa', is_student: true },
        { id: 12, name: 'Explicit Education', status: 'Started Course', education_stage: 'Started Course', immigration_stage: 'Decline Visa', is_student: true },
        { id: 13, name: 'Generic Pipeline', status: 'Proposal Sent', education_stage: null, immigration_stage: 'Visa Lodged', is_student: true },
    ] });
    const studentRow = name => [...document.querySelectorAll('tbody tr')].find(node => node.textContent.includes(name));
    assert.match(studentRow('Recorded Decline').textContent, /Declined Visa/);
    assert.match(studentRow('Explicit Education').textContent, /Started Course/);
    assert.match(studentRow('Generic Pipeline').textContent, /Set stage/, 'Generic Sales status is not an assigned Education stage');
    await click(button('Proposal Sent'));
    assert.equal(studentRow('Generic Pipeline'), undefined, 'A colliding Sales enum is not counted by the Education stage filter');
    await click(button('All'));
    await click(button('Declined Visa'));
    assert.ok(studentRow('Recorded Decline'), 'Displayed fallback is also discoverable through the status filter');
    assert.equal(studentRow('Explicit Education'), undefined);
    await click(button('All'));
    const trigger = [...studentRow('Recorded Decline').querySelectorAll('button')].find(node => node.textContent.includes('Declined Visa'));
    assert.match(trigger.title, /Education stage has not been set/);
    await click(trigger);
    const decline = [...document.querySelectorAll('[role=option]')].find(node => node.textContent.trim() === 'Declined Visa');
    assert.equal(decline?.getAttribute('aria-selected'), 'false', 'A displayed Immigration outcome is not an assigned Education stage');
    assert.equal(posts.length, beforeRender, 'Rendering/filtering/inspection does not save a stage or trigger a handoff');
    const LeadStatStrip = await load('resources/js/components/leads/LeadOverviewStrips.jsx', 'LeadStatStrip');
    const shortlist = [
        { id: 31, title: 'Graduate Diploma in Teaching (Secondary)', school: 'School A' },
        { id: 32, title: 'Master of Management', school: 'School B' },
        { id: 33, title: 'Master of Information Technology', school: 'School C' },
    ];
    const overview = {
        programs: { count: 3, titles: shortlist, chosen_id: 31 },
        last_contact: { label: 'Email sent', at: '2026-12-07T00:00:00Z', replied: false },
    };
    await render(LeadStatStrip, { overview, showShortlistNames: true });
    const list = document.querySelector('ul[aria-label="Shortlisted programs"]');
    assert.deepEqual([...list.querySelectorAll('li')].map(item => item.textContent), shortlist.map(program => program.title));
    assert.equal(list.parentElement.nextElementSibling.firstElementChild.textContent, 'Last contact');
    assert.match(list.parentElement.nextElementSibling.textContent, /Email sent/);
    assert.doesNotMatch(list.parentElement.textContent, /Chosen|School A|School B|School C/);
    assert.equal(list.parentElement.querySelector('.line-clamp-2'), null);

    await render(LeadStatStrip, { overview: { ...overview, programs: { count: 0, titles: [] } }, showShortlistNames: true });
    assert.equal(document.querySelector('ul[aria-label="Shortlisted programs"]'), null);
    assert.match(document.body.textContent, /None shortlisted yet/);
    await render(LeadStatStrip, { overview });
    assert.equal(document.querySelector('ul[aria-label="Shortlisted programs"]'), null);
    assert.match(document.body.textContent, /Programs shortlisted3Chosen/);
    const at = '2026-10-04T00:30:00+13:00';
    for (const [days, tone] of [
        [0, 'bg-emerald-50'], [6, 'bg-emerald-50'], [7, 'bg-orange-50'], [13, 'bg-orange-50'],
        [14, 'bg-orange-200'], [20, 'bg-orange-200'], [21, 'bg-red-50'], [27, 'bg-red-50'], [28, 'bg-red-200'],
    ]) {
        await render(LeadStatStrip, { overview: { student_last_contact: { at, days } } });
        const date = document.querySelector('time');
        assert.equal(date.textContent, '4 Oct 2026');
        assert.equal(date.getAttribute('datetime'), at);
        assert.ok(date.parentElement.classList.contains(tone), `Expected ${tone} at ${days} days`);
        assert.match(date.parentElement.parentElement.parentElement.textContent, days === 0 ? /Today/ : new RegExp(`${days} days ago`));
    }
    await render(LeadStatStrip, { overview: { student_last_contact: { at, days: 1, activity: 'Contact Attempted' } } });
    assert.match(document.body.textContent, /Contact Attempted · 1 day ago/);
    await render(LeadStatStrip, { overview: { student_last_contact: null } });
    assert.match(document.body.textContent, /No contact recorded/);
    await render(LeadStatStrip, { overview: { last_contact: { label: 'Email sent', at, replied: true } } });
    assert.match(document.body.textContent, /Email sent.*replied/);
    assert.equal(document.querySelector('time'), null);

    const englishStudent = {
        id: 14, name: 'English Student', english_stage: 'PTE Review', is_student: true,
        english_sessions: 0, english_tutor: 'Frances', english_payment: 'Review + exam',
    };
    const englishDetailsOptions = { tutors: ['Paula', 'Frank', 'Frances', 'Emma'], payments: ['Review only', 'Review + exam'] };
    const studentsWithEnglishDetails = [englishStudent,
        { ...englishStudent, id: 15, name: 'Sessions Recorded', english_sessions: 12 },
        { ...englishStudent, id: 16, name: 'Sessions Unset', english_sessions: null },
    ];
    await render(Students, { students: studentsWithEnglishDetails, englishDetailsOptions });
    assert.equal([...document.querySelectorAll('th')].some(header => header.textContent === 'Tutor'), false);
    await click([...document.querySelectorAll('button')].find(node => /^English\s*3$/.test(node.textContent.trim())));
    const detailsHeaders = [...document.querySelectorAll('th')].map(header => header.textContent.trim());
    assert.deepEqual(detailsHeaders.slice(4, 6), ['Tutor', 'Payment']);
    assert.deepEqual(detailsHeaders.slice(-2), ['Session #', 'Actions']);
    assert.equal(detailsHeaders.includes('Docs'), false);
    assert.equal(detailsHeaders.includes('# of sessions'), false);
    const sessionIndex = detailsHeaders.indexOf('Session #');
    assert.equal(studentRow('English Student').cells.length, detailsHeaders.length);
    assert.deepEqual([...studentRow('English Student').cells].slice(4, 6).map(cell => cell.textContent), ['Frances', 'Review + exam']);
    assert.equal(studentRow('Sessions Recorded').cells[sessionIndex].textContent.trim(), '12');
    assert.equal(studentRow('Sessions Unset').cells[sessionIndex].textContent.trim(), '—');
    const sessionButton = studentRow('English Student').cells[sessionIndex].querySelector('button');
    assert.equal(sessionButton.textContent.trim(), '0');
    await click(sessionButton);
    assert.equal(sessionButton.getAttribute('aria-expanded'), 'true');
    const form = document.querySelector('form[aria-label="English details"]');
    assert.equal(form.closest('td').colSpan, detailsHeaders.length);
    assert.equal(form.querySelector('input[type=number]').value, '0');
    const [tutor, payment] = form.querySelectorAll('select');
    assert.deepEqual([...tutor.options].map(option => option.value), ['', 'Paula', 'Frank', 'Frances', 'Emma']);
    assert.deepEqual([...payment.options].map(option => option.value), ['', 'Review only', 'Review + exam']);
    await act(async () => {
        tutor.value = 'Emma';
        tutor.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    });
    await act(async () => form.dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true })));
    assert.deepEqual(patches.at(-1).slice(0, 2), ['/portal/education/students/14/english-details', { english_tutor: 'Emma' }]);
    await render(Students, { students: studentsWithEnglishDetails, englishDetailsOptions, initialStudentView: 'education' });
    await click([...document.querySelectorAll('button')].find(node => /^Education\s*3$/.test(node.textContent.trim())));
    assert.deepEqual([...document.querySelectorAll('th')].slice(-2).map(header => header.textContent.trim()), ['Docs', 'Actions']);
    const LeadDetails = await load('resources/js/pages/admin/LeadDetails.jsx');
    const profileProps = {
        lead: { id: 108, first_name: 'Legacy', last_name: 'Student', created_at: '2026-06-01T12:00:00Z', residence_city: 'Lower Hutt', email: 'synthetic@example.test', phone: '5550100' },
        currentUser: { id: 71, role: 'education' },
        overview: { programs: { count: 0, titles: [] } },
        programOptions: [{ id: 45, title: 'Historic Program', school: 'Example School' }],
    };
    window.HTMLElement.prototype.scrollIntoView = () => {};
    let nextFrame;
    window.requestAnimationFrame = action => { nextFrame = action; return 1; };
    for (const query of ['?tab=documents&nav=students', '?tab=documents']) {
        pageUrl = '/portal/education/leads/108' + query;
        await render(LeadDetails, { ...profileProps, key: query, portalBase: '/portal/education', isEducationStudentProfile: true });
        assert.equal(document.querySelector('[aria-label="Profile summary"]'), null);
        assert.match(document.body.textContent, /Applied OnJun 1, 2026/);
        assert.doesNotMatch(document.body.textContent, /End of school/);
        assert.match(document.querySelector('a[href="mailto:synthetic@example.test"]').parentElement.textContent, /5550100.*Lower Hutt/);
        assert.doesNotMatch(document.body.textContent, /Record readiness/);
        const picker = document.querySelector('input[aria-label="Add a program"]');
        assert.ok(picker.closest('.hidden'), 'Overview starts hidden on a Documents deep link');
        const beforeShortlist = posts.length;
        const edit = [...document.querySelectorAll('button')].find(node => node.textContent.startsWith('Programs shortlisted'));
        await click(edit);
        await act(async () => nextFrame());
        assert.equal(picker.closest('.hidden'), null);
        assert.equal(document.activeElement, picker);
        assert.equal(posts.length, beforeShortlist, 'Opening the picker does not save or send anything');
        const proposed = [...document.querySelectorAll('button')].find(node => node.textContent.startsWith('Historic Program'));
        await click(proposed);
        assert.equal(posts.length, beforeShortlist + 1);
        const [path, data, options] = posts.at(-1);
        assert.equal(path, '/admin/leads/108/shortlist');
        assert.deepEqual(data, { program_ids: [45] });
        assert.equal(options.preserveState, true);
    }

    pageUrl = '/portal/education/leads/108?nav=students';
    await render(LeadDetails, { ...profileProps, key: 'enrolments', portalBase: '/portal/education', isEducationStudentProfile: true,
        lead: { ...profileProps.lead, education_stage: 'Pre-Screening Done' },
        overview: { ...profileProps.overview, stage: { label: 'Contact Attempted' } },
        studentEnrolmentProfile: { records: [
            { id: 1, status: 'Enrolled', ends_on: '2027-03-20' },
            { id: 2, status: 'Currently Studying', ends_on: '2027-05-08' },
            { id: 3, status: 'Withdrawn', ends_on: '2027-06-12' },
            { id: 4, status: 'Enrolled', ends_on: null },
        ], plan: {}, schools: [], programs: [], statuses: [] },
    });
    assert.doesNotMatch(document.body.textContent, /End of school/);
    const enrolment = document.querySelector('[aria-label="School enrolment"]');
    assert.match(enrolment.textContent, /End date8 May 2027/);
    assert.match(document.querySelector('button[title="Change Education stage"]').textContent, /Pre-Screening Done/);
    assert.doesNotMatch(document.body.textContent, /StageContact Attempted/);

    pageUrl = '/portal/agent/leads/108';
    await render(LeadDetails, { ...profileProps, key: 'agent', portalBase: '/portal/agent', writeBase: '/portal/agent' });
    assert.equal([...document.querySelectorAll('button')].some(node => node.textContent.startsWith('Programs shortlisted')), false);
    assert.equal(document.querySelector('input[aria-label="Add a program"]'), null);
    assert.equal(document.querySelector('[aria-label="Profile summary"]').children.length, 4);
    assert.match(document.body.textContent, /Record readiness/);

    await act(async () => root.unmount());
    dom.window.close();
    console.log('Education leads: profile links, authoritative dates, stage interaction, agreement grouping non-mutating decline display/filter, and student profile shortlist passed.');
})().catch(async error => { console.error(error); await act(async () => root.unmount()); dom.window.close(); process.exitCode = 1; });
