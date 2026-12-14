import { Head, Link, useForm, usePage } from "@inertiajs/react";
import { useState } from "react";
import AgreementSignModal from "../components/AgreementSignModal";
import { EmployerPagination } from "../components/immigration/EmployerDocuments";

function documentsUrl(id) {
    return `/portal/employer/engagements/${id}`;
}

function EngagementLinks({ engagement, onSign }) {
    if (!engagement) return null;
    const url = documentsUrl(engagement.id);

    return <div className="flex flex-wrap items-center gap-4 font-semibold text-teal-800">
        <a href={url + "/agreement"} target="_blank" rel="noreferrer" className="underline">Review agreement</a>
        {engagement.invoice_document_id && <a href={url + "/invoice"} target="_blank" rel="noreferrer" className="underline">View invoice</a>}
        {engagement.signed_at
            ? <a href={url + "/signed"} target="_blank" rel="noreferrer" className="underline">View signed agreement</a>
            : <button type="button" className="rounded-lg bg-teal-800 px-3 py-2 text-white" onClick={() => onSign(engagement.id)}>Sign agreement</button>}
    </div>;
}

function StandaloneInvoiceLink({ invoice }) {
    return invoice && <a href={`/portal/employer/invoices/${invoice.id}`} target="_blank" rel="noreferrer"
        className="font-semibold text-teal-800 underline">View invoice {invoice.number}</a>;
}

export default function EmployerClientDashboard({ employer, employerEngagement, employerInvoice, jobChecks, stages }) {
    const form = useForm({ current_password: "", password: "", password_confirmation: "" });
    const { flash } = usePage().props;
    const [signing, setSigning] = useState(null);
    const fields = { current_password: "Current password", password: "New password", password_confirmation: "Confirm new password" };

    return <main className="mx-auto max-w-4xl space-y-5 p-6">
        <Head title="Employer Portal" />
        <header className="flex flex-wrap items-center justify-between gap-4">
            <h1 className="text-2xl font-bold">{employer.legal_name}</h1>
            <Link href="/logout" method="post" as="button" className="text-sm font-semibold text-teal-800">Log out</Link>
        </header>
        {flash?.success && <p role="status" className="text-sm font-medium text-teal-800">{flash.success}</p>}
        {(employerEngagement || employerInvoice) && <section className="space-y-3 rounded-xl border bg-white p-5 text-sm">
            <h2 className="font-semibold">Your employer documents</h2>
            <EngagementLinks engagement={employerEngagement} onSign={setSigning} />
            <StandaloneInvoiceLink invoice={employerInvoice} />
        </section>}
        <section className="rounded-xl border bg-white p-5">
            <h2 className="mb-3 font-semibold">Your Job Checks</h2>
            {jobChecks.data.length ? <ul className="divide-y">
                {jobChecks.data.map(job => <li key={job.id} className="space-y-2 py-3 text-sm">
                    <div className="flex justify-between gap-3"><span className="font-semibold">{job.role_title}</span><span>{stages[job.stage]}</span></div>
                    <EngagementLinks engagement={job.engagement} onSign={setSigning} />
                    <StandaloneInvoiceLink invoice={job.standalone_invoice} />
                </li>)}
            </ul> : <p className="text-sm text-gray-600">No Job Checks on file.</p>}
            <EmployerPagination collection={jobChecks} />
        </section>
        <details className="rounded-xl border bg-white p-5">
            <summary className="cursor-pointer font-semibold">Change password</summary>
            <form className="mt-4 max-w-sm space-y-3" onSubmit={event => {
                event.preventDefault();
                form.post("/portal/employer/password", { onSuccess: () => form.reset() });
            }}>
                {Object.entries(fields).map(([key, label]) => <label key={key} className="block text-sm">
                    {label}
                    <input className="mt-1 block w-full rounded-lg border p-2" type="password" required value={form.data[key]}
                        autoComplete={key === "current_password" ? "current-password" : "new-password"} onChange={event => form.setData(key, event.target.value)} />
                    {form.errors[key] && <span role="alert" className="text-red-800">{form.errors[key]}</span>}
                </label>)}
                <button className="rounded-lg bg-teal-800 px-3 py-2 text-sm font-semibold text-white" disabled={form.processing}>Update password</button>
            </form>
        </details>
        {signing && <AgreementSignModal postUrl={`${documentsUrl(signing)}/sign`} requireTerms
            reviewUrl={`${documentsUrl(signing)}/agreement`} title="Sign as an authorised employer representative"
            termsLabel="I have reviewed the Letter of Engagement, agree to its terms, and am authorised to sign for this employer."
            extraFields={[{ key: "signer_title", label: "Position or title" }]} onClose={() => setSigning(null)} />}
    </main>;
}
