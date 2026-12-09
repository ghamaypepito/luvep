import { Head, Link } from "@inertiajs/react";
import { EmployerDocuments, EmployerPagination, employerDocumentActions, employerWorkspace } from "../../../components/immigration/EmployerDocuments";

const headings = { engagement: "Employer Engagement", invoice: "Employer Invoices", "inz-forms": "Employer INZ Forms" };

export default function EmployerDocumentIndex({ section, categories, documents }) {
    const title = headings[section];
    const action = employerDocumentActions[section];
    return <main className="mx-auto max-w-6xl space-y-4 px-4 py-6">
        <Head title={title} />
        <h1 className="text-2xl font-bold text-gray-900">{title}</h1>
        {action && <Link className="inline-block rounded-lg bg-teal-800 px-3 py-2 text-sm font-semibold text-white"
            href={`${employerWorkspace}/job-checks?document=${section}`}>{action}</Link>}
        <p className="text-sm text-gray-700">Upload a document from its <Link className="font-semibold text-teal-800 hover:underline" href={`${employerWorkspace}/job-checks`}>Job Check record</Link>.</p>
        {section === "inz-forms" && <a className="inline-block text-sm font-semibold text-teal-800 hover:underline"
            href="https://www.immigration.govt.nz/assets/inz/documents/forms-and-guides/inz1279.pdf"
            target="_blank" rel="noreferrer">Download the blank INZ 1279 form</a>}
        <section className="rounded-xl border border-gray-200 bg-white p-5">
            <EmployerDocuments documents={documents.data} categories={categories} showEmployer />
            <EmployerPagination collection={documents} />
        </section>
    </main>;
}
