const assert = require('node:assert/strict');
const path = require('node:path');
const Module = require('node:module');
const { buildSync } = require('esbuild');
const { JSDOM } = require('jsdom');

const basePath = '/portal/immigration/employer-job-checks';
const dom = new JSDOM('<div id="root"></div>', { url: `https://luvep.test${basePath}` });
for (const key of ['window', 'document', 'HTMLElement', 'Event']) global[key] = dom.window[key];
Object.defineProperty(global, 'navigator', { value: dom.window.navigator, configurable: true });
global.IS_REACT_ACT_ENVIRONMENT = true;

const React = require('react');
const { createRoot } = require('react-dom/client');
const requests = [];
const composerDrafts = new Map();
const composerEmployer = { id: 9, legal_name: 'Company Without a Job Check' };
const axios = {
    async get(url) {
        if (url.endsWith('/jobs')) return { data: [{ id: 'employer-9', employer: composerEmployer }] };
        if (url.endsWith('/review')) return { data: {
            recipient: 'employer@example.test', subject: 'Job Check document', attachments: ['Invoice'],
            html: '<p>Review the attached invoice.</p>',
            documents: [{ label: 'Invoice', url: url + '/documents/invoice?revision=saved-revision' }],
            totals: { total_cents: 20000 }, token: 'reviewed',
        } };
        return { data: { draft: composerDrafts.get(url) } };
    },
    async put(url, data) {
        requests.push({ method: 'put', url, data });
        composerDrafts.set(url, { settings: data, revision: 'saved-revision' });
        return { data: { revision: 'saved-revision', invoiceNumber: 'EINV-000001' } };
    },
    async post(url, data) {
        requests.push({ method: 'post', url, data });
        return { data: new Blob(['%PDF-'], { type: 'application/pdf' }) };
    },
};
dom.window.HTMLDialogElement.prototype.showModal = function () { this.open = true; };
dom.window.HTMLDialogElement.prototype.close = function () { this.open = false; };
const inertia = {
    Head: () => null,
    usePage: () => ({ props: {} }),
    Link: ({ href, children }) => React.createElement('a', { href }, children),
    router: {
        reload: () => {},
        get: (url, data) => requests.push({ method: 'get', url, data }),
        post: (url, data, options) => { requests.push({ method: 'post', url, data }); options?.onFinish?.(); },
    },
    useForm(initial) {
        const [data, setData] = React.useState(initial);
        return {
            data,
            setData: (key, value) => setData(previous => ({ ...previous, [key]: value })),
            errors: {},
            post: url => requests.push({ method: 'post', url, data }),
            patch: url => requests.push({ method: 'patch', url, data }),
        };
    },
};

function load(page) {
    const file = path.resolve('resources/js/pages/portal/immigration', `${page}.jsx`);
    const compiled = buildSync({
        entryPoints: [file], bundle: true, write: false, format: 'cjs', platform: 'node', jsx: 'automatic',
        external: ['react', 'react/jsx-runtime', '@inertiajs/react', 'axios', './PdfDocumentPreview'],
    }).outputFiles[0].text;
    const loaded = new Module(file, module);
    loaded.paths = module.paths;
    loaded.require = name => ({
        '@inertiajs/react': inertia, axios,
        './PdfDocumentPreview': ({ title, url }) => React.createElement('section', { 'aria-label': title, 'data-preview-url': url }),
    }[name] ?? module.require(name));
    loaded._compile(compiled, file);
    return loaded.exports.default;
}
const JobChecks = load('EmployerJobChecks');
const Directory = load('EmployerDirectory');
const DocumentIndex = load('EmployerDocumentIndex');
const EmployerDashboard = load('../../EmployerClientDashboard');
const root = createRoot(document.getElementById('root'));

function field(name) {
    return document.querySelector(`input[aria-label="${name}"], select[aria-label="${name}"]`) ?? [...document.querySelectorAll('label')]
        .find(label => (label.firstChild.nodeType === 3 ? label.firstChild.textContent : label.firstElementChild.textContent) === name)
        ?.querySelector('input, select');
}

async function change(name, value) {
    const input = field(name);
    const select = input.tagName === 'SELECT';
    const prototype = select ? dom.window.HTMLSelectElement.prototype : dom.window.HTMLInputElement.prototype;
    await React.act(async () => {
        Object.getOwnPropertyDescriptor(prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event(select ? 'change' : 'input', { bubbles: true }));
    });
}

async function submit(name) {
    const button = [...document.querySelectorAll('button')].find(item => item.textContent === name);
    await React.act(async () => button.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
}

async function render(props, Component = JobChecks) {
    await React.act(async () => root.render(React.createElement(Component, props)));
}

(async () => {
    const employer = { id: 2, legal_name: 'Example Employer', employer_identifier: 'TEST-02' };
    const jobCheck = { id: 15, employer, role_title: 'Cook', stage: 'intake', assigned_to: 7, details: {} };
    const stages = { intake: 'Intake', advertising: 'Advertising' };
    const employerStageOptions = { for_assessment: 'For Assessment', endorsed: 'Endorsed', withdrawn: 'Withdrawn' };
    await render({ cases: { data: [jobCheck] }, employers: [employer], staff: [{ id: 7, name: 'Case manager' }],
        canManage: true, stages, employerStages: employerStageOptions, search: '' });
    assert.equal(document.querySelector('a[href="/portal/immigration/employers/job-checks/15"]').textContent, 'Cook');
    await change('Search by employer or role', 'Cook');
    await submit('Search');
    assert.deepEqual(requests.pop(), { method: 'get', url: basePath, data: { search: 'Cook' } });

    await change('Employer', '2');
    await change('Role title', 'Chef');
    await change('Assigned to', '7');
    await submit('Create Job Check');
    assert.deepEqual(requests.pop(), { method: 'post', url: basePath, data: { employer_id: '2', role_title: 'Chef', assigned_to: '7' } });

    await render({ jobCheck, canManage: false, canEditJobCheck: true, staff: [], stages });
    assert.equal(field('Assigned to'), undefined);
    assert.doesNotMatch(document.body.textContent, /Edit employer/);
    await change('Stage', 'advertising');
    await change('Advertisement start date', '2027-01-01');
    await change('Advertisement closing date', '2027-01-21');
    await submit('Save Job Check');
    assert.deepEqual(requests.pop(), {
        method: 'patch', url: `${basePath}/15`,
        data: { role_title: 'Cook', stage: 'advertising', details: { ad_starts_on: '2027-01-01', ad_closes_on: '2027-01-21' } },
    });
    await change('Professional fee (NZD)', '800');
    await change('INZ Job Check application fee (NZD)', '735');
    await change('Job advertising charge (NZD)', '180');
    await React.act(async () => document.querySelector('input[type="checkbox"]').click());
    await submit('Save fee draft');
    assert.deepEqual(requests.pop(), {
        method: 'patch', url: `${basePath}/15/engagement-pricing`,
        data: { professional_fee: '800', inz_fee: '735', advertising_fee: '180', include_gst: true },
    });
    const totals = { subtotal_cents: 171500, gst_cents: 12000, total_cents: 183500 };
    const engagementDates = { issued_date: '2026-12-01', due_date: '2026-12-08' };
    await render({ jobCheck, canManage: false, canEditJobCheck: true, staff: [], stages, engagementTotals: totals,
        engagementDates, engagementAdvisers: [{ id: 22, name: 'Sample Adviser', iaa_licence_number: '123456' }] });
    await change('Signing adviser', '22');
    assert.match(document.querySelector('a[href*="preview/invoice"]').href, /adviser_id=22/);
    await submit('Issue to Employer Portal');
    assert.deepEqual(requests.pop(), {
        method: 'post', url: `${basePath}/15/engagement`, data: { adviser_id: '22', ...engagementDates },
    });
    await render({ jobCheck, canManage: false, canEditJobCheck: false, staff: [], stages });
    assert.equal(document.querySelector('fieldset').disabled, true);
    assert.doesNotMatch(document.body.textContent, /Save Job Check/);
    const workspace = '/portal/immigration/employers';
    const directoryProps = { search: '', canManage: false, employerStageOptions, stageFilter: null, priorityFilter: null,
        sortColumn: 'employer', sortDirection: 'asc',
        assignmentFilter: null, directoryViewCounts: { active: 1, archived: 0 },
        priorities: { urgent: 'Urgent', high: 'High', medium: 'Medium', low: 'Low', done: 'Done' },
        directoryCounts: { stages: { accredited: 1 }, priorities: { urgent: 1, high: 0, medium: 0, low: 0, done: 0, none: 0 }, total: 1 },
        referralStaff: [{ id: 7, name: 'Case manager' }],
        employerStages: { ...employerStageOptions, accredited: 'Accredited' },
        employers: { total: 1, data: [{ ...employer, contact_email: 'employer@example.test', stage: 'accredited',
            priority: 'urgent', referrer: { name: 'Case manager' }, file_count: 1 }] } };
    await render(directoryProps, Directory);
    assert.equal(document.querySelector(`a[href="${workspace}/2"]`).textContent, 'Example Employer');
    assert.match(document.querySelector('tbody').textContent, /Accredited/);
    assert.match(document.querySelector('tbody').textContent, /Case manager/);
    assert.deepEqual([...document.querySelectorAll('thead th')].map(th => th.textContent),
        ['Employer', 'Stage', 'Assigned staff', 'Files', 'Updated', 'Actions']);
    const sortButton = label => [...document.querySelectorAll('thead button')].find(button => button.textContent === label);
    assert.equal(sortButton('Employer').closest('th').getAttribute('aria-sort'), 'ascending');
    await React.act(async () => sortButton('Employer').click());
    assert.equal(requests.pop().data.direction, 'desc');
    await React.act(async () => sortButton('Stage').click());
    assert.deepEqual(requests.pop().data, { search: null, stage: null, priority: null, view: null, assignment: null, sort: 'stage', direction: 'asc' });
    await render({ ...directoryProps, sortColumn: 'stage', sortDirection: 'asc', priorityFilter: 'urgent' }, Directory);
    await React.act(async () => sortButton('Stage').click());
    assert.deepEqual(requests.pop().data, { search: null, stage: null, priority: 'urgent', view: null, assignment: null, sort: 'stage', direction: 'desc' });
    await change('Assigned staff', '7');
    assert.deepEqual(requests.pop().data, { search: null, stage: null, priority: 'urgent', view: null, assignment: '7', sort: 'stage', direction: 'asc' });
    await React.act(async () => sortButton('Updated').click());
    assert.equal(requests.pop().data.sort, 'updated');
    await render(directoryProps, Directory);
    const trigger = document.querySelector('[aria-label="Actions for Example Employer"]');
    await React.act(async () => trigger.click());
    assert.equal(document.querySelector('[role="menu"] a[href$="?view=files"]').textContent, 'File history (1)');
    const requestAccess = [...document.querySelectorAll('button')].find(button => button.textContent === 'Request portal access');
    await React.act(async () => requestAccess.click());
    assert.deepEqual(requests.pop(), { method: 'post', url: `${workspace}/2/request-access`, data: {} });
    await change('Search employer name or identifier', 'Example');
    await submit('Search');
    assert.deepEqual(requests.pop(), { method: 'get', url: workspace, data: { search: 'Example', stage: null, priority: null, view: null, assignment: null,
        sort: 'employer', direction: 'asc' } });
    await render({ ...directoryProps, employers: { ...directoryProps.employers,
        data: [{ ...directoryProps.employers.data[0], portal_account_exists: true }] } }, Directory);
    await React.act(async () => trigger.click());
    assert.match(document.querySelector('[role="menu"]').textContent, /Portal access/);
    assert.equal([...document.querySelectorAll('[role="menu"] button')].some(button => button.textContent === 'Request portal access'), false);
    await React.act(async () => trigger.click());
    const profile = {
        ...directoryProps, employer, jobStages: stages, jobChecks: { data: [jobCheck], total: 1 }, employerActivity: [],
        categories: { accreditation: 'Accreditation evidence' },
        documents: [{ id: 4, category: 'accreditation', original_name: 'certificate.pdf' }],
    };
    await render({ ...profile, profileTab: 'documents' }, Directory);
    assert.equal(document.querySelector(`a[href="${workspace}/files/4"]`).getAttribute('aria-label'), 'Download certificate.pdf');
    assert.doesNotMatch(document.body.textContent, /Upload document|Edit employer/);
    await render({ ...profile, profileTab: 'job-checks' }, Directory);
    assert.equal(document.querySelector(`a[href="${workspace}/job-checks/15"]`).textContent, 'Cook');
    assert.deepEqual([...document.querySelectorAll('nav[aria-label="Employer profile sections"] a')].map(link => link.textContent),
        ['Overview', 'Company Details', 'Contacts', 'Documents', 'Job Checks', 'Notes & Activity']);
    await render({ ...directoryProps, canManage: true }, Directory);
    await React.act(async () => [...document.querySelectorAll('button')].find(button => button.textContent === 'Add employer').click());
    const employerStage = field('Employer stage');
    assert.equal(employerStage.value, 'for_assessment');
    assert.deepEqual([...employerStage.options].map(option => option.value).slice(1), Object.keys(employerStageOptions));
    await change('Employer stage', 'endorsed');
    await submit('Add employer');
    assert.equal(requests.pop().data.stage, 'endorsed');
    const employerView = signed_at => ({ employer, stages, jobChecks: { data: [{ ...jobCheck, engagement: { id: 4, signed_at, invoice_document_id: 6 } }] } });
    await render(employerView(null), EmployerDashboard);
    assert.match(document.body.textContent, /Sign agreement/);
    assert.equal(document.querySelector('a[href="/portal/employer/engagements/4/invoice"]').textContent, 'View invoice');
    await render(employerView('2026-12-01T12:00:00Z'), EmployerDashboard);
    assert.equal(document.querySelector('a[href="/portal/employer/engagements/4/signed"]').textContent, 'View signed agreement');
    for (const [documentType, action] of [['engagement', 'New engagement'], ['invoice', 'New invoice']]) {
        const before = requests.length;
        const composerProps = {
            section: documentType, categories: {}, documents: { data: [] },
            dates: { issued_date: '2026-12-09', due_date: '2026-12-16' },
            advisers: [{ id: 7, name: 'Example Adviser', iaa_licence_number: '12345' }],
        };
        await render(composerProps, DocumentIndex);
        const click = async label => {
            const button = [...document.querySelectorAll('button')].find(item => item.textContent === label);
            assert.ok(button, label + ' button exists');
            await React.act(async () => button.click());
        };
        const composerHeading = documentType === 'engagement' ? 'New engagement documents' : action;
        await click(action);
        assert.equal(document.querySelector('dialog[open] h2').textContent, composerHeading);
        assert.equal(document.querySelector('dialog fieldset').disabled, true);
        assert.ok(field(documentType === 'invoice' ? 'Invoice date' : 'Signing adviser'));
        await React.act(async () => new Promise(resolve => setTimeout(resolve, 240)));
        await click('Company Without a Job CheckEmployer record');
        assert.equal(requests.length, before, 'Opening a composer should send no write request');
        const includeInvoice = document.querySelector('[aria-label="Include Invoice"]');
        if (documentType === 'engagement') {
            const toolbar = document.querySelector('[aria-label="Documents to include"]');
            const includeAgreement = toolbar.querySelector('[aria-label="Include Written Agreement (required)"]');
            const previewInvoice = toolbar.querySelector('[aria-label="Preview Invoice"]');
            assert.equal(includeAgreement.checked, true);
            assert.equal(includeAgreement.disabled, true);
            assert.equal(includeInvoice.checked, true);
            await React.act(async () => previewInvoice.click());
            assert.equal(requests.pop().data.document, 'invoice');
            await React.act(async () => includeInvoice.click());
            assert.equal(includeInvoice.checked, false);
            assert.equal(previewInvoice.disabled, true);
            assert.equal(document.querySelector('[aria-label$="PDF preview"]'), null);
            assert.equal(toolbar.querySelector('[aria-label="Preview Written Agreement"]').getAttribute('aria-pressed'), 'true');
            await React.act(async () => includeInvoice.click());
            assert.equal(includeInvoice.checked, true);
            assert.equal(previewInvoice.disabled, false);
            assert.equal(requests.length, before, 'Changing selection should send no request');
        } else {
            assert.equal(includeInvoice, null);
        }
        if (documentType === 'invoice') await change('Unit price (NZD)', '200');
        else await change('Professional fee (NZD)', '200');
        await click(documentType === 'invoice' ? 'Generate invoice' : 'Generate');
        assert.match(document.querySelector('[aria-label$="PDF preview"]').dataset.previewUrl, /^blob:/);
        assert.equal(requests.pop().url, `${workspace}/composer/${documentType}/employer-9/preview`);
        await click('Save as Draft');
        const save = requests.pop();
        assert.equal(save.method, 'put');
        if (documentType === 'engagement') assert.equal(save.data.with_invoice, true);
        await click('Close');
        assert.equal(document.querySelector('dialog'), null);
        await render({ ...composerProps, drafts: { data: [{ id: 5, employer: composerEmployer, job_check: null }] } }, DocumentIndex);
        await click('Open draft');
        assert.equal(field(documentType === 'invoice' ? 'Unit price (NZD)' : 'Professional fee (NZD)').value, '200');
        await click('Verify & Email');
        assert.match(document.querySelector('dialog').textContent, /employer@example\.test/);
        assert.match(document.querySelector('iframe[title="Employer email preview"]').srcdoc, /Review the attached invoice/);
        const attachment = document.querySelector('[aria-label="Preview email attachment: Invoice"]');
        await React.act(async () => attachment.click());
        assert.equal(document.querySelector('[aria-label="Invoice attachment preview"]').dataset.previewUrl,
            `${workspace}/composer/${documentType}/employer-9/review/documents/invoice?revision=saved-revision`);
        assert.equal(requests.length, before, 'Review must send no email');
        await click('Send email');
        assert.deepEqual(requests.pop(), { method: 'post', url: `${workspace}/composer/${documentType}/employer-9/send`, data: { token: 'reviewed' } });
        assert.equal(document.querySelector('dialog'), null);

        await render({ documentType, cases: { data: [] }, employers: [], staff: [], stages, search: '' });
        assert.match(document.body.textContent, /No eligible Job Checks match/);
        assert.match(document.body.textContent, /Choose an employer and Job Check/);
        assert.doesNotMatch(document.body.textContent, /Create Job Check/);

        await render({ documentType, cases: { data: [jobCheck] }, employers: [], staff: [], stages, search: '' });
        assert.equal(document.querySelector('h1').textContent, action);
        const choice = document.querySelector(`a[href="${workspace}/job-checks/15?document=${documentType}"]`);
        assert.equal(choice?.textContent, 'Cook');
        await change('Search by employer or role', 'Cook');
        await submit('Search');
        assert.deepEqual(requests.pop(), { method: 'get', url: `${workspace}/job-checks`, data: { search: 'Cook', document: documentType } });

        await render({
            documentType, jobCheck, engagementDates: { issued_date: '2026-12-09', due_date: '2026-12-16' },
            engagementTotals: { subtotal_cents: 171500, gst_cents: 12000, total_cents: 183500 },
            engagementAdvisers: [{ id: 7, name: 'Example Adviser', iaa_licence_number: '12345' }],
        });
        assert.match(document.body.textContent, /Example Employer · Cook/);
        assert.match(document.body.textContent, /Engagement and invoice fee draft/);
        assert.equal(field('Role title'), undefined);
        await change('Signing adviser', '7');
        const previewName = documentType === 'invoice' ? 'Preview invoice' : 'Preview agreement';
        const previewLink = [...document.querySelectorAll('a')].find(link => link.textContent === previewName);
        assert.equal(new URL(previewLink.href).pathname, `${basePath}/15/engagement/preview/${documentType === 'invoice' ? 'invoice' : 'agreement'}`);
        assert.equal(requests.length, before, 'Choosing or opening a document draft should send no write request');
    }
    await render({ section: 'inz-forms', categories: { inz1279: 'INZ 1279 declaration' }, documents: { data: [] } }, DocumentIndex);
    assert.match(document.querySelector('a[target="_blank"]').getAttribute('href'), /immigration\.govt\.nz.*inz1279\.pdf$/);
    assert.match(document.body.textContent, /No documents uploaded/);

    const layoutFile = path.resolve('resources/js/components/layout/ImmigrationLayout.jsx');
    const layoutModule = new Module(layoutFile, module);
    layoutModule.paths = module.paths;
    let nav, role = 'immigration';
    layoutModule.require = name => ({
        '@inertiajs/react': { usePage: () => ({ props: { auth: { user: { role } } } }) },
        './DashboardLayout': props => { nav = props.nav; return null; },
    }[name] ?? module.require(name));
    const layoutCode = buildSync({ entryPoints: [layoutFile], bundle: true, write: false, format: 'cjs',
        platform: 'node', jsx: 'automatic', packages: 'external', external: ['./DashboardLayout'] }).outputFiles[0].text;
    layoutModule._compile(layoutCode, layoutFile);
    const Layout = layoutModule.exports.default;
    await render({}, Layout);
    const employerIndex = nav.findIndex(item => item.name === 'Employer');
    assert.equal(nav[employerIndex - 1].name, 'Case');
    assert.equal(nav[employerIndex + 1].name, 'Students');
    assert.deepEqual(nav[employerIndex].children.map(item => item.name), ['List of Employers', 'Engagement', 'Invoice', 'INZ Forms']);
    role = 'lead';
    await render({}, Layout);
    assert.equal(nav.some(item => item.name === 'Employer'), false);
    await React.act(async () => root.unmount());
    console.log('PASS: Employer directory, private document links, and both document entry points.');
})().catch(error => { console.error(error); process.exitCode = 1; });
