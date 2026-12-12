const assert = require('node:assert/strict');
const { buildSync } = require('esbuild');
const { JSDOM } = require('jsdom');
const Module = require('node:module');
const path = require('node:path');
const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/portal/education/students' });
for (const key of ['window', 'document', 'HTMLElement', 'Event', 'MouseEvent', 'KeyboardEvent', 'localStorage']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
const React = require('react');
const { act } = React;
const { createRoot } = require('react-dom/client');
const posts = [];
const patches = [];
const output = buildSync({ stdin: { contents: `export { default as Students } from './resources/js/pages/portal/education/Students.jsx'; export { default as Modal } from './resources/js/pages/portal/education/AddEditStudentModal.jsx'; export { default as Dates } from './resources/js/components/education/ProgramIntakeDates.jsx'; export { default as Archive } from './resources/js/pages/portal/education/EnglishStudentArchive.jsx';`,
    resolveDir: process.cwd(), loader: 'jsx' }, bundle: true, write: false, format: 'cjs', platform: 'node', jsx: 'automatic',
    alias: { '@': path.resolve('resources/js') }, external: ['react', 'react-dom', 'react/jsx-runtime', '@inertiajs/react'] }).outputFiles[0].text;
const loaded = new Module(path.resolve('student-program-intakes.cjs'), module);
loaded.filename = path.resolve('student-program-intakes.cjs'); loaded.paths = module.paths;
loaded.require = name => name === '@inertiajs/react' ? { Head: () => null, Link: 'a', router: {
    post: (url, data, options) => posts.push({ url, data, options }),
    patch: (url, data) => patches.push({ url, data }),
} } : module.require(name);
loaded._compile(output, loaded.filename);
const { Students, Modal, Dates, Archive } = loaded.exports;
const root = createRoot(document.getElementById('root'));
const A = 'English for Academic Purposes', B = 'Master of Education', C = 'Third program';
const student = { id: 22, first_name: 'Synthetic', last_name: 'Student', email: 'synthetic@example.test', phone: '+64000000000',
    education_stage: 'School Enrolment', program: A + ' · ' + B, program_schools: ['School A', 'School B'], intake: '2027-02-17', actual_course_started_on: '2026-09-03' };
const render = (value = student, key = 'edit', open = true) => act(async () => root.render(React.createElement(React.Fragment, null,
    React.createElement(Modal, { key, student: value, open, onClose() {}, schoolOptions: [{ id: 1, name: 'School A' }, { id: 2, name: 'School B' }], programOptions: [] }),
    value && React.createElement(Dates, { student: value }))));
const control = label => document.querySelector('[aria-label="' + label + '"]');
const click = node => act(async () => { assert.ok(node); node.dispatchEvent(new MouseEvent('click', { bubbles: true })); });
const change = (node, value) => act(async () => {
    assert.ok(node); Object.getOwnPropertyDescriptor(Object.getPrototypeOf(node), 'value').set.call(node, value);
    node.dispatchEvent(new Event(node.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
});
const submit = () => act(async () => document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
const finish = () => act(async () => posts.at(-1).options.onFinish());
const addProgram = async title => {
    const input = document.querySelector('input[placeholder="Add another program…"]') || document.querySelector('input[placeholder="Search or type a program…"]');
    await change(input, title);
    await act(async () => input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true })));
};
(async () => {
    await render();
    assert.equal(control('Planned intake for ' + A).value, '2027-02-17');
    assert.equal(control('Planned intake for ' + B).value, '', 'Do not guess a second date from the old shared intake');
    assert.equal(control('Actual course start date').value, '2026-09-03');
    await change(control('Planned intake for ' + B), '2027-07-12');
    await submit();
    const saved = posts.at(-1).data;
    assert.equal(saved.intake, '2027-02-17');
    assert.deepEqual(saved.program_intakes, [{ program: A, intake: '2027-02-17' }, { program: B, intake: '2027-07-12' }]);
    assert.deepEqual(saved.program_schools, ['School A', 'School B']);
    assert.equal(saved.actual_course_started_on, '2026-09-03');
    await act(async () => { posts.at(-1).options.onError({ 'program_intakes.1.intake': 'Check this date' }); posts.at(-1).options.onFinish(); });
    assert.equal(control('Planned intake for ' + B).value, '2027-07-12');
    assert.match(document.body.textContent, /Check this date/);
    const reopened = { ...student, program_intakes: saved.program_intakes };
    await render(reopened, 'reopened');
    assert.equal(control('Planned intake for ' + B).value, '2027-07-12');
    assert.match(control('Program intake dates').textContent, /2027-02-17/);
    assert.match(control('Program intake dates').textContent, /2027-07-12/);
    const programChip = [...document.querySelectorAll('span')].find(node => node.textContent === A && node.parentElement.querySelector('button'));
    await click(programChip.parentElement.querySelector('button'));
    assert.equal(control('Planned intake for ' + A), null);
    assert.equal(control('Planned intake for ' + B).value, '2027-07-12');
    await addProgram(C);
    assert.equal(control('Planned intake for ' + C).value, '');
    await submit();
    assert.equal(posts.at(-1).data.intake, '2027-07-12');
    assert.deepEqual(posts.at(-1).data.program_intakes, [{ program: B, intake: '2027-07-12' }, { program: C, intake: null }]);
    await finish();
    await change(control('Planned intake for ' + B), '');
    await submit();
    assert.equal(posts.at(-1).data.intake, '');
    assert.equal(posts.at(-1).data.program_intakes[0].intake, null);
    await finish();
    await render({ ...student, intake: 'November 2027' }, 'legacy');
    assert.match(document.body.textContent, /Saved intake: November 2027/);
    await submit();
    assert.equal(posts.at(-1).data.program_intakes[0].intake, 'November 2027');
    await finish();
    await click(control('Clear saved intake for ' + A));
    await submit();
    assert.equal(posts.at(-1).data.program_intakes[0].intake, null);
    await finish();
    localStorage.clear();
    await render(null, 'new');
    await addProgram(C);
    await change(control('Planned intake for ' + C), '2028-01-15');
    assert.equal(JSON.parse(localStorage.getItem('education.newStudent.draft')).program_intakes[0].intake, '2028-01-15');
    await render(null, 'restore');
    assert.equal(control('Planned intake for ' + C).value, '2028-01-15');
    await submit();
    assert.equal(posts.at(-1).url, '/portal/education/students');
    assert.deepEqual(posts.at(-1).data.program_intakes, [{ program: C, intake: '2028-01-15' }]);
    const searchedStudent = { ...reopened, name: 'Synthetic Student', english_stage: 'Enrolled', education_stage: '' };
    await act(async () => root.render(React.createElement(Students, { students: [searchedStudent], readOnly: true })));
    for (const needle of ['2027-07-12', '12 Jul 2027']) {
        await change(document.querySelector('input[placeholder^="Search name, school, intake"]'), needle);
        assert.match(document.querySelector('tbody').textContent, /Synthetic Student/);
        assert.match(document.body.textContent, /Pipeline · 1 student/);
    }
    const tabs = label => [...document.querySelectorAll('button')].find(node => node.textContent.trim().startsWith(label));
    const menuAction = label => [...document.querySelectorAll('[role="menu"] button')].find(node => node.textContent.trim() === label);
    const archiveProps = { canManageEnglishArchive: true, initialStudentView: 'english' };
    const dual = { ...searchedStudent, is_student: true, is_immigration_case: true };
    await act(async () => root.render(React.createElement(Students, { key: 'archive-test', ...archiveProps, students: [dual] })));
    assert.ok(document.querySelector('a[href="/portal/education/students/english-archive"]'));
    window.confirm = () => false;
    await click(document.querySelector('button[title="More actions"]'));
    await click(menuAction('Archive'));
    assert.equal(patches.length, 0);
    window.confirm = () => true;
    await click(document.querySelector('button[title="More actions"]'));
    await click(menuAction('Archive'));
    assert.deepEqual(patches[0], { url: '/portal/education/students/22/english-archive', data: { archived: true } });
    await act(async () => root.render(React.createElement(Students, { key: 'archive-test', ...archiveProps, students: [{ ...dual, english_archived: true }] })));
    assert.doesNotMatch(document.querySelector('tbody').textContent, /Synthetic Student/);
    for (const tab of ['Education', 'Immigration']) {
        await click(tabs(tab));
        assert.match(document.querySelector('tbody').textContent, /Synthetic Student/);
        await click(document.querySelector('button[title="More actions"]'));
        assert.equal(menuAction('Archive'), undefined);
        await click(document.querySelector('button[title="More actions"]'));
    }
    await act(async () => root.render(React.createElement(Archive, { students: { data: [{ id: 22, name: 'Synthetic Student' }] } })));
    await click(tabs('Restore'));
    assert.deepEqual(patches[1], { url: '/portal/education/students/22/english-archive', data: { archived: false } });
    const dashboardStudent = { ...student, name: "Synthetic Student", is_student: true, comments: "Existing comment",
        english_test: "PTE", english_test_taken: false, school: "School A · School B", school_name: "School A", checklist_submitted: 1, checklist_total: 2 };
    await act(async () => root.render(React.createElement(Students, {
        key: "study-dashboard", students: [dashboardStudent], initialStudentView: "education",
        programOptions: [{ id: 31, title: C, school_id: 2 }],
        schoolOptions: [{ id: 1, name: "School A" }, { id: 2, name: "School B" }],
    })));
    const exactButton = label => [...document.querySelectorAll("button")].find(node => node.textContent.trim() === label);
    await click(document.querySelector('button[title="Expand details"]'));
    assert.equal([...document.querySelectorAll("a")].find(node => node.textContent === "Manage documents").getAttribute("href"),
        "/portal/education/leads/22?tab=documents&nav=students");
    assert.match(control("Student comments").textContent, /Existing comment/);
    assert.equal([...document.querySelectorAll("p")].some(node => node.textContent === "School A · School B"), true);

    const savedFetch = global.fetch;
    const commentRequests = [];
    global.fetch = async url => {
        assert.equal(url, "/admin/leads/22/notes");
        return { ok: true, json: async () => ({ notes: commentRequests.map((body, i) => ({ id: i, body })) }) };
    };
    try {
        for (const body of ["First comment", "Second comment"]) {
            await change(control("Add a comment"), body);
            await click(exactButton("Add comment"));
            assert.equal(control("Add a comment").disabled, true);
            assert.equal(posts.at(-1).url, "/portal/education/leads/22/notes");
            assert.deepEqual(posts.at(-1).data, { body });
            commentRequests.push(body);
            await act(async () => { posts.at(-1).options.onSuccess(); posts.at(-1).options.onFinish(); });
        }
        assert.match(control("Student comments").querySelector("ul").textContent, /First comment.*Second comment/);
        assert.equal(control("Add a comment").disabled, false);
    } finally { global.fetch = savedFetch; }

    await click(control("Edit Payment"));
    await change(control("Payment"), "NZD 550");
    await click(exactButton("Save"));
    assert.equal(posts.at(-1).url, "/portal/education/students/22/dashboard-field");
    assert.deepEqual(posts.at(-1).data, { payment: "NZD 550" });
    await act(async () => { posts.at(-1).options.onError({ payment: "Check the amount" }); posts.at(-1).options.onFinish(); });
    assert.equal(control("Payment").value, "NZD 550");
    assert.match(document.body.textContent, /Check the amount/);

    await click(exactButton("Edit study details"));
    assert.equal(control("School for " + A).tagName, "SELECT");
    await change(control("School for " + A), "School B");
    await change(control("Planned intake for " + B), "2027-09-01");
    await change(control("PTE / IELTS"), "IELTS");
    await change(control("Test status"), "taken");
    await change(control("Overall score"), "6.5");
    await change(control("Actual course start date"), "2027-02-20");
    await click(exactButton("Save changes"));
    assert.equal(posts.at(-1).url, "/portal/education/students/22/study-details");
    assert.deepEqual(posts.at(-1).data, {
        program_text: A + " · " + B, program_schools: ["School B", "School B"], school_id: 2, school_text: "School B",
        program_intakes: [{ program: A, intake: "2027-02-17" }, { program: B, intake: "2027-09-01" }],
        english_test: "IELTS", english_test_taken: true, english_test_score: "6.5", actual_course_started_on: "2027-02-20",
    });

    await act(async () => root.unmount());
    console.log('Student per-program intakes actual-modal tests passed: independent dates, legacy preservation/clear, retry/reopen, program identity after removal, new drafts, read display and actual-start isolation');
    console.log('English student archive UI passed: guarded archive action, shared student visibility and restore.');
})().catch(async error => { console.error(error); await act(async () => root.unmount()); process.exitCode = 1; });
