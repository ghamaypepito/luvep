import axios from "axios";
import { useEffect, useRef, useState } from "react";
import { toast } from "sonner";

const field = "mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm";
const button = "rounded-lg bg-[#1F5A8B] px-3.5 py-2 text-sm font-semibold text-white hover:bg-[#184A73] disabled:opacity-50";
const formClass = "space-y-3 rounded-xl border border-gray-200 bg-gray-50 p-4";
const day = (value) => value ? value.slice(0, 10) : null;

function Section({ title, children }) {
    return (
        <section className="space-y-4 rounded-3xl border border-gray-100 bg-white p-6 shadow-sm">
            <h2 className="font-semibold text-gray-900">{title}</h2>
            {children}
        </section>
    );
}

function Field({ label, children }) {
    return <label className="block text-sm font-medium text-gray-700">{label}{children}</label>;
}

function Choices({ options, ...props }) {
    return (
        <select className={field} {...props}>
            {Object.entries(options).map(([id, label]) => <option key={id} value={id}>{label}</option>)}
        </select>
    );
}

function useSave(url, onSaved, successMessage) {
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);
    const inFlight = useRef(false);

    async function save(payload) {
        if (inFlight.current) return false;
        inFlight.current = true;
        setSaving(true);
        setError(null);
        try {
            const { data } = await axios.post(url, payload, { headers: { Accept: "application/json" } });
            onSaved(data);
            toast.success(successMessage);
            return true;
        } catch (exception) {
            const response = exception.response?.data;
            setError(Object.values(response?.errors ?? {})[0]?.[0] || "Could not save. Please try again.");
            return false;
        } finally {
            inFlight.current = false;
            setSaving(false);
        }
    }

    return { save, saving, error };
}

function SaveError({ error }) {
    return error && <p role="alert" className="text-sm text-rose-700">{error}</p>;
}

function HealthyHomes({ url, documents, categories, onSaved }) {
    const { save, saving, error } = useSave(url, onSaved, "Healthy Homes document uploaded.");
    const fileInput = useRef(null);

    async function upload(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        if (await save(form) && fileInput.current) fileInput.current.value = "";
    }

    return (
        <Section title="Healthy Homes Documents">
            <form onSubmit={upload} className={formClass}>
                <fieldset disabled={saving} className="grid items-end gap-3 sm:grid-cols-[1fr_1.4fr_auto]">
                    <Field label="Document type"><Choices name="category" options={categories} /></Field>
                    <Field label="File">
                        <input ref={fileInput} name="file" type="file" required accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" className={field} />
                    </Field>
                    <button type="submit" className={button}>{saving ? "Uploading…" : "Upload document"}</button>
                </fieldset>
                <SaveError error={error} />
            </form>
            {documents.length ? <ul className="divide-y divide-gray-100">
                {documents.map((document) => (
                    <li key={document.id} className="flex items-start justify-between gap-4 py-3">
                        <div className="min-w-0">
                            <p className="break-words text-sm font-semibold text-gray-900">{document.name}</p>
                            <p className="text-xs text-gray-500">{categories[document.category]} · {day(document.created_at)}</p>
                        </div>
                        <a href={url + "/" + document.id} target="_blank" rel="noreferrer"
                            aria-label={"Open " + document.name} className="shrink-0 text-sm font-semibold text-[#1F5A8B] underline">Open</a>
                    </li>
                ))}
            </ul> : <p className="text-sm text-gray-500">No Healthy Homes documents uploaded yet.</p>}
        </Section>
    );
}

function SafetyRecords({ url, records, categories, localDate, onSaved }) {
    const { save, saving, error } = useSave(url, onSaved, "Safety record added.");

    async function submit(event) {
        event.preventDefault();
        const form = event.currentTarget;
        if (await save(Object.fromEntries(new FormData(form)))) form.reset();
    }

    return (
        <Section title="Safety Records">
            <form onSubmit={submit} className={formClass}>
                <fieldset disabled={saving} className="space-y-3">
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label="Record type"><Choices name="category" options={categories} /></Field>
                        <Field label="Record date"><input name="recorded_on" required type="date" defaultValue={localDate} max={localDate} className={field} /></Field>
                    </div>
                    <Field label="Title"><input name="title" required maxLength={255} className={field} /></Field>
                    <Field label="Details"><textarea name="details" required rows={2} maxLength={5000} className={field} /></Field>
                    <button type="submit" className={button}>{saving ? "Saving…" : "Add safety record"}</button>
                </fieldset>
                <SaveError error={error} />
            </form>
            {records.length ? <ul className="divide-y divide-gray-100">
                {records.map((record) => (
                    <li key={record.id} className="space-y-1 py-3">
                        <p className="text-sm font-semibold text-gray-900">{record.title}</p>
                        <p className="text-xs text-gray-500">{categories[record.category]} · {record.recorded_on}</p>
                        <p className="whitespace-pre-wrap break-words text-sm text-gray-700">{record.details}</p>
                    </li>
                ))}
            </ul> : <p className="text-sm text-gray-500">No safety records added yet.</p>}
        </Section>
    );
}

function Review({ url, reviews, statuses, localDate, onSaved }) {
    const latest = reviews[0];
    const [status, setStatus] = useState(latest?.status ?? "awaiting_documents");
    const [checkedOn, setCheckedOn] = useState(latest?.checked_on ?? "");
    const { save, saving, error } = useSave(url, onSaved, "Review update saved.");
    const requiresDate = status === "reviewed" || status === "follow_up_required";

    function changeStatus(event) {
        const next = event.target.value;
        setStatus(next);
        if ((next === "reviewed" || next === "follow_up_required") && !checkedOn) setCheckedOn(localDate);
    }

    function submit(event) {
        event.preventDefault();
        const fields = Object.fromEntries(new FormData(event.currentTarget));
        save({ ...fields, review_id: latest?.id ?? null });
    }

    return (
        <Section title="Review & Follow-Up">
            <p className="text-sm text-gray-700">Current status <strong>{statuses[latest?.status ?? "awaiting_documents"]}</strong></p>
            <form onSubmit={submit} className={formClass}>
                <fieldset disabled={saving} className="space-y-3">
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label="Status"><Choices name="status" value={status} onChange={changeStatus} options={statuses} /></Field>
                        <Field label="Date checked">
                            <input name="checked_on" type="date" value={checkedOn} onChange={(event) => setCheckedOn(event.target.value)}
                                max={localDate} required={requiresDate} className={field} />
                        </Field>
                    </div>
                    <Field label="Outstanding follow-up">
                        <textarea name="follow_up" defaultValue={latest?.follow_up ?? ""} rows={2} maxLength={5000}
                            required={status === "follow_up_required"} className={field} />
                    </Field>
                    {status === "reviewed" && <p className="text-xs text-gray-600">Use Reviewed after checking the records and completing outstanding follow-up.</p>}
                    <button type="submit" className={button}>{saving ? "Saving…" : "Save review update"}</button>
                </fieldset>
                <SaveError error={error} />
            </form>
            {reviews.length > 0 && (
                <div>
                    <h3 className="text-sm font-semibold text-gray-900">Review history</h3>
                    <ul className="divide-y divide-gray-100">
                        {reviews.map((review) => (
                            <li key={review.id} className="space-y-1 py-3">
                                <p className="text-sm font-semibold text-gray-900">{statuses[review.status]}</p>
                                <p className="text-xs text-gray-600">{review.checked_on
                                    ? "Checked by " + review.staff_name + " · " + review.checked_on
                                    : "Updated by " + review.staff_name + " · " + day(review.created_at)}</p>
                                {review.follow_up && <p className="whitespace-pre-wrap break-words text-sm text-gray-700">{review.follow_up}</p>}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </Section>
    );
}

export default function PropertyRecords({ propertyId }) {
    const url = "/portal/accommodation/properties/" + propertyId + "/details";
    const [data, setData] = useState(null);
    const [failed, setFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        axios.get(url, { signal: controller.signal, headers: { Accept: "application/json" } })
            .then((response) => setData(response.data))
            .catch(() => { if (!controller.signal.aborted) setFailed(true); });

        return () => controller.abort();
    }, [url, attempt]);

    if (failed) {
        return <div className="space-y-2">
            <p role="alert" className="text-sm text-rose-700">Could not load Property Details.</p>
            <button type="button" className={button} onClick={() => { setFailed(false); setAttempt(attempt + 1); }}>Retry</button>
        </div>;
    }
    if (!data) return <p role="status" className="text-sm text-gray-500">Loading property records…</p>;

    return (
        <div className="space-y-5">
            <HealthyHomes url={url + "/documents"} documents={data.documents} categories={data.documentCategories}
                onSaved={(document) => setData((current) => ({ ...current, documents: [document, ...current.documents] }))} />
            <SafetyRecords url={url + "/safety"} records={data.safety} categories={data.safetyCategories} localDate={data.localDate}
                onSaved={(record) => setData((current) => ({ ...current, safety: [record, ...current.safety].sort((a, b) => b.recorded_on.localeCompare(a.recorded_on) || b.id - a.id) }))} />
            <Review key={data.reviews[0]?.id ?? "new"} url={url + "/reviews"} reviews={data.reviews} statuses={data.reviewStatuses} localDate={data.localDate}
                onSaved={(review) => setData((current) => ({ ...current, reviews: [review, ...current.reviews] }))} />
        </div>
    );
}
