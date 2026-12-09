import { Head, Link, router } from "@inertiajs/react";
import { useState } from "react";
import EmployerDocumentComposer from "../../../components/immigration/EmployerDocumentComposer";
import { EmployerDocuments, EmployerPagination, employerDocumentActions, employerWorkspace } from "../../../components/immigration/EmployerDocuments";

const headings = { engagement: "Employer Engagement", invoice: "Employer Invoices", "inz-forms": "Employer INZ Forms" };

export default function EmployerDocumentIndex({ section, categories, documents, drafts, advisers, dates }) {
    const title = headings[section];
    const action = employerDocumentActions[section];
    const [composer, setComposer] = useState(null);
    const [notice, setNotice] = useState("");
    const refresh = () => router.reload({ only: ["drafts", "documents"] });
    return <main className="mx-auto max-w-6xl space-y-4 px-4 py-6">
        <Head title={title} />
        <h1 className="text-2xl font-bold text-gray-900">{title}</h1>
        {action && <button type="button" className="inline-block rounded-lg bg-teal-800 px-3 py-2 text-sm font-semibold text-white"
            onClick={() => { setNotice(""); setComposer({ section, job: null }); }}>{action}</button>}
        {notice && <p role="status" className="text-sm font-medium text-teal-800">{notice}</p>}
        {action && drafts?.data.length > 0 && <section className="rounded-xl border border-gray-200 bg-white p-5">
            <h2 className="mb-2 font-semibold">Drafts</h2>
            <ul className="divide-y divide-gray-100">
                {drafts.data.map(({ id, job_check: job, employer }) => <li key={id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                    <span>{job ? job.employer.legal_name + " · " + job.role_title : employer.legal_name}</span>
                    <button type="button" className="font-semibold text-teal-800 underline"
                        onClick={() => { setNotice(""); setComposer({ section, job: job ?? { id: "employer-" + employer.id, employer } }); }}>Open draft</button>
                </li>)}
            </ul>
            <EmployerPagination collection={drafts} />
        </section>}
        {composer?.section === section && <EmployerDocumentComposer section={section} advisers={advisers} dates={dates}
            initialJob={composer.job} onClose={() => setComposer(null)} onSaved={refresh} onSent={() => {
                setComposer(null);
                setNotice("Documents emailed to the employer.");
                refresh();
            }} />}
        {section === "inz-forms" && <p className="text-sm text-gray-700">Upload a document from its <Link className="font-semibold text-teal-800 hover:underline" href={`${employerWorkspace}/job-checks`}>Job Check record</Link>.</p>}
        {section === "inz-forms" && <a className="inline-block text-sm font-semibold text-teal-800 hover:underline"
            href="https://www.immigration.govt.nz/assets/inz/documents/forms-and-guides/inz1279.pdf"
            target="_blank" rel="noreferrer">Download the blank INZ 1279 form</a>}
        <section className="rounded-xl border border-gray-200 bg-white p-5">
            <EmployerDocuments documents={documents.data} categories={categories} showEmployer />
            <EmployerPagination collection={documents} />
        </section>
    </main>;
}
