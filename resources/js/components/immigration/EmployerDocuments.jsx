import { Link, useForm } from "@inertiajs/react";
import { useRef } from "react";

export const employerWorkspace = "/portal/immigration/employers";
export const employerDocumentActions = { engagement: "New engagement", invoice: "New invoice" };

export function EmployerPagination({ collection }) {
    if (!collection.prev_page_url && !collection.next_page_url) return null;
    return <nav className="mt-4 flex gap-4 text-sm font-medium text-teal-800" aria-label="Page navigation">
        {collection.prev_page_url && <Link href={collection.prev_page_url}>Previous page</Link>}
        {collection.next_page_url && <Link href={collection.next_page_url}>Next page</Link>}
    </nav>;
}

export function EmployerDocuments({ documents, categories, showEmployer = false, showDate = false }) {
    if (!documents.length) return <p className="text-sm text-gray-600">No documents uploaded.</p>;
    return <ul className="divide-y divide-gray-100">
        {documents.map(document => <li key={document.id} className="flex flex-wrap items-start justify-between gap-3 py-3 text-sm">
            <div className="min-w-0 break-words">
                <p className="font-medium">{document.original_name}</p>
                <p className="text-gray-600">{categories[document.category]}</p>
                {showDate && document.created_at && <time dateTime={document.created_at} className="text-xs text-gray-600">
                    {new Date(document.created_at).toLocaleDateString("en-NZ", { timeZone: "Pacific/Auckland" })}
                </time>}
                {showEmployer && <>
                    <Link className="text-teal-800 hover:underline" href={`${employerWorkspace}/${document.employer.id}`}>{document.employer.legal_name}</Link>
                    {document.job_check && <> · <Link className="text-teal-800 hover:underline" href={`${employerWorkspace}/job-checks/${document.job_check.id}`}>{document.job_check.role_title}</Link></>}
                </>}
            </div>
            <a className="font-medium text-teal-800 hover:underline" href={`${employerWorkspace}/files/${document.id}`} aria-label={`Download ${document.original_name}`}>Download</a>
        </li>)}
    </ul>;
}

export function EmployerDocumentUpload({ action, categories }) {
    const keys = Object.keys(categories);
    const form = useForm({ category: keys.length === 1 ? keys[0] : "", file: null });
    const input = useRef(null);

    function submit(event) {
        event.preventDefault();
        form.post(action, {
            preserveScroll: true,
            forceFormData: true,
            onSuccess() {
                form.reset();
                input.current.value = "";
            },
        });
    }

    return <form className="mt-4 flex flex-wrap items-end gap-3" onSubmit={submit}>
        <label className="space-y-1 text-sm font-medium">
            <span className="block">Document type</span>
            <select className="rounded-lg border border-gray-200 px-2 py-2" required value={form.data.category} onChange={event => form.setData("category", event.target.value)}>
                <option value="">Choose a type</option>
                {Object.entries(categories).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </select>
            {form.errors.category && <span className="block text-red-700" role="alert">{form.errors.category}</span>}
        </label>
        <label className="space-y-1 text-sm font-medium">
            <span className="block">File (PDF or DOCX, up to 10 MB)</span>
            <input type="file" ref={input} required accept=".pdf,.docx" onChange={event => form.setData("file", event.target.files[0] ?? null)} />
            {form.errors.file && <span className="block text-red-700" role="alert">{form.errors.file}</span>}
        </label>
        <button type="submit" className="rounded-lg bg-teal-800 px-3 py-2 text-sm font-semibold text-white disabled:opacity-60" disabled={form.processing}>Upload document</button>
    </form>;
}
