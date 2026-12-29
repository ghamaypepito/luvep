import { useEffect, useState } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import SouthernAlps from "@/components/immigration/SouthernAlps";
import VisaStatistics from "@/components/immigration/VisaStatistics";
import {
    Globe, ClipboardCheck, FolderOpen, FileBadge, AlertTriangle,
    CheckCircle2, Clock, Star, ShieldCheck, BriefcaseBusiness, CalendarClock, CalendarX2,
    ArrowRight, ChevronRight, FileQuestion, FileX2, CalendarDays,
    Bell, DollarSign, UserPlus, UserPen, FileText, ArrowRightLeft, CheckSquare, Ticket, FileSignature,
} from "lucide-react";

const NOTIF_ICONS = { Bell, DollarSign, UserPlus, UserPen, FileText, ArrowRightLeft, CheckSquare, Ticket, AlertTriangle, FileSignature };
const NOTIF_COLORS = {
    amber: "bg-amber-50 text-amber-600",
    blue: "bg-blue-50 text-blue-600",
    emerald: "bg-emerald-50 text-emerald-600",
    red: "bg-red-50 text-red-600",
    gray: "bg-gray-100 text-gray-500",
};

const timeAgo = (iso) => {
    if (!iso) return "";
    const secs = Math.max(0, Math.floor((Date.now() - new Date(iso).getTime()) / 1000));
    if (secs < 60) return "now";
    const mins = Math.floor(secs / 60);
    if (mins < 60) return `${mins}m`;
    const hrs = Math.floor(mins / 60);
    if (hrs < 24) return `${hrs}h`;
    const days = Math.floor(hrs / 24);
    return days === 1 ? "yesterday" : days < 7 ? `${days}d` : new Date(iso).toLocaleDateString("en-US", { day: "2-digit", month: "short" });
};

const fmtDate = (iso) => iso ? new Date(iso).toLocaleDateString("en-NZ", { day: "numeric", month: "short", year: "numeric" }) : "—";

export default function ImmigrationDashboard({
    tiles = {}, visa_statistics = null, pipeline = [], inz_aging = null, iaa = null,
    monthly = [], urgent = {}, week_appointments = [],
    recent_intakes = [], recent_reviews = [],
}) {
    const { auth } = usePage().props;
    const firstName = auth?.user?.name?.trim().split(/\s+/)[0];
    const now = new Date();
    const greeting = now.getHours() < 12 ? "morning" : now.getHours() < 18 ? "afternoon" : "evening";
    const date = now.toLocaleDateString("en-NZ", { weekday: "long", day: "numeric", month: "long", year: "numeric" });
    const metrics = [
        { label: "My active cases", value: tiles.active_cases, icon: BriefcaseBusiness, tone: "green", href: "/portal/immigration/cases" },
        { label: "Assessments / wk", value: tiles.new_assessments_week, icon: ClipboardCheck, tone: "blue", href: "/portal/immigration/assessments" },
        { label: "Paid, unscheduled", value: tiles.bookings_paid_unseen, icon: CalendarClock, tone: "gold", href: "/portal/immigration/appointments" },
        { label: "Docs to review", value: tiles.docs_pending_review, icon: FolderOpen, tone: "purple", href: "/portal/immigration/documents" },
        { label: "Lodged with INZ", value: tiles.cases_lodged, icon: Globe, tone: "green" },
        { label: "INZ info requests", value: tiles.info_requests_outstanding, icon: FileQuestion, tone: "rose" },
    ];
    const actions = [
        { label: "Assessments to review", value: urgent.assessments_pending, icon: ClipboardCheck, tone: "blue", href: "/portal/immigration/assessments" },
        { label: "Paid, unscheduled", value: urgent.paid_unscheduled, icon: CalendarX2, tone: "gold", href: "/portal/immigration/appointments" },
        { label: "Rejected documents", value: urgent.rejected_docs, icon: FileX2, tone: "rose", href: "/portal/immigration/documents" },
        { label: "Pending agreements", value: urgent.agreements_pending, icon: FileSignature, tone: "purple", href: "/portal/immigration/cases" },
    ];
    const maxPipeline = Math.max(1, ...pipeline.map((p) => p.count || 0));
    const maxMonth = Math.max(1, ...monthly.map((m) => m.intakes || 0));

    return (
        <div className="im-dashboard">
            <Head title="Immigration Dashboard" />
            <section className="overview">
                <div className="hero">
                    <SouthernAlps />
                    <div className="welcome">
                        <span><CalendarDays size={16} />{date}</span>
                        <h2>Good {greeting}{firstName && ", " + firstName}</h2>
                        <Link className="primary" href="/portal/immigration/cases">View cases <ArrowRight size={16} /></Link>
                    </div>
                </div>
                <div className="metrics">
                    {metrics.map(({ label, value, icon: Icon, tone, href }) => {
                        const Tile = href ? Link : "div";
                        return (
                            <Tile key={label} href={href} className="metric">
                                <div><span className={`icon ${tone}`}><Icon /></span><strong>{value?.toLocaleString("en-NZ") ?? "—"}</strong></div>
                                <span>{label}</span>
                            </Tile>
                        );
                    })}
                </div>
            </section>
            <div className="layout">
                {visa_statistics && <VisaStatistics statistics={visa_statistics} />}
                <section className="panel urgent">
                    <div className="title">
                        <h2>Urgent actions</h2>
                        <span className="urgentCount">{actions.reduce((sum, a) => sum + (a.value ?? 0), 0)}</span>
                    </div>
                    {actions.map(({ label, value, icon: Icon, tone, href }) => (
                        <Link key={label} className="action" href={href}>
                            <span className={`icon ${tone}`}><Icon /></span>
                            <span>{label}</span><strong>{value ?? 0}</strong><ChevronRight size={16} />
                        </Link>
                    ))}
                </section>
                <NotificationsPanel />
                <Appointments bookings={week_appointments} />
                {/* Visa case pipeline */}
                <div className="panel">
                    <div className="flex items-baseline justify-between mb-4">
                        <div>
                            <h2 className="text-lg font-bold text-gray-900 tracking-tight">Visa case pipeline</h2>
                            <p className="text-[12px] text-gray-500 mt-0.5">Current count of leads in visa-touching stages.</p>
                        </div>
                    </div>
                    <ul className="space-y-3">
                        {pipeline.map((p) => (
                            <li key={p.stage} className="flex items-center gap-3">
                                <span className="w-44 truncate text-[12px] font-semibold text-gray-700">{p.stage}</span>
                                <div className="flex-1 h-3 bg-gray-100 rounded-full overflow-hidden">
                                    <div className="h-full bg-[#50a68f] rounded-full transition-all" style={{ width: `${(p.count / maxPipeline) * 100}%` }} />
                                </div>
                                <span className="w-10 text-right text-sm font-bold text-gray-800 tabular-nums">{p.count}</span>
                            </li>
                        ))}
                    </ul>
                </div>

                {/* INZ pipeline — real lodgement aging */}
                <InzPipelineCard aging={inz_aging} />

                <section className="panel">
                    <div className="flex items-center gap-2 mb-4">
                        <h2 className="im-section-title">Public assessment intakes — last 6 months</h2>
                    </div>
                    <div className="h-48 flex items-end gap-3">
                        {monthly.length === 0 ? (
                            <p className="text-sm text-gray-400">No data yet.</p>
                        ) : monthly.map((m, i) => (
                            <div key={i} className="flex-1 flex flex-col items-center justify-end gap-2 h-full">
                                <span className="text-xs font-semibold text-gray-600">{m.intakes}</span>
                                <div className="w-full rounded-t-xl bg-[#50a68f]" style={{ height: `${Math.max(4, Math.round(((m.intakes || 0) / maxMonth) * 100))}%` }} />
                                <span className="text-[10px] font-bold uppercase tracking-widest text-gray-400">{m.label}</span>
                            </div>
                        ))}
                    </div>
                </section>

                <IaaComplianceCard iaa={iaa} />
                <RecentList title="Recent visa assessments" icon={<ClipboardCheck size={14} />} href="/portal/immigration/assessments" rows={recent_intakes.map((r) => ({
                    id: r.id,
                    title: trim2(`${r.first_name} ${r.last_name}`),
                    subtitle: `${r.current_visa_type || 'Visa enquiry'} · ${fmtDate(r.created_at)}`,
                    badge: r.status,
                }))} />
                <RecentList title="Recent user reviews" icon={<Star size={14} />} href="#" rows={recent_reviews.map((r) => ({
                    id: r.id,
                    title: r.name || 'Anonymous',
                    subtitle: `${r.mode || 'Migration review'} · ${fmtDate(r.created_at)}`,
                    badge: r.status,
                }))} />
            </div>
        </div>
    );
}

function Appointments({ bookings }) {
    const [selected, setSelected] = useState(null);
    // A date-only booking belongs to its saved calendar day in every browser timezone.
    const anchor = bookings[0]?.appointment_date;
    const monday = anchor ? new Date(anchor + "T12:00:00") : new Date();
    monday.setDate(monday.getDate() - (monday.getDay() + 6) % 7);
    const days = Array.from({ length: 7 }, (_, i) => {
        const day = new Date(monday);
        day.setDate(monday.getDate() + i);
        return day;
    });
    const visible = selected ? bookings.filter(b => b.appointment_date === selected) : bookings;
    return (
        <section className="panel">
            <div className="title">
                <h2>This week’s appointments</h2>
                <Link className="view" href="/portal/immigration/appointments">View all <ArrowRight size={15} /></Link>
            </div>
            <div className="week">
                {days.map(day => {
                    const key = day.toLocaleDateString("sv-SE");
                    return (
                        <button key={key} type="button" aria-pressed={selected === key}
                            aria-current={day.toDateString() === new Date().toDateString() ? "date" : undefined}
                            onClick={() => setSelected(selected === key ? null : key)}>
                            {day.toLocaleDateString("en-NZ", { weekday: "short" })}<strong>{day.getDate()}</strong>
                        </button>
                    );
                })}
            </div>
            {selected && <button type="button" className="view mt-2" onClick={() => setSelected(null)}>Show full week</button>}
            {visible.length === 0 && <p className="text-sm text-gray-500 py-6 text-center">No appointments {selected ? "on this day" : "this week"}.</p>}
            {visible.map(a => (
                <div key={a.id} className="meeting">
                    <time>{a.appointment_time || "—"}</time>
                    <div><b>{a.name}</b><small>{a.service_type || "Consultation"} · {fmtDate(a.appointment_date + "T12:00:00")}{a.consultant_name && " · " + a.consultant_name}</small></div>
                    <span className={a.status === "Confirmed" ? "text-emerald-700" : a.status === "Cancelled" ? "text-rose-700" : "text-amber-700"}>{a.status}</span>
                </div>
            ))}
        </section>
    );
}

/**
 * Recent case/document notifications for the logged-in immigration user,
 * fetched from the same feed the bell uses. Surfaces document submissions,
 * replacements, and info updates on their immigration cases directly on the
 * dashboard so they aren't missed.
 */
function NotificationsPanel() {
    const [items, setItems] = useState([]);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        let alive = true;
        fetch("/api/notifications/recent", {
            headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
            credentials: "same-origin",
        })
            .then((r) => (r.ok ? r.json() : { notifications: [] }))
            .then((d) => { if (alive) setItems(d.notifications ?? []); })
            .catch(() => { if (alive) setItems([]); })
            .finally(() => { if (alive) setLoading(false); });
        return () => { alive = false; };
    }, []);

    const open = (n) => {
        const go = () => n.url && router.visit(n.url);
        if (n.is_read) return go();
        router.post(`/notifications/${n.id}/read`, {}, { preserveScroll: true, preserveState: true, onFinish: go });
    };

    return (
        <section className="panel">
            <div className="flex items-center justify-between mb-3">
                <div className="flex items-center gap-2">
                    <h2 className="im-section-title">Case &amp; document activity</h2>
                </div>
                <Link href="/portal/immigration/notifications" className="view">
                    View all
                </Link>
            </div>

            {loading ? (
                <p className="text-sm text-gray-400 italic text-center py-6">Loading…</p>
            ) : items.length === 0 ? (
                <p className="text-sm text-gray-400 italic text-center py-6">No recent activity on your cases.</p>
            ) : (
                <ul className="divide-y divide-gray-50 max-h-80 overflow-y-auto">
                    {items.slice(0, 8).map((n) => {
                        const Icon = NOTIF_ICONS[n.icon] || Bell;
                        return (
                            <li key={n.id}>
                                <button
                                    type="button"
                                    onClick={() => open(n)}
                                    className={`w-full flex items-start gap-3 py-3 text-left hover:bg-gray-50/60 rounded-lg px-2 -mx-2 transition-colors ${n.is_read ? "" : "bg-emerald-50/30"}`}
                                >
                                    <span className="mt-0.5 shrink-0 relative">
                                        {!n.is_read && <span className="absolute -left-1.5 top-1.5 w-1.5 h-1.5 bg-emerald-500 rounded-full" />}
                                        <span className={`flex items-center justify-center w-8 h-8 rounded-full ${NOTIF_COLORS[n.color] || NOTIF_COLORS.gray}`}>
                                            <Icon size={15} />
                                        </span>
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="block text-sm font-semibold text-gray-900 truncate">{n.title}</span>
                                        <span className="block text-xs text-gray-500 line-clamp-2">{n.body}</span>
                                    </span>
                                    <span className="text-[10px] text-gray-400 shrink-0 tabular-nums mt-0.5">{timeAgo(n.created_at)}</span>
                                </button>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}

function RecentList({ title, icon, href, rows }) {
    return (
        <section className="panel">
            <div className="flex items-center justify-between mb-3">
                <div className="flex items-center gap-2">
                    {icon}
                    <h3 className="im-section-title">{title}</h3>
                </div>
                {href !== "#" && (
                    <Link href={href} className="view">
                        View all
                    </Link>
                )}
            </div>
            {rows.length === 0 ? (
                <p className="text-sm text-gray-400 italic text-center py-4">Nothing yet.</p>
            ) : (
                <ul className="divide-y divide-gray-100">
                    {rows.map((r) => (
                        <li key={r.id} className="py-2.5 flex items-center justify-between gap-2">
                            <div className="min-w-0">
                                <p className="text-sm font-medium text-gray-900 truncate">{r.title}</p>
                                <p className="text-[11px] text-gray-500">{r.subtitle}</p>
                            </div>
                            {r.badge && (
                                <span className="inline-flex px-2 py-0.5 rounded text-[10px] font-bold uppercase tracking-wider bg-gray-100 text-gray-600 border border-gray-200">
                                    {r.badge}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function trim2(s) { return (s || '').trim() || 'Unknown'; }

// Real INZ pipeline — counts + worst-aging cases. Green/amber/red driven
// by visa-type expected processing windows (from visa_types seed).
function InzPipelineCard({ aging }) {
    const data = aging || { green: 0, amber: 0, red: 0, rows: [] };
    const total = data.green + data.amber + data.red;
    const max = Math.max(1, data.green, data.amber, data.red);

    if (total === 0) {
        return (
            <div className="panel flex flex-col">
                <div className="flex items-center gap-2 mb-2 text-gray-500">
                    <FileBadge size={14} />
                    <p className="im-section-title">INZ pipeline</p>
                </div>
                <p className="text-sm font-bold text-gray-800 leading-snug">Nothing lodged with INZ</p>
                <p className="text-[11px] text-gray-500 mt-2">
                    Cases with INZ status Lodged / Decision Pending / Info Requested appear here, bucketed by lodgement age vs the visa type's expected window.
                </p>
            </div>
        );
    }

    return (
        <div className="panel flex flex-col">
            <div className="flex items-center justify-between mb-3">
                <div className="flex items-center gap-2 text-gray-500">
                    <FileBadge size={14} />
                    <p className="im-section-title">INZ pipeline</p>
                </div>
                <span className="text-[10px] font-bold uppercase tracking-widest text-gray-400 tabular-nums">{total} cases</span>
            </div>

            <ul className="space-y-2 mb-4">
                <BucketRow label="On track"     value={data.green} max={max} color="bg-emerald-500" />
                <BucketRow label="Approaching"  value={data.amber} max={max} color="bg-amber-500" />
                <BucketRow label="Exceeded"     value={data.red}   max={max} color="bg-rose-500" />
            </ul>

            {data.rows.length > 0 && (
                <>
                    <p className="text-[10px] font-bold uppercase tracking-[0.22em] text-gray-400 mb-1.5">Worst aging</p>
                    <ul className="space-y-1">
                        {data.rows.slice(0, 3).map((r) => (
                            <li key={r.id} className="text-[11px] flex items-center justify-between gap-2">
                                <span className="truncate text-gray-700">{r.name}</span>
                                <span className={`tabular-nums font-bold ${r.bucket === 'red' ? 'text-rose-700' : r.bucket === 'amber' ? 'text-amber-700' : 'text-emerald-700'}`}>
                                    {r.days_since}d / {r.expected_days}d
                                </span>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </div>
    );
}

function BucketRow({ label, value, max, color }) {
    return (
        <li className="flex items-center gap-3">
            <span className="w-24 text-[11px] font-semibold text-gray-700">{label}</span>
            <div className="flex-1 h-2.5 bg-gray-100 rounded-full overflow-hidden">
                <div className={`h-full ${color} rounded-full`} style={{ width: `${(value / max) * 100}%` }} />
            </div>
            <span className="w-8 text-right text-sm font-bold tabular-nums text-gray-700">{value}</span>
        </li>
    );
}

// Real IAA compliance — scoped to the current adviser.
function IaaComplianceCard({ iaa }) {
    if (!iaa) return null;

    const STATUS_META = {
        ok:        { tone: "bg-emerald-50 border-emerald-200 text-emerald-700", icon: <CheckCircle2 size={14} />, label: "Licence current",     hint: "expiry is over 60 days away" },
        expiring:  { tone: "bg-amber-50 border-amber-200 text-amber-700",       icon: <Clock size={14} />,        label: "Licence expiring soon", hint: "renew before the date below" },
        expired:   { tone: "bg-rose-50 border-rose-200 text-rose-700",          icon: <AlertTriangle size={14} />,label: "Licence expired",      hint: "no client advice allowed until renewed" },
        no_expiry: { tone: "bg-amber-50 border-amber-200 text-amber-700",       icon: <AlertTriangle size={14} />,label: "Expiry missing",       hint: "add the expiry date in your profile" },
        missing:   { tone: "bg-rose-50 border-rose-200 text-rose-700",          icon: <AlertTriangle size={14} />,label: "IAA licence not on file", hint: "you'll need this on every case" },
    };
    const meta = STATUS_META[iaa.status] || STATUS_META.missing;

    return (
        <section className={`rounded-2xl border p-5 flex flex-col ${meta.tone.split(' ').slice(0,2).join(' ')}`}>
            <div className="flex items-center gap-2 mb-2">
                <ShieldCheck size={14} />
                <p className="text-[10px] font-bold uppercase tracking-[0.22em]">Compliance</p>
            </div>
            <p className={`text-sm font-bold leading-snug inline-flex items-center gap-1.5 ${meta.tone.split(' ')[2]}`}>
                {meta.icon} {meta.label}
            </p>
            <p className="text-[11px] text-gray-600 mt-2 italic">{meta.hint}</p>

            <dl className="mt-4 space-y-1.5 text-[11px]">
                <div className="flex items-center justify-between">
                    <dt className="text-gray-500">IAA licence #</dt>
                    <dd className="font-mono font-semibold text-gray-800">{iaa.licence_number || '—'}</dd>
                </div>
                <div className="flex items-center justify-between">
                    <dt className="text-gray-500">Expires</dt>
                    <dd className="font-semibold tabular-nums text-gray-800">
                        {iaa.expiry ? new Date(iaa.expiry + 'T00:00:00').toLocaleDateString("en-NZ", { day: "numeric", month: "short", year: "numeric" }) : '—'}
                    </dd>
                </div>
                {iaa.days_to_expiry != null && (
                    <div className="flex items-center justify-between">
                        <dt className="text-gray-500">Days remaining</dt>
                        <dd className={`font-bold tabular-nums ${iaa.days_to_expiry < 0 ? "text-rose-700" : iaa.days_to_expiry <= 60 ? "text-amber-700" : "text-emerald-700"}`}>
                            {iaa.days_to_expiry}
                        </dd>
                    </div>
                )}
            </dl>

            <a href="/portal/immigration/profile" className="mt-4 text-[10px] font-bold uppercase tracking-widest text-gray-700 hover:text-gray-900 underline">
                Update in profile →
            </a>
        </section>
    );
}
