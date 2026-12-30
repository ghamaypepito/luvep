import { useEffect, useRef, useState } from "react";
import { Head, router } from "@inertiajs/react";
import TicketTypeTabs from "@/components/creative/TicketTypeTabs";
import { Archive, ArrowRight, BarChart3, BookOpen, Inbox, Search, UserRound, X } from "lucide-react";
import TicketConversation from "@/components/TicketConversation";
import TicketAttachments from "@/components/TicketAttachments";
import TicketRequestEditor from "@/components/TicketRequestEditor";
import TicketRowActions from "@/components/TicketRowActions";
import Pagination from "@/components/ui/Pagination";

const STATUS_LABEL = {
    open: "Open", in_review: "In review", planned: "Planned",
    in_progress: "In progress", done: "Done", declined: "Declined",
};
const CAT_LABEL = { change: "Change", feature: "Feature", bug: "Bug", other: "Other" };
const fmt = (iso) => (iso ? new Date(iso).toLocaleDateString("en-US", { day: "2-digit", month: "short", year: "numeric" }) : "—");
const titleCase = (s) => (s || "").replace(/_/g, " ").replace(/\b\w/g, (c) => c.toUpperCase());

export default function SystemTickets({ tickets = { data: [], links: [] }, filters = {}, meta = {}, counts = {}, assignees = [], updated_request = null, can_manage = false }) {
    const rows = tickets?.data ?? [];
    const [search, setSearch] = useState(filters.search ?? "");
    const [intent, setIntent] = useState(null);
    const [active, setActive] = useState(null); // ticket open in the detail drawer
    useEffect(() => { setActive(null); setIntent(null); }, [filters.tab, filters.status, filters.search, filters.department]);
    useEffect(() => {
        if (updated_request) setActive((current) => current?.id === updated_request.id ? updated_request : current);
    }, [updated_request]);

    const setFilter = (next = {}) => {
        setActive(null); setIntent(null);
        const params = {
            tab: next.tab ?? filters.tab ?? "active",
            status: next.status !== undefined ? next.status : filters.status ?? "open",
            department: filters.department,
            search: next.search !== undefined ? next.search : search,
        };
        Object.keys(params).forEach((k) => !params[k] && delete params[k]);
        router.get("/admin/system-tickets", params, { preserveState: true, preserveScroll: true, replace: true });
    };

    const statusTabs = [...(meta.statuses ?? []), "all"];
    const archived = filters.tab === "archived";
    const openTicket = (ticket, nextIntent = null) => { setIntent(nextIntent); setActive(ticket); };

    return (
        <div className="ticket-workspace ticket-board">
            <Head title="System Tickets" />

            <header className="tw-heading">
                <div>
                    <h1>System Tickets</h1>
                    <p>Support requests, changes and features across departments.</p>
                </div>
                <TicketTypeTabs />
            </header>

            <section className="tw-card tw-controls">
                <div className="tw-tools">
                    <nav className="tw-nav" aria-label="Ticket views">
                        <button onClick={() => setFilter({ tab: "active", status: "open" })} aria-current={!archived ? "page" : undefined}>
                            <Inbox size={16} aria-hidden="true" />Tickets
                        </button>
                        <button onClick={() => setFilter({ tab: "archived", status: "all" })} aria-current={archived ? "page" : undefined}>
                            <Archive size={16} aria-hidden="true" />Archive
                        </button>
                        <a href="/admin/system-tickets/analytics"><BarChart3 size={16} aria-hidden="true" />Analytics</a>
                        <a href="/admin/system-tickets/documentation"><BookOpen size={16} aria-hidden="true" />Documentation</a>
                    </nav>
                    <form onSubmit={(e) => { e.preventDefault(); setFilter({ search }); }} className="tw-search" role="search">
                        <Search size={16} aria-hidden="true" />
                        <input value={search} onChange={(e) => setSearch(e.target.value)} aria-label="Search tickets" placeholder="Search tickets..." maxLength={500} />
                        <button type="submit" aria-label="Submit ticket search"><ArrowRight size={16} /></button>
                    </form>
                </div>
                {!archived && <div className="tw-statuses" role="group" aria-label="Ticket status">
                    {statusTabs.map((s) => (
                        <button key={s} aria-pressed={(filters.status || "open") === s} onClick={() => setFilter({ status: s })}>
                            <i aria-hidden="true" data-stage={s} />
                            {s === "all" ? "All" : STATUS_LABEL[s] ?? titleCase(s)}{" "}
                            <span className="tw-status-count">{(counts[s] ?? 0).toLocaleString()}</span>
                        </button>
                    ))}
                </div>}
            </section>

            <div className="tw-list-heading">
                <h2>{archived ? "Archive" : "Ticket queue"}
                    {tickets.total != null && <span>{tickets.total.toLocaleString()}</span>}
                </h2>
                <p>{archived ? "Read-only, with files and conversations preserved." : filters.status === "done" ? "Completed tickets move to Archive after two months." : "All excludes done and archived tickets."}</p>
                {(counts.open ?? 0) > 0 && <span className="tw-open-count">{counts.open} open</span>}
            </div>

            <div className="tw-card tw-queue overflow-hidden">
                <div className="overflow-x-auto" tabIndex={0} role="region" aria-label="Ticket queue">
                    <table className="w-full text-left">
                        <thead>
                            <tr className="bg-gray-50/50 border-y border-gray-100 text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                <th className="px-6 py-3">Request</th>
                                <th className="px-6 py-3">Department</th>
                                <th className="px-6 py-3">Type &amp; priority</th>
                                <th className="px-6 py-3">Status</th>
                                <th className="px-6 py-3">Submitted</th>
                                {can_manage && <th className="px-3 py-3"><span className="sr-only">Actions</span></th>}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-50">
                            {rows.length === 0 ? (
                                <tr><td colSpan={can_manage ? 6 : 5} className="px-6 py-16 text-center text-sm text-gray-400">No tickets in this view match your filters.</td></tr>
                            ) : rows.map((t) => (
                                <tr key={t.id} onClick={() => openTicket(t)} className="hover:bg-gray-50/40 cursor-pointer">
                                    <td className="tw-request">
                                        <button onClick={(event) => { event.stopPropagation(); openTicket(t); }}>{t.title}</button>
                                        <div className="tw-meta">
                                            <span>{t.ticket_ref}</span>
                                            {t.submitter && <span>{t.submitter}</span>}
                                            <span><UserRound size={12} aria-hidden="true" />Owner: {t.assignee || "Unassigned"}</span>
                                        </div>
                                    </td>
                                    <td className="tw-department">{titleCase(t.department) || "—"}</td>
                                    <td className="tw-type">
                                        <span>{CAT_LABEL[t.category] ?? t.category}</span>
                                        <span data-priority={t.priority}>{titleCase(t.priority)}</span>
                                    </td>
                                    <td className="tw-state">
                                        <span data-stage={t.status}>{STATUS_LABEL[t.status] ?? titleCase(t.status)}</span>
                                    </td>
                                    <td className="tw-submitted">{fmt(t.created_at)}</td>
                                    {can_manage && <td className="tw-actions" onClick={(event) => event.stopPropagation()}>{!t.archived_at && <TicketRowActions key={`${filters.tab}-${filters.status}-${t.id}`} ticket={t} onNeedsReport={(ticket) => openTicket(ticket, "done")} onSaved={() => { setActive(null); setIntent(null); }} />}</td>}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            <Pagination links={tickets?.links ?? []} />

            {active && <TicketDrawer key={`${active.id}-${intent ?? "view"}`} intent={intent} ticket={rows.find((row) => row.id === active.id) ?? (updated_request?.id === active.id ? updated_request : active)} statuses={meta.statuses ?? []} assignees={assignees} onClose={() => setActive(null)} />}
        </div>
    );
}

const fieldClass = "w-full px-3 py-2 rounded-lg border border-gray-300 text-sm bg-white";
const reportFields = { issue_summary: "Issue summary", root_cause: "Root cause", resolution: "Resolution", verification: "Verification", references: "References", follow_up: "Follow-up", documentation_summary: "Documentation summary" };
function TicketDrawer({ ticket, statuses, assignees, onClose, intent }) {
    const dialogRef = useRef(null);
    const reportRef = useRef(null);
    const expectedStatus = useRef(ticket.status);
    useEffect(() => { if (intent === "done") reportRef.current?.scrollIntoView?.({ block: "start" }); }, [intent]);
    useEffect(() => {
        const previous = document.activeElement;
        const oldOverflow = document.body.style.overflow;
        document.body.style.overflow = "hidden";
        return () => { document.body.style.overflow = oldOverflow; previous?.focus?.(); };
    }, []);
    const trapFocus = (e) => {
        if (e.key === "Escape") { onClose(); return; }
        if (e.key !== "Tab") return;
        const nodes = [...dialogRef.current.querySelectorAll('button:not([disabled]), a[href], input:not([disabled]), textarea:not([disabled]), select:not([disabled])')];
        const first = nodes[0], last = nodes[nodes.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last?.focus(); }
        if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first?.focus(); }
    };
    const [form, setForm] = useState({ status: intent === "done" ? "done" : ticket.status, admin_response: ticket.admin_response ?? "", assigned_to: ticket.assigned_to ?? "", waiting_on: ticket.waiting_on ?? "support", topic: ticket.topic ?? "", response_target_hours: ticket.response_target_hours ?? "" });
    const [report, setReport] = useState(ticket.resolution_report ?? {});
    const [publication, setPublication] = useState({ title: ticket.title, body: "", reviewed: false });
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState({});
    const [notice, setNotice] = useState(intent === "done" ? "Complete and save the resolution report, then save the ticket as Done." : "");
    const change = (key, value) => setForm((old) => ({ ...old, [key]: value }));
    const post = (url, data, message, close = false) => {
        setSaving(true); setErrors({}); setNotice("");
        router.post(url, data, { preserveScroll: true, onError: setErrors, onFinish: () => setSaving(false), onSuccess: () => { setNotice(message); if (close) onClose(); } });
    };
    return <div className="tw-overlay fixed inset-0 bg-black/40 z-50 flex justify-end" onMouseDown={onClose}>
        <div ref={dialogRef} role="dialog" aria-modal="true" aria-label={ticket.title} className="tw-detail w-full max-w-2xl bg-white h-full shadow-xl overflow-y-auto" onMouseDown={(e) => e.stopPropagation()} onKeyDown={trapFocus}>
            <header className="flex items-start justify-between gap-3 px-6 py-4 border-b border-gray-100">
                <div><h2 className="text-lg font-bold text-gray-900">{ticket.title}</h2><p className="text-xs text-gray-500">{ticket.ticket_ref} · {ticket.department} · {ticket.submitter}</p></div>
                <button autoFocus onClick={onClose} aria-label="Close ticket" className="p-2"><X size={20} /></button>
            </header>
            <div className="p-6 space-y-6">
                {Object.keys(errors).length > 0 && <div role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-800">{Object.entries(errors).map(([key, value]) => <p key={key}>{value}</p>)}</div>}
                {notice && <p role="status" className="text-sm text-emerald-700">{notice}</p>}
                <section><h3 className="text-sm font-semibold mb-2">Request</h3><p className="text-sm text-gray-700 whitespace-pre-wrap">{ticket.description}</p></section>
                {!!ticket.images?.length && <div className="flex flex-wrap gap-2">{ticket.images.map((src, i) => <a key={src} href={src} target="_blank" rel="noopener noreferrer"><img src={src} alt={`Screenshot ${i + 1}`} className="w-24 h-24 rounded-lg object-cover border" /></a>)}</div>}
                <TicketAttachments attachments={ticket.attachments} />
                <TicketRequestEditor ticket={ticket} />
                {ticket.admin_response && <section className="rounded-xl bg-gray-50 p-3"><h3 className="text-xs font-semibold text-gray-500">Saved admin response</h3><p className="whitespace-pre-wrap text-sm mt-1">{ticket.admin_response}</p></section>}
                <TicketConversation ticket={ticket} />
                {!ticket.archived_at && <section className="space-y-4 border-t pt-5">
                    <h3 className="font-semibold">Ticket management</h3>
                    <div className="grid sm:grid-cols-2 gap-3">
                        <label className="text-sm">Status<select className={fieldClass} value={form.status} onChange={(e) => change("status", e.target.value)}>{statuses.map((s) => <option key={s} value={s}>{titleCase(s)}</option>)}</select></label>
                        <label className="text-sm">Type<select className={fieldClass} value={form.category ?? ticket.category} onChange={(e) => change("category", e.target.value)}>{Object.entries(CAT_LABEL).map(([value, label]) => <option key={value} value={value}>{value === "feature" ? "New feature" : label}</option>)}</select></label>
                        <label className="text-sm">Owner<select className={fieldClass} value={form.assigned_to} onChange={(e) => change("assigned_to", e.target.value)}><option value="">Unassigned</option>{assignees.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</select></label>
                        <label className="text-sm">Waiting on<select className={fieldClass} value={form.waiting_on} onChange={(e) => change("waiting_on", e.target.value)}>{["support", "requester", "external"].map((s) => <option key={s}>{s}</option>)}</select></label>
                        <label className="text-sm">Topic<input className={fieldClass} value={form.topic} onChange={(e) => change("topic", e.target.value)} maxLength={120} /></label>
                        <label className="text-sm">Response target (hours)<input type="number" min="1" max="8760" step="1" className={fieldClass} value={form.response_target_hours} onChange={(e) => change("response_target_hours", e.target.value)} /></label>
                    </div>
                    <p className="text-xs text-gray-500">Assignment tracks ownership. It does not grant access to this conversation.</p>
                    <label className="block text-sm">Response to the department<textarea rows={3} className={fieldClass} value={form.admin_response} onChange={(e) => change("admin_response", e.target.value)} /></label>
                    <p className="text-xs text-gray-500">Save a completed resolution report below before setting this ticket to Done.</p>
                    <button disabled={saving} className="rounded-lg bg-gray-900 text-white px-4 py-2 text-sm disabled:opacity-50" onClick={() => post(`/admin/system-tickets/${ticket.id}`, { ...form, expected_status: expectedStatus.current, assigned_to: form.assigned_to || null, topic: form.topic || null, response_target_hours: form.response_target_hours || null }, "Ticket updated.", true)}>Save & notify department</button>
                </section>}
                <section ref={reportRef} className="space-y-3 border-t pt-5">
                    {intent === "done" && <p role="status" className="rounded-lg bg-blue-50 p-3 text-sm text-blue-800">Complete and save this resolution report before marking Done in Ticket management above.</p>}
                    <div className="flex justify-between gap-2"><h3 className="font-semibold">Resolution report</h3>{ticket.resolution_report && <a className="text-sm text-blue-700 underline" href={`/system-tickets/${ticket.id}/resolution`}>Download report</a>}</div>
                    {Object.entries(reportFields).map(([key, label]) => <label key={key} className="block text-sm">{label}<textarea readOnly={!!ticket.archived_at} rows={key === "resolution" ? 4 : 2} className={fieldClass} value={report[key] ?? ""} onChange={(e) => setReport((old) => ({ ...old, [key]: e.target.value }))} /></label>)}
                    {!ticket.archived_at && <button disabled={saving} onClick={() => post(`/admin/system-tickets/${ticket.id}/resolution`, { report }, "Resolution report saved.")} className="border border-gray-300 px-4 py-2 rounded-lg text-sm disabled:opacity-50">Save resolution report</button>}
                </section>
                {!ticket.archived_at && <section className="space-y-3 border-t pt-5">
                    <h3 className="font-semibold">Publish documentation</h3><p className="text-sm text-gray-500">Write a reusable, sanitized article. Remove personal details, credentials, and private ticket information before publishing.</p>
                    <label className="block text-sm">Article title<input className={fieldClass} value={publication.title} onChange={(e) => setPublication({ ...publication, title: e.target.value })} /></label>
                    <label className="block text-sm">Article body<textarea rows={6} className={fieldClass} value={publication.body} onChange={(e) => setPublication({ ...publication, body: e.target.value })} /></label>
                    <label className="flex gap-2 text-sm"><input type="checkbox" checked={publication.reviewed} onChange={(e) => setPublication({ ...publication, reviewed: e.target.checked })} />I reviewed this article and removed sensitive information.</label>
                    <button disabled={saving || !publication.reviewed || !publication.body.trim() || !publication.title.trim()} onClick={() => post(`/admin/system-tickets/${ticket.id}/publish`, publication, "Documentation published.")} className="rounded-lg bg-gray-900 text-white px-4 py-2 text-sm disabled:opacity-50">Publish documentation</button>
                </section>}

            </div>
        </div>
    </div>;
}
