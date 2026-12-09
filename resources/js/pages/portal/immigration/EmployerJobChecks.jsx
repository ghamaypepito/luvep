import { Head, Link, router, useForm } from "@inertiajs/react";
import { useState } from "react";
import { EmployerDocuments, EmployerDocumentUpload, employerDocumentActions, employerWorkspace as workspace } from "../../../components/immigration/EmployerDocuments";

const path = "/portal/immigration/employer-job-checks";
const inputClass = "w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm";
const panelClass = "rounded-xl border border-gray-200 bg-white p-5";
const primaryClass = "rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50";

const employerFields = [
    ["legal_name", "Legal company name"],
    ["trading_name", "Trading name"],
    ["employer_identifier", "NZBN or INZ employer ID"],
    ["business_activity", "Business products and services", "textarea"],
    ["accreditation_type", "Accreditation type", { standard: "Standard", high_volume: "High volume", other: "Other" }],
    ["accreditation_expires_on", "Accreditation expiry", "date"],
    ["approved_positions", "Approved positions", "number"],
];

const caseFields = [
    ["Role intake", [
        ["occupation_code", "ANZSCO or NOL occupation code"],
        ["positions", "Positions requested", "number"],
        ["work_location", "Work location"],
        ["guaranteed_hours", "Guaranteed hours per week", "decimal"],
        ["maximum_hours", "Maximum hours per week", "decimal"],
        ["wage_min", "Minimum hourly wage (NZD)", "decimal"],
        ["wage_max", "Maximum hourly wage (NZD)", "decimal"],
        ["job_requirements", "Experience and qualifications", "textarea"],
    ]],
    ["Onboarding", [
        ["engagement_status", "Engagement", { sent: "Sent", signed: "Signed" }],
        ["invoice_status", "Invoice", { unpaid: "Unpaid", paid: "Paid" }],
        ["inz1279_status", "INZ 1279", { requested: "Requested", received: "Received", verified: "Verified" }],
    ]],
    ["Advertising and INZ", [
        ["ad_url", "Live advertisement URL", "url"],
        ["ad_starts_on", "Advertisement start date", "date"],
        ["ad_closes_on", "Advertisement closing date", "date"],
        ["inz_reference", "INZ application or Job Check reference"],
        ["lodged_on", "Lodgement date", "date"],
        ["decision_on", "Decision date", "date"],
        ["token_expires_on", "Recorded token expiry", "date"],
        ["notes", "Internal case notes", "textarea"],
    ]],
];

function Field({ label, value, error, onChange, type = "text", required = false, disabled = false, placeholder = "Select an option" }) {
    const props = { className: inputClass, value: value ?? "", onChange: event => onChange(event.target.value), required, disabled, "aria-invalid": Boolean(error) };

    return (
        <label className="block space-y-1 text-sm font-medium text-gray-700">
            <span>{label}</span>
            {typeof type === "object" ? (
                <select {...props}>
                    <option value="">{placeholder}</option>
                    {Object.entries(type).map(([id, name]) => <option key={id} value={id}>{name}</option>)}
                </select>
            ) : type === "textarea" ? (
                <textarea {...props} rows={3} />
            ) : (
                <input {...props} type={type === "decimal" ? "number" : type} step={type === "decimal" ? "any" : undefined} />
            )}
            {error && <span className="block text-red-700" role="alert">{error}</span>}
        </label>
    );
}

export function EmployerForm({ employer, stages = {}, priorities }) {
    const fields = [
        ...employerFields,
        ["contact_name", "Employer contact"],
        ["contact_email", "Employer email", "email"],
        ["stage", "Employer stage", stages],
        ...(priorities ? [["priority", "Priority", priorities]] : []),
        ["internal_notes", "Internal employer notes", "textarea"],
    ];
    const initialStage = employer ? "" : (Object.keys(stages)[0] ?? "");
    const form = useForm(Object.fromEntries(fields.map(([key]) => [
        key, employer?.[key] ?? (key === "stage" ? initialStage : ""),
    ])));

    function submit(event) {
        event.preventDefault();
        if (employer) {
            form.patch(`${path}/employers/${employer.id}`, { preserveScroll: true });
        } else {
            form.post(`${path}/employers`, { preserveScroll: true, onSuccess: () => form.reset() });
        }
    }

    return (
        <form onSubmit={submit} className="mt-4 space-y-4">
            <div className="grid gap-4 sm:grid-cols-2">
                {fields.map(([key, label, type]) => (
                    <Field key={key} label={label} type={type} required={["legal_name", "employer_identifier"].includes(key)}
                        value={form.data[key]} error={form.errors[key]} onChange={value => form.setData(key, value)} />
                ))}
            </div>
            <button className={primaryClass} disabled={form.processing}>{employer ? "Save employer" : "Add employer"}</button>
        </form>
    );
}

function CaseList({ cases, employers, staff, canManage, stages, search, employerStages, documentType }) {
    const [query, setQuery] = useState(search);
    const documentQuery = documentType ? `?document=${documentType}` : "";
    const searchPath = documentType ? `${workspace}/job-checks` : path;
    const form = useForm({ employer_id: "", role_title: "", ...(canManage ? { assigned_to: "" } : {}) });
    const bind = key => ({ value: form.data[key], error: form.errors[key], onChange: value => form.setData(key, value) });

    return (
        <div className="space-y-4">
            {documentType && <div className="space-y-2">
                <Link href={`${workspace}/documents/${documentType}`} className="text-sm font-semibold text-teal-800 hover:underline">
                    Back to {documentType === "invoice" ? "Employer Invoices" : "Employer Engagement"}
                </Link>
                <p className="text-sm text-gray-700">Choose an employer and Job Check. The agreement and invoice are issued together.</p>
            </div>}
            {!documentType && canManage && <details className={panelClass}>
                <summary className="cursor-pointer font-semibold">Add employer</summary>
                <EmployerForm stages={employerStages} />
            </details>}
            {!documentType && employers.length > 0 && <details className={panelClass}>
                <summary className="cursor-pointer font-semibold">Create Job Check</summary>
                <form className="mt-4 space-y-4" onSubmit={event => { event.preventDefault(); form.post(path); }}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Employer" type={Object.fromEntries(employers.map(employer => [employer.id, employer.legal_name]))} required {...bind("employer_id")} />
                        <Field label="Role title" required {...bind("role_title")} />
                        {canManage && <Field label="Assigned to" type={Object.fromEntries(staff.map(person => [person.id, person.name]))}
                            placeholder="Assign to me" {...bind("assigned_to")} />}
                    </div>
                    <button className={primaryClass} disabled={form.processing}>Create Job Check</button>
                </form>
            </details>}
            <section className={panelClass}>
                <form className="mb-4 flex flex-wrap items-end gap-2" onSubmit={event => {
                    event.preventDefault();
                    router.get(searchPath, {
                        ...(query.trim() ? { search: query.trim() } : {}),
                        ...(documentType ? { document: documentType } : {}),
                    }, { preserveState: true });
                }}>
                    <Field label="Search by employer or role" type="search" value={query} onChange={setQuery} />
                    <button className={primaryClass}>Search</button>
                </form>
                {cases.data.length === 0 ? (
                    <p className="text-sm text-gray-600">
                        {documentType ? <>No eligible Job Checks match. Try clearing your search or open <Link
                            className="font-semibold text-teal-800 hover:underline" href={`${workspace}/job-checks`}>Employer Job Checks</Link> to create one.</>
                            : "No matching Job Checks."}
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-gray-500"><tr>
                                {["Role", "Employer", "Stage", "Assigned to"].map(heading => <th scope="col" className="p-3" key={heading}>{heading}</th>)}
                            </tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {cases.data.map(jobCheck => <tr key={jobCheck.id}>
                                    <td className="p-3"><Link className="font-semibold text-teal-800 hover:underline" href={`${workspace}/job-checks/${jobCheck.id}${documentQuery}`}>{jobCheck.role_title}</Link></td>
                                    <td className="p-3">{jobCheck.employer.legal_name}</td>
                                    <td className="p-3">{stages[jobCheck.stage]}</td>
                                    <td className="p-3">{jobCheck.assignee?.name ?? "Unassigned"}</td>
                                </tr>)}
                            </tbody>
                        </table>
                    </div>
                )}
                {(cases.prev_page_url || cases.next_page_url) && (
                    <nav aria-label="Job Check pages" className="mt-4 flex gap-4 text-sm text-teal-800">
                        {cases.prev_page_url && <Link href={cases.prev_page_url}>Previous page</Link>}
                        {cases.next_page_url && <Link href={cases.next_page_url}>Next page</Link>}
                    </nav>
                )}
            </section>
        </div>
    );
}

const formatNzd = new Intl.NumberFormat("en-NZ", { style: "currency", currency: "NZD" });

function EngagementPricing({ jobCheck, totals, canEdit }) {
    const pricing = jobCheck.engagement_pricing;
    const fields = [
        ["professional_fee", "Professional fee"],
        ["inz_fee", "INZ Job Check application fee"],
        ["advertising_fee", "Job advertising charge"],
    ];
    const form = useForm({
        ...Object.fromEntries(fields.map(([key]) => [key, pricing ? (pricing[`${key}_cents`] / 100).toFixed(2) : ""])),
        include_gst: pricing?.include_gst ?? false,
    });

    return <section className={panelClass}>
        <h2 className="mb-3 font-semibold">Engagement and invoice fee draft</h2>
        {canEdit && <form className="space-y-3" onSubmit={event => {
            event.preventDefault();
            form.patch(`${path}/${jobCheck.id}/engagement-pricing`, { preserveScroll: true });
        }}>
            <div className="grid gap-3 sm:grid-cols-3">
                {fields.map(([key, label]) => <label key={key} className="space-y-1 text-sm font-medium">
                    <span>{label} (NZD)</span>
                    <input className={inputClass} type="number" min="0" max="9999999" step="0.01" required value={form.data[key]}
                        onChange={event => form.setData(key, event.target.value)} />
                    {form.errors[key] && <span role="alert" className="text-red-800">{form.errors[key]}</span>}
                </label>)}
            </div>
            <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={form.data.include_gst} onChange={event => form.setData("include_gst", event.target.checked)} />
                Include GST on professional fee
            </label>
            <button className={primaryClass} disabled={form.processing}>Save fee draft</button>
        </form>}
        {totals && <dl className="mt-4 grid gap-3 border-t border-gray-200 pt-3 text-sm sm:grid-cols-3">
            {[["Saved subtotal", totals.subtotal_cents], ["GST", totals.gst_cents], ["Saved total", totals.total_cents]].map(([label, cents]) => (
                <div key={label}><dt className="text-gray-600">{label}</dt><dd className="font-semibold">{formatNzd.format(cents / 100)}</dd></div>
            ))}
        </dl>}
    </section>;
}

function EngagementDocuments({ jobCheck, engagement, advisers, dates, hasFees }) {
    const form = useForm({ adviser_id: "", ...dates });
    const email = useForm({});
    const endpoint = `${path}/${jobCheck.id}/engagement`;
    const preview = kind => `${endpoint}/preview/${kind}?${new URLSearchParams(form.data)}`;
    const ready = hasFees && form.data.adviser_id && form.data.issued_date && form.data.due_date >= form.data.issued_date;
    const fileUrl = id => `${workspace}/files/${id}`;

    return <section className={panelClass}>
        <h2 className="mb-3 font-semibold">Engagement documents</h2>
        {engagement ? <div className="space-y-2 text-sm">
            <p>{engagement.invoice_number} · {engagement.signed_at ? "Signed by employer" : "Awaiting employer signature"}</p>
            <div className="flex flex-wrap gap-4 font-semibold text-teal-800">
                <a href={fileUrl(engagement.agreement_document_id)}>Download issued agreement</a>
                {engagement.invoice_document_id && <a href={fileUrl(engagement.invoice_document_id)}>Download invoice</a>}
                {engagement.signed_document_id && <a href={fileUrl(engagement.signed_document_id)}>Download signed agreement</a>}
            </div>
            <button type="button" className={primaryClass} disabled={email.processing} onClick={() => {
                if (window.confirm("Email the agreement and invoice to the employer’s portal account?")) {
                    email.post(`${endpoint}/email`, { preserveScroll: true });
                }
            }}>Email agreement and invoice</button>
            {email.errors.email_engagement && <p role="alert" className="text-red-800">{email.errors.email_engagement}</p>}
        </div> : <form className="space-y-3" onSubmit={event => {
            event.preventDefault();
            form.post(endpoint, { preserveScroll: true });
        }}>
            <div className="grid gap-3 sm:grid-cols-3">
                <Field label="Signing adviser" required type={Object.fromEntries(advisers.map(adviser => [adviser.id, `${adviser.name} · ${adviser.iaa_licence_number}`]))}
                    value={form.data.adviser_id} error={form.errors.adviser_id} onChange={value => form.setData("adviser_id", value)} />
                {[["issued_date", "Issue date"], ["due_date", "Due date"]].map(([key, label]) => <Field key={key} label={label} type="date" required
                    value={form.data[key]} error={form.errors[key]} onChange={value => form.setData(key, value)} />)}
            </div>
            {!hasFees && <p className="text-sm text-gray-600">Save the fee draft to preview and issue documents.</p>}
            {advisers.length === 0 && <p className="text-sm text-gray-600">No adviser with a current licence is available.</p>}
            {form.errors.engagement && <p role="alert" className="text-sm text-red-800">{form.errors.engagement}</p>}
            <div className="flex flex-wrap items-center gap-4 text-sm">
                {ready && <>
                    <a className="font-semibold text-teal-800 underline" href={preview("agreement")} target="_blank" rel="noreferrer">Preview agreement</a>
                    <a className="font-semibold text-teal-800 underline" href={preview("invoice")} target="_blank" rel="noreferrer">Preview invoice</a>
                </>}
                <button className={primaryClass} disabled={!ready || form.processing}>Issue to Employer Portal</button>
            </div>
        </form>}
    </section>;
}

function CaseDetail({ jobCheck, stages, canManage, canEditJobCheck, staff, employerStages, documents = [], documentCategories, engagementTotals,
    engagement, engagementAdvisers = [], engagementDates }) {
    const employer = jobCheck.employer;
    const form = useForm({
        role_title: jobCheck.role_title,
        stage: jobCheck.stage,
        ...(canManage ? { assigned_to: jobCheck.assigned_to ?? "" } : {}),
        details: { ...jobCheck.details },
    });
    const bind = key => ({ value: form.data[key], error: form.errors[key], onChange: value => form.setData(key, value) });

    return (
        <div className="space-y-4">
            <Link href={`${workspace}/${employer.id}`} className="text-sm font-semibold text-teal-800 hover:underline">Back to {employer.legal_name}</Link>
            <section className={panelClass}>
                <h2 className="font-semibold">{employer.legal_name}</h2>
                <dl className="mt-3 grid gap-3 text-sm sm:grid-cols-3">
                    <div><dt className="text-gray-500">NZBN or INZ employer ID</dt><dd>{employer.employer_identifier}</dd></div>
                    <div><dt className="text-gray-500">Accreditation expiry</dt><dd>{employer.accreditation_expires_on ?? "Not recorded"}</dd></div>
                    <div><dt className="text-gray-500">Approved positions</dt><dd>{employer.approved_positions ?? "Not recorded"}</dd></div>
                </dl>
                {canManage && <details className="mt-4">
                    <summary className="cursor-pointer text-sm font-semibold">Edit employer</summary>
                    <EmployerForm employer={employer} stages={employerStages} />
                </details>}
            </section>
            <form className="space-y-4" onSubmit={event => {
                event.preventDefault();
                form.patch(`${path}/${jobCheck.id}`, { preserveScroll: true });
            }}>
                {!canEditJobCheck && <p className="text-sm text-gray-600">Only the assigned staff member or a manager can edit this Job Check.</p>}
                <fieldset disabled={!canEditJobCheck} className="space-y-4">
                <section className={panelClass}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Role title" required {...bind("role_title")} />
                        <Field label="Stage" type={stages} required {...bind("stage")} />
                        {canManage && <Field label="Assigned to" type={Object.fromEntries(staff.map(person => [person.id, person.name]))}
                            placeholder="Unassigned" {...bind("assigned_to")} />}
                    </div>
                </section>
                {caseFields.map(([title, fields]) => <section className={panelClass} key={title}>
                    <h2 className="mb-4 font-semibold">{title}</h2>
                    <div className="grid gap-4 sm:grid-cols-2">
                        {fields.map(([key, label, type]) => (
                            <Field key={key} label={label} type={type} value={form.data.details[key]} error={form.errors[`details.${key}`]}
                                disabled={key === "engagement_status" && Boolean(engagement)}
                                onChange={value => form.setData("details", { ...form.data.details, [key]: value })} />
                        ))}
                    </div>
                </section>)}
                {form.errors.details && <p role="alert" className="text-sm text-red-700">{form.errors.details}</p>}
                {canEditJobCheck && <button className={primaryClass} disabled={form.processing}>Save Job Check</button>}
                </fieldset>
            </form>
            {(canEditJobCheck || engagementTotals) && <EngagementPricing jobCheck={jobCheck} totals={engagementTotals} canEdit={canEditJobCheck && !engagement} />}
            {canEditJobCheck && engagementDates && <EngagementDocuments jobCheck={jobCheck} engagement={engagement}
                advisers={engagementAdvisers} dates={engagementDates} hasFees={Boolean(engagementTotals)} />}
            {documentCategories && canEditJobCheck && <section className={panelClass}>
                <h2 className="mb-4 font-semibold">Job Check documents</h2>
                <EmployerDocuments documents={documents} categories={documentCategories} />
                <EmployerDocumentUpload action={`${path}/${jobCheck.id}/documents`} categories={documentCategories} />
            </section>}
        </div>
    );
}

export default function EmployerJobChecks(props) {
    const { jobCheck, documentType } = props;
    const action = employerDocumentActions[documentType];
    const title = action ?? jobCheck?.role_title ?? "Employer Job Checks";

    return (
        <div className="mx-auto max-w-6xl space-y-4 px-4 py-6">
            <Head title={title} />
            <h1 className="text-2xl font-bold text-gray-900">{title}</h1>
            {jobCheck && action ? (
                <div key={jobCheck.id} className="space-y-4">
                    <div className="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm">
                        <Link className="font-semibold text-teal-800 hover:underline" href={`${workspace}/job-checks?document=${documentType}`}>Choose another Job Check</Link>
                        <Link className="font-semibold text-teal-800 hover:underline" href={`${workspace}/job-checks/${jobCheck.id}`}>View full Job Check</Link>
                    </div>
                    <p className="text-sm text-gray-700">{jobCheck.employer.legal_name} · {jobCheck.role_title}</p>
                    <EngagementPricing jobCheck={jobCheck} totals={props.engagementTotals} canEdit={!props.engagement} />
                    <EngagementDocuments jobCheck={jobCheck} engagement={props.engagement} advisers={props.engagementAdvisers}
                        dates={props.engagementDates} hasFees={Boolean(props.engagementTotals)} />
                </div>
            ) : jobCheck ? <CaseDetail key={jobCheck.id} {...props} /> : <CaseList key={documentType ?? "cases"} {...props} />}
        </div>
    );
}
