import { Head, Link, useForm } from "@inertiajs/react";
import { ArrowLeft, Mail } from "lucide-react";

const input = "w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm";
const button = "rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50";
const names = { enquiry: "Onboarding enquiry", "home-enquiry": "Home enquiry", viewing: "Viewing booking", attendee: "Scheduled viewing attendee", tenant: "Tenant" };

function Assign({ message, kinds }) {
    const form = useForm({ kind: kinds[0], record_id: "" });
    return (
        <form onSubmit={(event) => {
            event.preventDefault();
            form.post(`/portal/accommodation/communications/review/${message.id}`, { preserveScroll: true });
        }} className="space-y-2 border-t pt-3">
            <div className="flex flex-wrap items-end gap-2">
                <label className="text-sm">Record type
                    <select className={input} value={form.data.kind} onChange={(event) => form.setData("kind", event.target.value)}>
                        {kinds.map((kind) => <option key={kind} value={kind}>{names[kind]}</option>)}
                    </select>
                </label>
                <label className="text-sm">Verified record ID
                    <input className={input} inputMode="numeric" required value={form.data.record_id} onChange={(event) => form.setData("record_id", event.target.value)} />
                </label>
                <button className={button} disabled={form.processing}>Link reply</button>
            </div>
            {form.errors.record_id && <p role="alert" className="text-sm text-rose-700">{form.errors.record_id}</p>}
        </form>
    );
}

function Compose({ record }) {
    const form = useForm({ recipient: record.email, subject: "", body: "" });
    return (
        <details className="rounded-2xl border border-gray-200 bg-white p-4">
            <summary className="cursor-pointer text-sm font-semibold text-teal-800">Email this record</summary>
            <form className="mt-4 space-y-3" onSubmit={(event) => {
                event.preventDefault();
                form.post(record.send_url, { preserveScroll: true, onSuccess: () => form.reset("subject", "body") });
            }}>
                <p className="text-sm text-gray-600">To {record.email}</p>
                <label className="block text-sm">Subject<input className={input} required maxLength={255} value={form.data.subject} onChange={(event) => form.setData("subject", event.target.value)} /></label>
                <label className="block text-sm">Message<textarea className={input} required maxLength={12000} rows={4} value={form.data.body} onChange={(event) => form.setData("body", event.target.value)} /></label>
                {Object.values(form.errors).map((error) => <p key={error} role="alert" className="text-sm text-rose-700">{error}</p>)}
                <button className={button} disabled={form.processing}>Send email</button>
            </form>
        </details>
    );
}

export default function Communications({ record, kinds = [], messages }) {
    const title = record ? "Communications" : "Review unmatched replies";
    return (
        <div className="mx-auto max-w-5xl space-y-5 p-4 sm:p-6">
            <Head title={title} />
            <Link href={record?.back_url ?? "/portal/accommodation/compose"} className="inline-flex items-center gap-2 text-sm font-semibold text-teal-800">
                <ArrowLeft size={16} /> {record ? "Back to record" : "Back to Compose"}
            </Link>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-bold text-gray-900">{title}</h1>
                    {record && <p className="mt-1 text-sm text-gray-600">{record.name}</p>}
                </div>
                {record && <Link href="/portal/accommodation/communications/review" className="text-sm font-semibold text-teal-800">Review unmatched replies</Link>}
            </div>
            {record?.email && <Compose record={record} />}
            <section aria-label="Email history" className="divide-y rounded-2xl border border-gray-200 bg-white">
                {messages.data.length === 0 && <p className="p-5 text-sm text-gray-600">{record ? "No email has been linked to this record yet." : "No replies need review."}</p>}
                {messages.data.map((message) => (
                    <article key={message.id} className="space-y-2 p-5">
                        <div className="flex flex-wrap items-center gap-2 text-sm text-gray-600">
                            <Mail size={15} /> {message.direction === "in" ? "Received from" : "Sent to"} {message.address}
                            <time dateTime={message.occurred_at} className="ml-auto text-gray-500">{new Date(message.occurred_at).toLocaleString()}</time>
                        </div>
                        <h2 className="break-words font-semibold text-gray-900">{message.subject || "(No subject)"}</h2>
                        {message.body && <p className="whitespace-pre-wrap break-words text-sm text-gray-700">{message.body}</p>}
                        {!record && <><p className="text-sm text-amber-800">{message.review_reason}</p><Assign message={message} kinds={kinds} /></>}
                    </article>
                ))}
            </section>
            <nav aria-label="Email history pages" className="flex justify-between text-sm font-semibold text-teal-800">
                {messages.prev_page_url && <Link href={messages.prev_page_url}>Previous</Link>}
                {messages.next_page_url && <Link href={messages.next_page_url}>Next</Link>}
            </nav>
        </div>
    );
}
