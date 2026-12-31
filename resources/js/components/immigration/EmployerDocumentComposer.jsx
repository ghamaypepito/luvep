import axios from "axios";
import { useEffect, useId, useRef, useState } from "react";
import { FileSignature, ReceiptText, X } from "lucide-react";
import { employerWorkspace } from "./EmployerDocuments";
import PdfDocumentPreview from "./PdfDocumentPreview";

const fieldClass = "mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 disabled:bg-gray-100";
const secondary = "rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-gray-800 disabled:opacity-50";
const primary = "rounded-lg bg-slate-900 px-3 py-2 text-sm font-semibold text-white disabled:opacity-50";
const feeFields = { professional_fee: "Professional fee", inz_fee: "INZ fee", advertising_fee: "Advertising fee" };
const emptyItem = { description: "", quantity: 1, unit_price: "", taxable: true };

async function errorText(error) {
    let data = error.response?.data;
    if (data instanceof Blob) {
        try { data = JSON.parse(await data.text()); } catch { data = null; }
    }
    return Object.values(data?.errors ?? {}).flat()[0] ?? "The request could not be completed. Please try again.";
}

function Input({ label, ...props }) {
    return <label className="block text-sm font-medium text-gray-700">
        {label}<input className={fieldClass} {...props} />
    </label>;
}

export default function EmployerDocumentComposer({ section, advisers, dates, initialJob, onClose, onSaved, onSent }) {
    const dialog = useRef(null);
    const titleId = useId();
    const [job, setJob] = useState(initialJob);
    const [busy, setBusy] = useState(false);
    const [search, setSearch] = useState("");
    const [matches, setMatches] = useState(null);
    const [searchError, setSearchError] = useState("");
    const [retry, setRetry] = useState(0);
    const engagement = section === "engagement";
    const title = engagement ? "New engagement documents" : "New invoice";
    const Icon = engagement ? FileSignature : ReceiptText;
    const endpoint = employerWorkspace + "/composer/" + section;

    useEffect(() => {
        const element = dialog.current;
        element.showModal();
        return () => element.close();
    }, []);

    useEffect(() => {
        if (job) return;
        const controller = new AbortController();
        const timer = setTimeout(async () => {
            try {
                const { data } = await axios.get(endpoint + "/jobs", { params: { search }, signal: controller.signal });
                if (!controller.signal.aborted) setMatches(data);
            } catch {
                if (!controller.signal.aborted) setSearchError("Employers and Job Checks could not be loaded.");
            }
        }, 200);
        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [endpoint, search, job, retry]);

    function searchJobs(value) {
        setMatches(null);
        setSearchError("");
        setSearch(value);
    }

    const picker = !job && <div className="space-y-3">
        <Input label="Employer" placeholder="Search by employer, identifier, or Job Check role…" value={search} maxLength={120}
            onChange={event => searchJobs(event.target.value)} />
        {searchError ? <div role="alert" className="text-sm text-red-700">{searchError}{" "}
            <button type="button" className="underline" onClick={() => { setSearchError(""); setRetry(value => value + 1); }}>Retry</button>
        </div> : matches === null ? <p role="status" className="text-sm text-gray-600">Loading employers…</p>
            : matches.length ? <ul className="max-h-52 divide-y overflow-y-auto rounded-lg border border-gray-200">
                {matches.map(match => <li key={match.id}>
                    <button type="button" className="block w-full px-3 py-2 text-left hover:bg-gray-50" onClick={() => setJob(match)}>
                        <span className="block text-sm font-semibold">{match.employer.legal_name}</span>
                        <span className="block text-xs text-gray-600">{match.role_title ? "Job Check · " + match.role_title : "Employer record"}</span>
                    </button>
                </li>)}
            </ul> : <p className="text-sm text-gray-600">{search.trim()
                ? "No available employers or Job Checks match your search."
                : "No available employers or Job Checks."}</p>}
    </div>;

    return <dialog ref={dialog} aria-labelledby={titleId} onCancel={event => {
        event.preventDefault();
        if (!busy) onClose();
    }} className="m-auto h-[96dvh] max-h-none w-[98vw] max-w-none overflow-hidden rounded-xl bg-white shadow-xl backdrop:bg-black/50">
        <div className="flex h-full flex-col">
            <header className="flex items-center justify-between border-b border-gray-200 px-4 py-3">
                <h2 id={titleId} className="flex items-center gap-2 font-semibold"><Icon size={17} />{title}</h2>
                <button type="button" aria-label="Close composer" disabled={busy} onClick={onClose} className="rounded p-1 text-gray-600"><X size={20} /></button>
            </header>
            <JobComposer key={job?.id ?? "picker"} {...{ engagement, advisers, dates, job, picker, busy, setBusy, onClose, onSaved, onSent }}
                url={job ? endpoint + "/" + job.id : null} chooseAnother={() => { searchJobs(""); setJob(null); }} />
        </div>
    </dialog>;
}

function defaultSettings(engagement, advisers, dates, job, pricing) {
    return {
        ...dates,
        include_gst: pricing?.include_gst ?? true,
        ...(engagement ? {
            adviser_id: advisers[0]?.id ?? "",
            with_invoice: true,
            ...Object.fromEntries(Object.keys(feeFields).map(key => [key, (pricing?.[key + "_cents"] ?? 0) / 100])),
        } : { items: [{ ...emptyItem, description: job?.role_title ? "Job Check professional fee" : "Employer professional fee" }] }),
    };
}

function EmployerEmailReview({ review }) {
    const [document, setDocument] = useState(null);
    const attachments = review.documents ?? review.attachments.map(label => ({ label }));

    return <div className="flex min-h-0 flex-1 flex-col overflow-auto p-5 text-sm">
        <div className="shrink-0 space-y-2">
            <h3 className="text-lg font-semibold">Review email</h3>
            <p><strong>To</strong> {review.recipient}</p>
            <p><strong>Subject</strong> {review.subject}</p>
            <p><strong>Total</strong> {new Intl.NumberFormat("en-NZ", { style: "currency", currency: "NZD" }).format(review.totals.total_cents / 100)}</p>
            {review.number_pending && <p className="text-xs text-gray-600">The document reference is assigned when you send.</p>}
            <div className="flex flex-wrap items-center gap-2 pb-2">
                {review.html && <button type="button" className={secondary} aria-pressed={document === null}
                    onClick={() => setDocument(null)}>Email message</button>}
                <h4 className="sr-only">PDF attachments</h4>
                <ul className="flex flex-wrap items-center gap-2">
                    {attachments.map(attachment => <li key={attachment.label}>
                        {attachment.url ? <button type="button" className={secondary} aria-label={`Preview email attachment: ${attachment.label}`}
                            aria-pressed={document?.url === attachment.url} onClick={() => setDocument(attachment)}>{attachment.label}</button> : attachment.label}
                    </li>)}
                </ul>
            </div>
        </div>
        {document ? <PdfDocumentPreview key={document.url} title={`${document.label} attachment preview`}
            url={document.url} className="min-h-56 flex-1 rounded-lg border border-gray-200" />
            : review.html && <iframe title="Employer email preview" srcDoc={review.html} sandbox=""
                className="min-h-44 w-full flex-1 rounded-lg border border-gray-200 bg-white" />}
    </div>;
}

function JobComposer({ engagement, advisers, dates, job, picker, url, chooseAnother, busy, setBusy, onClose, onSaved, onSent }) {
    const [settings, setSettings] = useState(() => job ? null : defaultSettings(engagement, advisers, dates));
    const [revision, setRevision] = useState(null);
    const [locked, setLocked] = useState(false);
    const [sent, setSent] = useState(false);
    const [invoiceNumber, setInvoiceNumber] = useState(null);
    const [dirty, setDirty] = useState(false);
    const [error, setError] = useState("");
    const [status, setStatus] = useState("");
    const [review, setReview] = useState(null);
    const [preview, setPreview] = useState(null);
    const [document, setDocument] = useState(engagement ? "agreement" : "invoice");
    const [loadAttempt, setLoadAttempt] = useState(0);
    const requestBusy = useRef(false);

    useEffect(() => {
        if (!url) return;
        const controller = new AbortController();
        axios.get(url, { signal: controller.signal }).then(({ data }) => {
            if (controller.signal.aborted) return;
            setSettings(data.draft?.settings ?? defaultSettings(engagement, advisers, dates, job, data.pricing));
            setRevision(data.draft?.revision ?? null);
            setLocked(data.locked);
            setSent(Boolean(data.draft?.sent_at));
            setInvoiceNumber(data.invoiceNumber);
        }).catch(async failure => {
            const message = await errorText(failure);
            if (!controller.signal.aborted) setError(message);
        });
        return () => controller.abort();
    }, [url, engagement, advisers, dates, job, loadAttempt]);

    useEffect(() => () => { if (preview) URL.revokeObjectURL(preview); }, [preview]);

    function edit(key, value) {
        setSettings(current => ({ ...current, [key]: value }));
        if (key === "with_invoice" && !value) setDocument("agreement");
        setDirty(true);
        setError("");
        setStatus("");
        setPreview(null);
        setReview(null);
    }

    async function run(action) {
        if (requestBusy.current) return;
        requestBusy.current = true;
        setBusy(true);
        setError("");
        setStatus("");
        try { await action(); } catch (failure) { setError(await errorText(failure)); } finally {
            requestBusy.current = false;
            setBusy(false);
        }
    }

    async function generate(nextDocument = document) {
        setDocument(nextDocument);
        setPreview(null);
        await run(async () => {
            const { data } = await axios.post(url + "/preview", { ...settings, document: nextDocument }, { responseType: "blob" });
            setPreview(URL.createObjectURL(data));
            setStatus("PDF preview generated.");
        });
    }

    const editItem = (index, key, value) => edit("items", settings.items.map((item, at) => at === index ? { ...item, [key]: value } : item));
    const changeJob = () => {
        if (!dirty || window.confirm("Discard unsaved changes and choose another Job Check?")) chooseAnother();
    };

    return <>
        <div className="grid min-h-0 flex-1 overflow-auto md:grid-cols-[minmax(300px,34%)_1fr] md:overflow-hidden">
            <section className="space-y-4 border-r border-gray-200 p-4 md:overflow-auto">
                {picker || <div className="flex items-start justify-between gap-3 rounded-lg bg-gray-100 p-3 text-sm">
                    <div><p className="font-semibold">{job.employer.legal_name}</p><p className="text-gray-600">{job.role_title ?? "Employer record"}</p></div>
                    <button type="button" className="font-medium text-teal-800 underline" disabled={busy} onClick={changeJob}>Change</button>
                </div>}
                {settings ? <fieldset disabled={!job || busy || locked || Boolean(review)} className="space-y-4">
                    {!engagement && <Input label="Invoice number" value={invoiceNumber ?? "Assigned when saved"} readOnly />}
                    {engagement && <label className="block text-sm font-medium text-gray-700">Signing adviser
                        <select className={fieldClass} value={settings.adviser_id} onChange={event => edit("adviser_id", event.target.value)}>
                            <option value="">Choose a licensed adviser</option>
                            {advisers.map(adviser => <option key={adviser.id} value={adviser.id}>{adviser.name} · {adviser.iaa_licence_number}</option>)}
                        </select>
                    </label>}
                    <div className="grid grid-cols-2 gap-3">
                        <Input label={engagement ? "Issue date" : "Invoice date"} type="date" value={settings.issued_date} onChange={event => edit("issued_date", event.target.value)} />
                        <Input label="Due date" type="date" min={settings.issued_date} value={settings.due_date} onChange={event => edit("due_date", event.target.value)} />
                    </div>
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={Boolean(settings.include_gst)}
                        onChange={event => edit("include_gst", event.target.checked)} /> Add GST to taxable fees</label>
                    {engagement ? <>
                        {Object.entries(feeFields).map(([key, label]) => <Input key={key} label={label + " (NZD)"} type="number"
                            min="0" step="0.01" value={settings[key]} onChange={event => edit(key, event.target.value)} />)}
                    </> : <div className="space-y-3">
                        <div className="flex items-center justify-between gap-3"><h3 className="text-sm font-semibold">Line items</h3>
                            <button type="button" className={secondary} disabled={settings.items.length >= 25}
                                onClick={() => edit("items", [...settings.items, { ...emptyItem }])}>Add item</button>
                        </div>
                        {settings.items.map((item, index) => <div key={index} className="space-y-2 rounded-lg border border-gray-200 p-3">
                            <Input label={"Description " + (index + 1)} value={item.description} maxLength={255}
                                onChange={event => editItem(index, "description", event.target.value)} />
                            <div className="grid grid-cols-2 gap-2">
                                <Input label="Quantity" type="number" min="1" max="1000" step="1" value={item.quantity} onChange={event => editItem(index, "quantity", event.target.value)} />
                                <Input label="Unit price (NZD)" type="number" min="0" step="0.01" value={item.unit_price} onChange={event => editItem(index, "unit_price", event.target.value)} />
                            </div>
                            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={Boolean(item.taxable)}
                                onChange={event => editItem(index, "taxable", event.target.checked)} /> Taxable</label>
                            {settings.items.length > 1 && <button type="button" className="text-sm text-red-700 underline"
                                onClick={() => edit("items", settings.items.filter((_, at) => at !== index))}>Remove item {index + 1}</button>}
                        </div>)}
                    </div>}
                </fieldset> : error ? <button type="button" className={secondary} onClick={() => { setError(""); setLoadAttempt(value => value + 1); }}>Retry loading draft</button>
                    : <p role="status" className="text-sm text-gray-600">Loading draft…</p>}
            </section>
            <section className="flex min-h-52 min-w-0 flex-col bg-gray-100" aria-label={review ? "Email review" : "Document preview"}>
                {review ? <EmployerEmailReview key={review.token} review={review} /> : <>
                    {engagement && settings && <div role="group" aria-label="Documents to include"
                        className="flex flex-wrap gap-2 border-b border-gray-200 bg-white p-3">
                        {[["agreement", "Written Agreement"], ["invoice", "Invoice"]].map(([value, label]) => {
                            const required = value === "agreement";
                            const included = required || Boolean(settings.with_invoice);
                            const active = document === value;
                            return <div key={value} className={`inline-flex items-center rounded-full border text-sm font-semibold ${
                                active ? "border-slate-900 bg-slate-900 text-white" : "border-gray-200 bg-gray-50 text-gray-800"
                            }`}>
                                <label className="flex min-h-8 items-center pl-3 pr-1">
                                    <input type="checkbox" aria-label={required ? "Include Written Agreement (required)" : "Include Invoice"}
                                        className="size-4 accent-teal-700"
                                        checked={included} disabled={required || !job || busy || locked}
                                        onChange={event => edit("with_invoice", event.target.checked)} />
                                </label>
                                <button type="button" aria-label={"Preview " + label} aria-pressed={active}
                                    className="min-h-8 rounded-r-full py-1 pl-1 pr-3 text-left disabled:opacity-60"
                                    disabled={!job || busy || !included} onClick={() => generate(value)}>{label}</button>
                            </div>;
                        })}
                    </div>}
                    {preview ? <PdfDocumentPreview key={preview} title={document === "agreement" ? "Agreement PDF preview" : "Invoice PDF preview"}
                        url={preview} className="min-h-80 w-full flex-1" /> : <div className="flex flex-1 items-center justify-center p-4 text-sm text-gray-600">
                        {!job ? "Choose an employer or Job Check to preview." : sent ? "Email sent." : "Generate a PDF to preview this document."}
                    </div>}
                </>}
            </section>
        </div>
        <footer className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-200 px-4 py-3">
            <div className="text-sm text-gray-600">
                {error ? <p role="alert" className="text-red-700">{error}</p>
                    : status ? <p role="status" className="text-teal-800">{status}</p>
                        : "Generate and Save as Draft do not send email."}
            </div>
            <div className="flex flex-wrap gap-2">
                <button type="button" className={secondary} disabled={busy} onClick={onClose}>Close</button>
                {review ? <>
                    <button type="button" className={secondary} disabled={busy} onClick={() => setReview(null)}>Back to draft</button>
                    <button type="button" className={primary} disabled={busy} onClick={() => run(async () => {
                        await axios.post(url + "/send", { token: review.token });
                        onSent();
                    })}>Send email</button>
                </> : <>
                    <button type="button" className={secondary} disabled={!job || busy || !settings} onClick={() => generate()}>
                        {engagement ? "Generate" : "Generate invoice"}
                    </button>
                    <button type="button" className={secondary} disabled={!job || busy || !settings || locked} onClick={() => run(async () => {
                        const { data } = await axios.put(url, { ...settings, revision });
                        setRevision(data.revision);
                        setInvoiceNumber(data.invoiceNumber);
                        setDirty(false);
                        setStatus("Draft saved.");
                        onSaved();
                    })}>Save as Draft</button>
                    <button type="button" className={primary} disabled={busy || !revision || dirty || sent} onClick={() => run(async () => {
                        const { data } = await axios.get(url + "/review", { params: { revision } });
                        setReview(data);
                    })}>Verify &amp; Email</button>
                </>}
            </div>
        </footer>
    </>;
}
