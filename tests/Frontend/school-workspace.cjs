const assert = require('node:assert/strict');
const { buildSync } = require('esbuild');
const { JSDOM } = require('jsdom');
const Module = require('node:module');
const path = require('node:path');
const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/portal/education/schools/1/management' });
for (const key of ['window', 'document', 'HTMLElement', 'Event', 'MouseEvent']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
const React = require('react'); const { act } = React; const { createRoot } = require('react-dom/client');
const posts = [];
const inertia = { Head: () => null, Link: ({ children, ...props }) => React.createElement('a', props, children), router: { post: (...args) => posts.push(args) } };
const output = buildSync({ entryPoints: ['resources/js/pages/portal/education/SchoolWorkspace.jsx'], bundle: true, write: false,
    format: 'cjs', platform: 'node', jsx: 'automatic', alias: { '@': path.resolve('resources/js') },
    external: ['react', 'react/jsx-runtime', 'react-dom', '@inertiajs/react'] }).outputFiles[0].text;
const loaded = new Module(path.resolve('school-workspace-test.cjs'), module); loaded.filename = path.resolve('school-workspace-test.cjs'); loaded.paths = module.paths;
loaded.require = name => name === '@inertiajs/react' ? inertia : module.require(name); loaded._compile(output, loaded.filename);
const Page = loaded.exports.default;
const root = createRoot(document.getElementById('root'));
const props = { school: { id: 1, name: 'Synthetic School' }, today: '2026-11-24',
    schoolNotes: [
        { id: 2, body: 'Programme update', author: 'Education Staff', createdAt: '2026-11-24T10:00:00Z' },
        { id: 1, body: 'Meeting outcome', author: 'School Admin', createdAt: '2026-11-23T10:00:00Z' },
    ],
    programs: [{ id: 10, title: 'Course One', level: 7, status: 'published', tuition_fee: 12345, intake_months: 'February, July',
        tuition_fees: [null, { label: 'Legacy zero fee', amount: 0 }], entry_requirements: [null, { intro: 'Recorded requirement', bullets: null }] }, { id: 11, title: 'Course Two', status: 'published' }],
    students: [{ id: 20, first_name: 'Synthetic', last_name: 'Student', school_id: 1 }, { id: 21, first_name: 'Review', last_name: 'Student', school_id: 1 }],
    studentAssociations: [{ key: '21-0', lead_id: 21, program_id: 10, programme: 'Course One', intake: 'March 2027' }],
    studentProgress: { 20: 'Started Course', 21: 'Course Ongoing' },
    emailContacts: [{ name: 'School Contact', email: 'contact@example.test' }],
    staff: [{ id: 30, name: 'Synthetic Staff' }],
    statuses: { enrolment: ['Enrolled', 'Currently Studying', 'Completed', 'Deferred', 'Withdrawn'], communication: ['Pending', 'Completed', 'Awaiting Response'], intake: ['Open', 'Closing Soon', 'Closed', 'Fully Booked', 'Postponed'] },
    records: [
        { id: 1, kind: 'enrolment', lead_id: 20, program_id: 10, version: 1, data: { status: 'Currently Studying', intake: 'February 2027', starts_on: '2027-02-01', ends_on: '2028-02-01' } },
        { id: 2, kind: 'enrolment', lead_id: 20, program_id: 11, version: 1, data: { status: 'Enrolled', intake: 'July 2027', starts_on: '2027-07-01' } },
        { id: 3, kind: 'course', program_id: 11, version: 1, data: { status: 'Archived', currency: 'NZD' } },
        { id: 4, kind: 'communication', version: 2, data: { communicated_on: '2026-11-23', subject: 'Earlier meeting', status: 'Pending', staff_id: 30, follow_up_on: '2026-11-23', follow_up: 'Call school' }, files: [{ id: 8, name: 'meeting.pdf' }] },
        { id: 5, kind: 'communication', version: 1, data: { communicated_on: '2026-11-24', subject: 'Latest meeting', status: 'Completed' } },
        { id: 6, kind: 'intake', program_id: 10, version: 1, data: { name: 'February 2027', starts_on: '2027-02-01', closes_on: '2026-11-23', status: 'Open' } },
        { id: 7, kind: 'intake', program_id: 11, version: 1, data: { name: 'Old intake', starts_on: '2025-02-01', status: 'Open' } },
        { id: 8, kind: 'intake', program_id: 11, version: 1, data: { name: 'Archived course intake', starts_on: '2027-07-01', status: 'Open' } },
    ] };
const immutable = JSON.stringify(props);
const button = text => [...document.querySelectorAll('button')].find(n => n.textContent.trim() === text);
const click = text => act(async () => { assert.ok(button(text), text); button(text).click(); });
const change = (label, value) => act(async () => {
    const node = document.querySelector(`[aria-label="${label}"]`); assert.ok(node, label);
    Object.getOwnPropertyDescriptor(Object.getPrototypeOf(node), 'value').set.call(node, value);
    node.dispatchEvent(new Event(node.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
});
const count = label => [...document.querySelectorAll('main > div:first-of-type > div')].find(n => n.textContent.endsWith(label))?.firstChild.textContent;
const workspaceForm = () => document.querySelector('main > form');
(async () => {
    await act(async () => root.render(React.createElement(Page, props)));
    const notes = document.querySelector('[aria-labelledby="school-notes-heading"]');
    assert.match(notes.previousElementSibling.textContent, /Pending follow-ups/);
    assert.equal(notes.nextElementSibling.getAttribute('aria-label'), 'School sections');
    assert.match(notes.querySelector('li').textContent, /Education Staff.*Programme update/);
    assert.equal(notes.querySelector('time').dateTime, props.schoolNotes[0].createdAt);
    const noteField = notes.querySelector('textarea');
    assert.equal(button('Add note').disabled, true);
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(noteField), 'value').set.call(noteField, 'Follow up on the programme');
        noteField.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await click('Add note');
    const [noteUrl, notePayload, noteOptions] = posts.shift();
    assert.equal(noteUrl, '/portal/education/schools/1/management-notes');
    assert.deepEqual(notePayload, { body: 'Follow up on the programme' });
    assert.equal(button('Saving…').disabled, true);
    await act(async () => { noteOptions.onError({ body: 'Check this note' }); noteOptions.onFinish(); });
    assert.equal(noteField.value, notePayload.body);
    assert.match(notes.querySelector('[role="alert"]').textContent, /Check this note/);
    await click('Add note');
    const [, , retryOptions] = posts.shift();
    await act(async () => { retryOptions.onSuccess(); retryOptions.onFinish(); });
    assert.equal(noteField.value, '');
    await act(async () => root.render(React.createElement(Page, { ...props, school: { id: 2, name: 'Other school' }, schoolNotes: [] })));
    assert.match(document.querySelector('[aria-labelledby="school-notes-heading"]').textContent, /No school notes yet/);
    assert.doesNotMatch(document.body.textContent, /Programme update/);
    await act(async () => root.render(React.createElement(Page, props)));
    assert.equal(count('Enrolled students'), '1', 'Two programmes count one student');
    await act(async () => root.render(React.createElement(Page, { ...props, studentAssociations: props.studentAssociations.map(row => ({ ...row, status: 'Completed' })) })));
    assert.equal(count('Completed students'), '0', 'Even a stale inferred association status must not inflate confirmed totals');
    await act(async () => root.render(React.createElement(Page, props)));
    assert.equal(count('Currently studying'), '1'); assert.equal(count('Courses offered'), '1'); assert.equal(count('Upcoming intakes'), '1');
    assert.match(document.body.textContent, /overdue/); assert.match(document.body.textContent, /deadline passed/);
    assert.ok(document.querySelector('a[href="/portal/education/leads/20"]'));
    assert.ok(document.querySelector('a[href="/portal/education/leads/21"]'), 'Unconfirmed association remains visible without inflating totals');
    assert.match(document.querySelector('section[aria-label="Student Enrolments"]').textContent, /Education stage: Course Ongoing/);
    await change('Intake year', '2026');
    assert.equal(count('Enrolled students'), '0');
    await change('Intake year', '2027');
    assert.equal(count('Enrolled students'), '1', 'A yearly cohort counts distinct confirmed students');
    await change('Intake month', '02');
    assert.equal(count('Currently studying'), '1');
    assert.equal(document.querySelectorAll('section[aria-label="Student Enrolments"] article').length, 1);
    await change('Intake month', '03');
    assert.equal(count('Enrolled students'), '0', 'An associated student in the selected month still does not count as an enrolment');
    assert.ok(document.querySelector('a[href="/portal/education/leads/21"]'));
    assert.match(document.querySelector('[aria-label="Education stages for linked students"]').textContent, /Started Course0Course Ongoing1Completed0/);
    await change('Intake year', '');
    await change('Filter programme', '11');
    assert.equal(document.querySelectorAll('section[aria-label="Student Enrolments"] article').length, 1);
    await change('Filter intake', 'February');
    assert.equal(document.querySelectorAll('section[aria-label="Student Enrolments"] article').length, 0);
    await click('Communications');
    assert.equal(button('New email').disabled, false);
    const articles = [...document.querySelectorAll('section[aria-label="Communications"] article')];
    assert.match(articles[0].textContent, /Latest meeting/);
    assert.equal(document.querySelector('a[href*="management-records"]')?.getAttribute('href'), '/portal/education/schools/1/management-records/4/files/8');
    await click('Courses & Fees'); assert.match(document.body.textContent, /12345/);
    assert.match(document.body.textContent, /Legacy zero fee: 0/); assert.match(document.body.textContent, /Recorded requirement/);
    assert.ok(document.querySelector('a[href="/portal/education/programs"]'));
    await click('Intakes'); await change('Filter intake', 'February');
    assert.equal(document.querySelectorAll('section[aria-label="Intakes"] article').length, 2);
    assert.match(document.querySelector('section[aria-label="Intakes"]').textContent, /February, July.*From Programs/);
    await click('Edit record'); await change('Intake name / period', 'Updated intake');
    await act(async () => workspaceForm().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.equal(posts.length, 1); assert.equal(posts[0][0], '/portal/education/schools/1/management/intake/6');
    assert.equal(posts[0][1].version, 1); assert.equal(posts[0][1].name, 'Updated intake');
    await act(async () => { posts[0][2].onError({ record: 'This record changed. Refresh before editing again.' }); posts[0][2].onFinish(); });
    assert.match(document.querySelector('[role="alert"]').textContent, /record changed/); assert.ok(workspaceForm(), 'Error retains unsaved input');
    await click('Cancel'); assert.equal(workspaceForm(), null);
    await click('Student Enrolments'); await change('Filter status', 'Completed');
    assert.equal(document.querySelectorAll('section[aria-label="Student Enrolments"] article').length, 0);
    await change('Filter status', 'Enrolled');
    assert.equal(document.querySelectorAll('section[aria-label="Student Enrolments"] article').length, 1, 'Enrolled status filter is exact');
    await click('Communications'); await click('Log communication');
    await change('Subject', 'New meeting'); await change('Responsible staff', '30'); await change('Summary / details', 'Synthetic meeting notes');
    await act(async () => workspaceForm().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.equal(posts[1][0], '/portal/education/schools/1/management/communication');
    assert.equal(posts[1][1].summary, 'Synthetic meeting notes');
    assert.equal('program_id' in posts[1][1], false); assert.equal('lead_id' in posts[1][1], false, 'Communication form omits unrelated foreign keys');
    await act(async () => { posts[1][2].onSuccess({ props: {} }); posts[1][2].onFinish(); });
    await click('Courses & Fees'); await click('Edit school course details');
    await change('Fee currency (three-letter code)', 'NZD'); await change('Application fee', '0');
    await act(async () => workspaceForm().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.equal(posts[2][0], '/portal/education/schools/1/management/course');
    assert.equal(posts[2][1].program_id, 10); assert.equal(posts[2][1].application_fee, '0'); assert.equal('lead_id' in posts[2][1], false);
    await act(async () => { posts[2][2].onFinish(); });
    await click('Cancel');
    await click('Communications'); await click('New email');
    assert.equal(document.querySelector('form select').value, 'contact@example.test');
    assert.ok(document.querySelector('form [contenteditable]'), 'The same rich text editor used in Students is available');
    assert.equal(button('Send email').disabled, false);
    await click('Cancel');
    assert.equal(JSON.stringify(props), immutable, 'Rendering/filtering/editing does not mutate server records');
    assert.equal(posts.length, 3, 'Only the three explicit Save actions write');
    await act(async () => root.unmount()); dom.window.close();
    console.log('School workspace actual React checks passed: distinct counts, candidates, dates, chronology, filters, links, private files, versioned saves and errors.');
})().catch(error => { console.error(error); process.exitCode = 1; });
