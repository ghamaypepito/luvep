const assert = require('node:assert/strict');
const { buildSync } = require('esbuild');
const { JSDOM } = require('jsdom');
const Module = require('node:module');
const path = require('node:path');
const dom = new JSDOM('<div id="root"></div>', { url: 'https://luvep.test/portal/education/reports' });
for (const key of ['window', 'document', 'HTMLElement', 'Event', 'MouseEvent', 'FormData']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;
window.matchMedia = () => ({ matches: false });
global.ResizeObserver = class { observe() {} disconnect() {} };
const React = require('react');
const { act } = React;
const { createRoot } = require('react-dom/client');
const requests = [], reloads = [], posts = [], listeners = {};
// Only transport and document-title effects are replaced; render and interact with the real report.
const inertia = { Head: () => null, useForm: initial => {
    const [data, update] = React.useState(initial);
    return { data, setData: (field, value) => update(current => ({ ...current, [field]: value })),
        post: (url, options) => posts.push({ url, data, options }), clearErrors: () => {}, errors: {} };
}, router: {
    get: (url, data, options) => requests.push({ url, data, options }),
    reload: options => reloads.push(options),
    post: (url, data, options) => posts.push({ url, data, options }),
    on: (name, callback) => { listeners[name] = callback; return () => delete listeners[name]; },
} };
const output = buildSync({ entryPoints: ['resources/js/pages/portal/education/Reports.jsx'], bundle: true, write: false, format: 'cjs', platform: 'node', jsx: 'automatic', external: ['react', 'react/jsx-runtime', '@inertiajs/react'] }).outputFiles[0].text;
const loaded = new Module(path.resolve('education-report.cjs'), module);
loaded.filename = path.resolve('education-report.cjs'); loaded.paths = module.paths;
loaded.require = name => name === '@inertiajs/react' ? inertia : module.require(name);
loaded._compile(output, loaded.filename);
const Report = loaded.exports.default;
const root = createRoot(document.getElementById('root'));
const click = async node => { assert.ok(node, 'Control exists'); await act(async () => node.dispatchEvent(new MouseEvent('click', { bubbles: true }))); };
const button = text => [...document.querySelectorAll('button')].find(node => node.textContent.trim() === text);
const render = async props => act(async () => root.render(React.createElement(Report, props)));
const change = async (node, value) => act(async () => { Object.getOwnPropertyDescriptor(node.tagName === 'TEXTAREA' ? dom.window.HTMLTextAreaElement.prototype : dom.window.HTMLInputElement.prototype, 'value').set.call(node, value); node.dispatchEvent(new Event('input', { bubbles: true })); node.dispatchEvent(new Event('change', { bubbles: true })); });
const metric = (key, label, count, previous) => ({ key, label, count, previous_count: previous, points: [{ from: '2026-11-01', to: '2026-11-01', previous_from: '2026-10-30', previous_to: '2026-10-30', count, previous_count: previous }, { from: '2026-11-02', to: '2026-11-02', previous_from: '2026-10-31', previous_to: '2026-10-31', count: 0, previous_count: 0 }] });
const department = (name, count) => ({ total: count, register_total: 20, activity_total: count, event_count: 9, scope: 'activity', stages: [{ stage: `${name} enrolled`, count, moved: count, clients: [{ id: name, name: `${name} student`, ref: 'TEST', school: null, date: '1999-01-01', moved: true }] }], insights: { metrics: [metric(`${name} enrolled`, 'Enrolled', count, 1), metric(`${name} offer`, 'Offer issued', 2, 0)], largest: { stage: `${name} enrolled`, count, share: 60 }, active_students: count, register_total: 20, missing_stage: 3, missing_history: 4 } });
const props = { range: { preset: 'this_month', from: '2026-11-01', to: '2026-11-02', days: 2, label: 'This month', timezone: 'Pacific/Auckland', all: false, compare: true, bucket_days: 1, bucket_label: 'Daily', previous: { from: '2026-10-30', to: '2026-10-31' } }, departments: { education: department('Education', 6), english: department('English', 7) }, pipeline: [{ stage: 'Qualified', count: 1, moved: 1, num: 1 }], register: { Qualified: [{ id: 9, name: 'Recorded lead', date: null }] }, totalRegister: 1, movements: 1, programs: { total: 12, published: 9, draft: 2, history_available: false, scope: 'current' }, pipeline_history: { source: 'audit', notice: 'Only recorded lead status audit changes are included.' }, conclusion: { auto: 'Recorded activity.', note: '', note_key: '2026-11', stats: { movements: 1, qualified: 1, proposals: 0, register: 1 }, labels: { movements: 'Recorded status events' } } };
(async () => {
    // Catches legacy-only presets, absent server insights and missing current catalogue totals on dated filters.
    await render(props);
    const contactProps = {
        ...props,
        departments: { ...props.departments, education: { ...props.departments.education, stages: [
            { stage: 'New Lead', count: 1, accumulated: 14, clients: [] },
            { stage: 'Approved Visa', count: 1, accumulated: 8, clients: [{ id: 20, name: 'Approved example' }] },
            { stage: 'Declined Visa', count: 1, accumulated: 2, clients: [{ id: 21, name: 'Declined example' }] },
            ...props.departments.education.stages,
            { stage: 'No stage set', count: 3, clients: [] },
        ] } },
        intakeReport: {
            current_year: 2026,
            current_month: 2,
            years: {
                2025: { months: [2, ...Array(11).fill(0)], started: 2, completed_months: [0, 0, 3, ...Array(9).fill(0)], completed: 3, enrolled: 2, missing_school: 1 },
                2026: { months: [1, 2, ...Array(10).fill(0)], started: 3, completed_months: [0, 1, ...Array(10).fill(0)], completed: 1, enrolled: 2, missing_school: 0 },
                2027: { months: [4, ...Array(11).fill(0)], started: 4, completed_months: Array(12).fill(0), completed: 0, enrolled: 4, missing_school: 0 },
                2028: { months: Array(12).fill(0), started: 0, completed_months: Array(12).fill(0), completed: 0, enrolled: 0, missing_school: 0 },
            },
            schools: [{ name: 'Example Polytechnic', enrolled: { 2025: 1, 2026: 2 } }, { name: 'New School', enrolled: { 2027: 4 } }],
            unscheduled: { started: 1, enrolled: 2, completed: 1 },
        },
        weeklyReport: { from: '2026-11-02', to: '2026-11-04', note: '' },
        personalReport: { notes: {}, contacts: {
            'Contact Attempted': [{ id: 14, name: 'My contact', date: '2026-11-01T00:00:00Z' }],
            Contacted: [],
        }, contact_accumulated: { 'Contact Attempted': 6, Contacted: 0 } },
        summary: { note_activity: { total: 5, clients: 3, counts: {
            follow_up: { label: 'Follow-ups', events: 5, clients: 3 },
        }, entries: { data: [], last_page: 1 } },
        follow_up_clients: [{ id: 31, name: 'Follow-up client A' }, { id: 32, name: 'Follow-up client B' }], follow_up_accumulated: 12 },
        register: { ...props.register,
            'Contact Attempted': [{ id: 12, name: 'Attempted lead', date: null }],
            'Contacted for Booking': [{ id: 13, name: 'Reached lead', date: null }],
        },
    };
    await render(contactProps);
    const cards = document.querySelector('button[aria-label^="New Leads:"]').parentElement;
    assert.equal(cards.children[0].getAttribute('aria-description'), 'Accumulated: 14');
    assert.equal(cards.children[1].getAttribute('aria-description'), 'Accumulated: 6');
    assert.equal(cards.children[3].getAttribute('aria-description'), 'Accumulated: 12');
    assert.deepEqual([...cards.children].map(node => node.querySelector('p').textContent), [
        'New Leads', 'Contact Attempted', 'Contacted for Booking', 'Followed-up',
        'Pre-Screening Done', 'Goal Setting Done', 'Proposal Sent', 'Engagement Sent',
        'School Enrolment', 'Conditional Offer', 'Unconditional Offer', 'Endorsed for Visa Process',
        'Visa Lodged', 'Visa Outcome (Approved / Declined)', 'Arrived in NZ', 'Started Course',
    ]);
    assert.equal(cards.children.length, 16, 'The presentation grid stays at four rows of four cards');
    const periodFilters = document.querySelector('[aria-label="Report period"]');
    const accomplishments = document.querySelector('[aria-label="My Education accomplishments"]');
    const weeklyNotes = [...document.querySelectorAll('h2')].find(heading => heading.textContent === 'Weekly notes');
    const noteActivity = document.getElementById('education-note-activity');
    const intakeReport = [...document.querySelectorAll('h2')].find(heading => heading.textContent === 'Intake Report');
    const catalogue = document.querySelector('[aria-label="Program totals"]');
    const order = [periodFilters, cards, noteActivity, intakeReport, catalogue, weeklyNotes, accomplishments];
    assert.ok(order.every(Boolean), 'The requested and existing report sections remain available');
    for (const [index, node] of order.entries()) {
        if (index) assert.ok(order[index - 1].compareDocumentPosition(node) & dom.window.Node.DOCUMENT_POSITION_FOLLOWING);
    }
    const intakeSelect = label => [...document.querySelectorAll('label')].find(node => node.textContent.startsWith(label)).querySelector('select');
    const choose = async (label, value) => act(async () => {
        const dropdown = intakeSelect(label);
        dropdown.value = value;
        dropdown.dispatchEvent(new Event('change', { bubbles: true }));
    });
    const totals = label => [...document.querySelectorAll(`[aria-label="${label}"] dd`)].map(node => node.textContent);
    const monthlyCounts = year => {
        const months = document.querySelector(`[aria-label="Monthly course starts for ${year}"]`);
        assert.ok(months, `Shows the monthly figures for ${year}`);
        assert.deepEqual([...months.querySelectorAll('dt')].map(node => node.textContent), [
            'January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December',
        ]);
        const values = [...months.querySelectorAll('dd')].map(node => Number(node.textContent));
        assert.equal(values.reduce((sum, count) => sum + count, 0), Number(totals('Annual course starts')[0]));
        return values;
    };
    assert.equal(intakeSelect('Course start year').value, '2026');
    assert.equal(document.querySelectorAll('[aria-label="Started Course counts"] select').length, 1);
    assert.deepEqual(monthlyCounts(2026), [1, 2, ...Array(10).fill(0)]);
    assert.deepEqual(totals('Annual course starts'), ['3', '2']);
    await choose('Course start year', '2027');
    assert.deepEqual(monthlyCounts(2027), [4, ...Array(11).fill(0)]);
    assert.deepEqual(totals('Annual course starts'), ['4', '3']);
    await choose('Course start year', '2028');
    assert.deepEqual(monthlyCounts(2028), Array(12).fill(0));
    assert.deepEqual(totals('Annual course starts'), ['0', '4']);
    assert.equal(intakeSelect('Completed course intake year').value, '2026');
    assert.deepEqual(totals('Annual course completions'), ['1', '3']);
    await choose('Completed course intake year', '2025');
    const completedMonths = document.querySelector('[aria-label="Monthly course completions for 2025"]');
    assert.equal(completedMonths.querySelectorAll('dt').length, 12);
    assert.equal(completedMonths.querySelectorAll('dt')[2].textContent, 'March');
    assert.deepEqual([...completedMonths.querySelectorAll('dd')].map(node => Number(node.textContent)), [0, 0, 3, ...Array(9).fill(0)]);
    assert.deepEqual(totals('Annual course completions'), ['3']);
    assert.equal(intakeSelect('Course start year').value, '2028');
    const schoolCounts = year => {
        const schoolTable = document.querySelector(`table[aria-label="School enrolments for ${year}"]`);
        assert.ok(schoolTable, `Shows the school figures for ${year}`);
        const rows = [...schoolTable.querySelectorAll('tbody tr')].map(row => [row.querySelector('th').textContent, Number(row.querySelector('td').textContent)]);
        assert.equal(rows.reduce((sum, [, count]) => sum + count, 0), Number(totals('Annual enrolments across all schools')[0]));
        return rows;
    };
    assert.equal(intakeSelect('Enrolment year').value, '2026', 'The two year selectors are independent');
    assert.equal(document.querySelectorAll('[aria-label="Enrolment counts"] select').length, 1);
    assert.deepEqual(schoolCounts(2026), [['Example Polytechnic', 2], ['New School', 0]]);
    await choose('Enrolment year', '2025');
    assert.deepEqual(schoolCounts(2025), [['Example Polytechnic', 1], ['New School', 0], ['School not recorded', 1]]);
    await choose('Enrolment year', '2027');
    assert.deepEqual(schoolCounts(2027), [['Example Polytechnic', 0], ['New School', 4]]);
    assert.deepEqual(totals('Annual enrolments across all schools'), ['4', '2']);
    assert.equal(intakeSelect('Course start year').value, '2028', 'Changing the enrolment year leaves the Started Course year selected');
    const additionalStages = document.querySelector('details[aria-label="Other Education stages"]');
    assert.ok(additionalStages, 'Supplemental stages remain available outside the sixteen-card grid');
    await click(additionalStages.querySelector('summary'));
    await click(additionalStages.querySelector('button'));
    assert.match(document.body.textContent, /Education student/, 'Supplemental stage drilldowns retain their clients');
    assert.match(cards.children[3].textContent, /2Followed-up/);
    await click(cards.children[3]);
    assert.match(document.body.textContent, /Follow-up client A/);
    assert.match(document.body.textContent, /Follow-up client B/);
    assert.match(cards.children[14].textContent, /No report data available/);
    await click(cards.children[1]);
    assert.match(document.body.textContent, /My contact/);
    assert.match(cards.querySelector('[aria-label="Approved: 1"]').textContent, /Accumulated 8/);
    await click(cards.querySelector('[aria-label="Approved: 1"]'));
    assert.match(document.body.textContent, /Approved example/);
    await click(cards.querySelector('[aria-label="Declined: 1"]'));
    assert.match(document.body.textContent, /Declined example/);
    assert.doesNotMatch(document.body.textContent, /Attempted lead|Reached lead/, 'Shared contact totals must not appear as student accomplishments');
    await render(props);
    assert.match(document.querySelector('h1').nextElementSibling.textContent, /1 Nov – 2 Nov/, 'NZ calendar date labels must not shift date-only boundaries into tomorrow');
    assert.deepEqual([...document.querySelectorAll('[aria-label="Report period"] button')].map(n => n.textContent), ['Today', 'This week', 'Last week', 'This month', 'This year', 'Custom', 'All']);
    const insights = button('Additional insights');
    const pipelinePanel = [...document.querySelectorAll('details')].find(node => node.querySelector('summary')?.textContent.includes('Department pipeline position'));
    const conclusion = [...document.querySelectorAll('h2')].find(node => node.textContent === 'Conclusion');
    assert.equal(insights.getAttribute('aria-expanded'), 'false');
    assert.ok(conclusion.compareDocumentPosition(insights) & dom.window.Node.DOCUMENT_POSITION_FOLLOWING);
    assert.ok(conclusion.compareDocumentPosition(pipelinePanel) & dom.window.Node.DOCUMENT_POSITION_FOLLOWING);
    assert.equal(pipelinePanel.open, false);
    await click(insights);
    await click(pipelinePanel.querySelector('summary'));
    assert.equal(pipelinePanel.open, true);
    assert.ok(document.querySelector('svg[aria-label*="6 distinct students"]'), 'Uses the server metric count rather than reconstructing client dates');
    assert.match(document.querySelector('table').textContent, /6/);
    assert.match(document.body.textContent, /4 records lack.*3 have no current stage/s);
    assert.match(document.body.textContent, /snapshot coverage counts, independent of the selected dates/i);
    assert.match(document.body.textContent, /Only recorded lead status audit changes/);
    assert.match(document.body.textContent, /Current catalogue totals apply across all report periods/);
    assert.equal([...document.querySelectorAll('[aria-label="Program totals"] .tabular-nums')].map(n => n.textContent).join(','), '12,9,2');
    await click(document.querySelector('[aria-label="Education enrolled: 6 students with recorded entries"]'));
    assert.match(document.body.textContent, /Education student/);
    await click(button('This year')); assert.equal(requests.at(-1).url, '/portal/education/reports'); assert.deepEqual(requests.at(-1).data, { preset: 'this_year' }); assert.equal(requests.at(-1).options.preserveState, true);
    // Catches using stale React state instead of entered date fields, silent validation, and lost custom drafts on polling.
    await click(button('Custom'));
    const from = document.querySelector('input[name=from]'), to = document.querySelector('input[name=to]');
    from.value = '2026-10-03'; to.value = '2026-10-11';
    await act(async () => document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.deepEqual(requests.at(-1).data, { preset: 'custom', from: '2026-10-03', to: '2026-10-11' });
    await act(async () => requests.at(-1).options.onError({ from: 'Use a valid date.' }));
    assert.match(document.querySelector('[role=alert]').textContent, /Use a valid date/);
    assert.equal(from.value, '2026-10-03');
    const count = requests.length; from.value = '2026-10-12'; to.value = '2026-10-11';
    await act(async () => document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.equal(requests.length, count); assert.match(document.querySelector('[role=alert]').textContent, /on or before/i);
    // Catches remounting departments/metrics/commentary or hiding reload failures.
    await click([...document.querySelectorAll('[aria-label="Department"] button')].find(n => n.textContent.startsWith('English')));
    const select = document.querySelector('select[aria-label="Insight metric"]');
    await act(async () => { select.value = 'English offer'; select.dispatchEvent(new Event('change', { bubbles: true })); });
    await click(button('Add note')); await change(document.querySelector('textarea'), 'Keep this commentary draft');
    await act(async () => window.dispatchEvent(new Event('focus')));
    assert.ok(reloads.at(-1).only.includes('range')); assert.ok(reloads.at(-1).only.includes('error')); assert.ok(reloads.at(-1).only.includes('pipeline_history')); assert.ok(reloads.at(-1).only.includes('personalReport'));
    await act(async () => reloads.at(-1).onError({ report: 'Refresh failed. Try again.' }));
    assert.match(document.querySelector('[role=alert]').textContent, /Refresh failed/);
    await render({ ...props, generated_at: '2026-11-02T03:00:00Z' });
    assert.equal(document.querySelector('select[aria-label="Insight metric"]').value, 'English offer');
    assert.equal(document.querySelector('textarea').value, 'Keep this commentary draft');
    assert.equal(document.querySelector('input[name=from]').value, '2026-10-12');
    await act(async () => reloads.at(-1).onSuccess());
    // Catches backend-error partial props unmounting editors or mixing a newly requested range with retained counts.
    await click(document.querySelector('[aria-label="English enrolled: 7 students with recorded entries"]'));
    await click(document.querySelector('[aria-label="Qualified: 1 leads with recorded changes"]'));
    const commentaryNode = document.querySelector('textarea');
    const metricNode = document.querySelector('select[aria-label="Insight metric"]');
    const successfulProps = { ...props, error: null, generated_at: '2026-11-02T03:00:00Z' };
    const failedProps = { ...successfulProps, ...{ error: 'Backend refresh failed.', range: { ...props.range, preset: 'this_year', from: '2026-01-01', days: 306, label: 'This year' } } };
    await render(failedProps);
    assert.equal(document.querySelector('textarea'), commentaryNode, 'A failed backend refresh must keep the existing commentary editor mounted');
    assert.equal(document.querySelector('select[aria-label="Insight metric"]'), metricNode);
    assert.equal(commentaryNode.value, 'Keep this commentary draft');
    assert.equal(metricNode.value, 'English offer');
    assert.match(document.querySelector('[role=alert]').textContent, /Backend refresh failed.*previously loaded.*stale/is);
    assert.match(document.querySelector('h1').nextElementSibling.textContent, /1 Nov – 2 Nov/);
    assert.equal(button('This month').getAttribute('aria-pressed'), 'true', 'Failed range changes must not relabel stale figures');
    assert.match(document.body.textContent, /English student/);
    assert.match(document.body.textContent, /Recorded lead/);
    // Inertia merges recovery props with the failed page; an explicit null error must restore fresh data without a remount.
    const recoveredProps = { ...failedProps, ...{ error: null, range: props.range, departments: { ...props.departments, english: department('English', 8) } } };
    await render(recoveredProps);
    assert.equal(document.querySelector('textarea'), commentaryNode);
    assert.equal(document.querySelector('select[aria-label="Insight metric"]'), metricNode);
    assert.equal(metricNode.value, 'English offer');
    assert.equal(commentaryNode.value, 'Keep this commentary draft');
    assert.ok(document.querySelector('[aria-label="English enrolled: 8 students with recorded entries"]'));
    assert.equal(document.querySelector('[role=alert]'), null, 'Successful recovery clears the stale backend error');
    await click(button('Save')); assert.equal(posts.at(-1).data.note, 'Keep this commentary draft'); assert.equal(posts.at(-1).data.note_key, '2026-11');
    // Catches arbitrary previous comparisons under All and exclusion of undated current records.
    const allDept = department('English', 7); allDept.scope = 'current'; allDept.stages[0].clients[0].date = null;
    await render({ ...props, range: { ...props.range, preset: 'all', all: true, compare: false, label: 'All' }, departments: { ...props.departments, english: allDept }, programs: { total: 12, published: 10, draft: 2 } });
    assert.doesNotMatch(document.querySelector('table').textContent, /Previous/);
    assert.match(document.body.textContent, /including records with missing dates or stages/);
    assert.equal([...document.querySelectorAll('[aria-label="Program totals"] .tabular-nums')].map(n => n.textContent).join(','), '12,10,2');
    const currentStage = document.querySelector('[aria-label="English enrolled: 7 current students"]');
    if (currentStage.getAttribute('aria-pressed') === 'true') await click(currentStage);
    await click(currentStage); assert.match(document.body.textContent, /English student/);
    await render({ ...props, error: 'Report unavailable. Please retry.' }); assert.match(document.querySelector('[role=alert]').textContent, /Report unavailable/);
    await act(async () => root.render(React.createElement(Report, { key: 'initial-error', error: 'Initial report unavailable.' })));
    assert.match(document.querySelector('[role=alert]').textContent, /Initial report unavailable/);
    assert.equal(document.querySelector('[aria-label="Department"]'), null, 'An initial failure has no trusted report to show');
    assert.equal(document.querySelector('[aria-label="Program totals"]'), null, 'An initial failure must not invent zero programme totals');
    await render({ ...props, range: { ...props.range, preset: 'this_week', label: 'This week' }, weeklyReport: { from: '2026-11-02', to: '2026-11-04', note: '' } });
    const notes = [...document.querySelectorAll('section')].find(node => node.querySelector('h2')?.textContent === 'Weekly notes');
    await click(notes.querySelector('button'));
    await change(notes.querySelector('textarea'), 'Follow up with Education');
    await act(async () => window.dispatchEvent(new Event('focus')));
    assert.ok(reloads.at(-1).only.includes('weeklyReport'));
    assert.ok(reloads.at(-1).only.includes('intakeReport'));
    await render({ ...props, range: { ...props.range, preset: 'this_week', label: 'This week' }, weeklyReport: { from: '2026-11-02', to: '2026-11-05', note: '' } });
    assert.equal(notes.querySelector('textarea').value, 'Follow up with Education');
    await act(async () => notes.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
    assert.deepEqual(posts.at(-1).data, { week_start: '2026-11-02', note: 'Follow up with Education' });
    await click(button('Last week'));
    assert.deepEqual(requests.at(-1).data, { preset: 'last_week' });
    await render({ ...props, range: { ...props.range, preset: 'last_week', label: 'Last week' }, weeklyReport: { from: '2026-10-26', to: '2026-11-01', note: 'Previous weekly report' } });
    assert.equal(button('Last week').getAttribute('aria-pressed'), 'true');
    assert.match(document.body.textContent, /Previous weekly report/);
    assert.equal(document.querySelector('textarea[placeholder*="Record updates"]'), null);
    await act(async () => root.unmount());
    console.log('Education report: server insights, matching drilldowns, presets, custom native fields/validation, live refresh errors and preserved department/metric/commentary, All and program scope verified.');
})().catch(async error => { console.error(error); await act(async () => root.unmount()); process.exitCode = 1; });
