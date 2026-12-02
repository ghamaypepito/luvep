import { Head, Link, router, usePage } from "@inertiajs/react";
import { useState } from "react";
import { toast } from "sonner";
import { EmployerDocuments, EmployerDocumentUpload, EmployerPagination, employerWorkspace } from "../../../components/immigration/EmployerDocuments";
import { EmployerForm } from "./EmployerJobChecks";

const panel = "rounded-xl border border-gray-200 bg-white p-5";
const link = "font-semibold text-teal-800 hover:underline";
const date = new Intl.DateTimeFormat("en-NZ", { dateStyle: "medium", timeZone: "Pacific/Auckland" });

function PortalAccess({ employer }) {
    const [saving, setSaving] = useState(false);
    if (employer.portal_account_exists) return <span className="text-gray-600">Portal account created</span>;
    if (employer.portal_requested_at) return <span className="text-gray-600">Portal access requested</span>;
    if (!employer.contact_email) return <span className="text-gray-600">Add an email for portal access</span>;
    return <button type="button" className={link} disabled={saving} onClick={() => {
        setSaving(true);
        router.post(`${employerWorkspace}/${employer.id}/request-access`, {}, {
            preserveScroll: true,
            onError: errors => toast.error(errors.error || "Could not request employer portal access."),
            onFinish: () => setSaving(false),
        });
    }}>Request portal access</button>;
}

function Directory({ employers, search, canManage, employerStages, employerStageOptions }) {
    const [query, setQuery] = useState(search);
    return <>
        <div className="flex flex-wrap items-center justify-between gap-3">
            <form className="flex flex-wrap items-end gap-2" onSubmit={event => {
                event.preventDefault();
                router.get(employerWorkspace, query.trim() ? { search: query.trim() } : {}, { preserveState: true });
            }}>
                <label className="space-y-1 text-sm font-medium">
                    <span className="block">Search employer name or identifier</span>
                    <input type="search" className="rounded-lg border border-gray-200 px-3 py-2" value={query} onChange={event => setQuery(event.target.value)} />
                </label>
                <button className="rounded-lg bg-teal-800 px-4 py-2 text-sm font-semibold text-white">Search</button>
            </form>
            <Link href={`${employerWorkspace}/job-checks`} className={link}>Job Check pipeline</Link>
        </div>
        {canManage && <details className={panel}>
            <summary className="cursor-pointer font-semibold">Add employer</summary>
            <EmployerForm stages={employerStageOptions} />
        </details>}
        <section className={panel}>
            {employers.data.length === 0 ? <p className="text-sm text-gray-600">No matching employers.</p> : <div className="overflow-x-auto">
                <table className="w-full text-left text-sm">
                    <thead className="border-b text-gray-600"><tr>
                        {["Employer", "Stage", "Accreditation documents", "Job Checks", "Updated", "Actions"].map(label => <th key={label} scope="col" className="p-3">{label}</th>)}
                    </tr></thead>
                    <tbody className="divide-y divide-gray-100">
                        {employers.data.map(employer => <tr key={employer.id}>
                            <td className="p-3">
                                <Link href={`${employerWorkspace}/${employer.id}`} className={link}>{employer.legal_name}</Link>
                                <p className="text-gray-600">{employer.employer_identifier}</p>
                            </td>
                            <td className="p-3">{employerStages[employer.stage] ?? "Not set"}</td>
                            <td className="p-3">{Number(employer.accreditation_document_count) > 0 ? "On file" : "Missing evidence"}</td>
                            <td className="p-3">{employer.job_checks_count}</td>
                            <td className="p-3">{employer.updated_at ? date.format(new Date(employer.updated_at)) : "—"}</td>
                            <td className="space-y-1 p-3">
                                <Link href={`${employerWorkspace}/${employer.id}`} className={link} aria-label={`Open ${employer.legal_name}`}>Open</Link>
                                <div><PortalAccess employer={employer} /></div>
                            </td>
                        </tr>)}
                    </tbody>
                </table>
            </div>}
            <EmployerPagination collection={employers} />
        </section>
    </>;
}

function Profile({ employer, employerStages, employerStageOptions, jobStages, jobChecks, canManage, categories, documents }) {
    const details = [
        ["Trading name", employer.trading_name],
        ["NZBN or INZ employer ID", employer.employer_identifier],
        ["Stage", employerStages[employer.stage]],
        ["Employer contact", employer.contact_name],
        ["Employer email", employer.contact_email],
        ["Accreditation expiry", employer.accreditation_expires_on],
        ["Approved positions", employer.approved_positions],
    ];

    return <>
        <Link href={employerWorkspace} className={link}>Back to employers</Link>
        <section className={panel}>
            <h2 className="font-semibold">Employer overview</h2>
            <div className="mt-2 text-sm"><PortalAccess employer={employer} /></div>
            <dl className="mt-3 grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                {details.map(([label, value]) => <div key={label} className="break-words">
                    <dt className="text-gray-600">{label}</dt><dd className="font-medium">{value ?? "Not recorded"}</dd>
                </div>)}
            </dl>
            {employer.business_activity && <div className="mt-4 text-sm">
                <h3 className="font-medium">Business products and services</h3>
                <p className="whitespace-pre-wrap">{employer.business_activity}</p>
            </div>}
            {employer.internal_notes && <div className="mt-4 text-sm">
                <h3 className="font-medium">Internal notes</h3>
                <p className="whitespace-pre-wrap">{employer.internal_notes}</p>
            </div>}
            {canManage && <details className="mt-4">
                <summary className="cursor-pointer text-sm font-semibold">Edit employer</summary>
                <EmployerForm employer={employer} stages={employerStageOptions} />
            </details>}
        </section>
        <section className={panel}>
            <h2 className="mb-3 font-semibold">Accreditation evidence</h2>
            <EmployerDocuments documents={documents} categories={categories} />
            {canManage && <EmployerDocumentUpload action={`${employerWorkspace}/${employer.id}/documents`} categories={{ accreditation: categories.accreditation }} />}
        </section>
        <section className={panel}>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-semibold">Job Checks</h2>
                <Link href={`${employerWorkspace}/job-checks`} className={link}>Open Job Check pipeline</Link>
            </div>
            {jobChecks.data.length ? <ul className="divide-y text-sm">
                {jobChecks.data.map(job => <li key={job.id} className="flex flex-wrap justify-between gap-2 py-3">
                    <Link href={`${employerWorkspace}/job-checks/${job.id}`} className={link}>{job.role_title}</Link>
                    <span>{jobStages[job.stage]} · {job.assignee?.name ?? "Unassigned"}</span>
                </li>)}
            </ul> : <p className="text-sm text-gray-600">No Job Checks to display.</p>}
            <EmployerPagination collection={jobChecks} />
        </section>
    </>;
}

export default function EmployerDirectory(props) {
    const title = props.employer?.legal_name ?? "List of Employers";
    const { auth } = usePage().props;
    return <main className="mx-auto max-w-6xl space-y-4 px-4 py-6">
        <Head title={title} />
        <h1 className="text-2xl font-bold text-gray-900">{title}</h1>
        {auth?.modules?.includes("employer_portal_invitation") &&
            <Link href="/admin/portal-invitations/employers" className={`${link} inline-block text-sm`}>Employer Portal Invitations</Link>}
        {props.employer ? <Profile key={props.employer.id} {...props} /> : <Directory {...props} />}
    </main>;
}
