import { Head, Link } from "@inertiajs/react";
import { useState } from "react";
import {
    ArrowUpRight,
    CalendarDays,
    SquareCheckBig,
    Users,
    UserRoundCheck,
    ChevronDown,
    ChevronUp,
    Sparkles,
} from "lucide-react";
import { Title, Metrics, BarChart, date, format } from "@/components/AdminDashboard";
import OpenRequestsCard from "@/components/OpenRequestsCard";

const label = (key) => (key || "Public").replaceAll("_", " ").replace(/^./, (letter) => letter.toUpperCase());
const fmtDate = (iso) =>
    iso ? new Date(iso).toLocaleDateString("en-NZ", { day: "2-digit", month: "short" }) : "";

const fmtTime = (iso) =>
    iso
        ? new Date(iso).toLocaleString("en-NZ", {
              day: "2-digit",
              month: "short",
              hour: "2-digit",
              minute: "2-digit",
          })
        : "";

const fmtRelative = (iso) => {
    if (!iso) return "";
    const diffMs = Date.now() - new Date(iso).getTime();
    const mins = Math.floor(diffMs / 60000);
    if (mins < 1) return "just now";
    if (mins < 60) return `${mins}m ago`;
    const hours = Math.floor(mins / 60);
    if (hours < 24) return `${hours}h ago`;
    const days = Math.floor(hours / 24);
    if (days < 7) return `${days}d ago`;
    return fmtDate(iso);
};

const STATUS_PILL_STYLE = {
    confirmed: "bg-emerald-100 text-emerald-700",
    pending: "bg-amber-100 text-amber-700",
    cancelled: "bg-red-100 text-red-700",
    completed: "bg-gray-200 text-gray-700",
};
function StatusPill({ status }) {
    if (!status) return null;
    return (
        <span
            className={`text-[9px] font-bold uppercase tracking-wider px-1.5 py-0.5 rounded ${STATUS_PILL_STYLE[status] || "bg-gray-100 text-gray-600"} flex-shrink-0`}
        >
            {status}
        </span>
    );
}

const AI_PILL = {
    completed: { color: "bg-emerald-100 text-emerald-700", label: "Done" },
    processing: { color: "bg-blue-100 text-blue-700", label: "Analyzing" },
    failed: { color: "bg-red-100 text-red-700", label: "Failed" },
};
function AiStatusPill({ status }) {
    const cfg = AI_PILL[status];
    if (!cfg) return null;
    return (
        <span
            className={`text-[9px] font-bold uppercase tracking-wider px-1.5 py-0.5 rounded ${cfg.color} flex-shrink-0 inline-flex items-center gap-0.5`}
        >
            <Sparkles size={9} /> {cfg.label}
        </span>
    );
}
function Tasks({ rows }) {
    const [table, show] = useState(false);
    return (
        <section className="panel chartPanel">
            <Title
                side={
                    <div className="mode" aria-label="Task view">
                        {["Chart", "Table"].map((s, i) => (
                            <button key={s} aria-pressed={table === !!i} onClick={() => show(!!i)}>
                                {s}
                            </button>
                        ))}
                    </div>
                }
            >
                Team workload
            </Title>
            {!table ? (
                <>
                    <div className="key">
                        <span>
                            <i />
                            Open tasks
                        </span>
                        <span>
                            <i />
                            Completed in 7 days
                        </span>
                    </div>
                    <BarChart data={rows} />
                </>
            ) : (
                <table>
                    <thead>
                        <tr>
                            <th>Department</th>
                            <th>Open</th>
                            <th>Overdue</th>
                            <th>Done · 7d</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map(([d, o, c, v]) => (
                            <tr key={d}>
                                <td>{d}</td>
                                <td>{o}</td>
                                <td>{v}</td>
                                <td>{c}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </section>
    );
}

const colors = ["#104e40", "#36a77f", "#b6dd70", "#f6bb7a", "#a6badb", "#8878ab", "#c9d2c8"];
function Sources({ sources, total }) {
    const [sel, set] = useState(null);
    // The controller returns the top six named sources. Include the remainder
    // so each segment uses the same denominator as the headline total.
    const entries = sources.map((s) => [s.source, Number(s.count)]);
    const rest = total - entries.reduce((n, [, count]) => n + count, 0);
    if (rest > 0) entries.push(["Other / unspecified", rest]);
    const active = entries[sel];
    let acc = 0;
    return (
        <section className="panel sources">
            <Title>Lead sources</Title>
            {!total ? (
                <small>No leads yet</small>
            ) : (
                <div className="ringbox">
                    <div className="sourceRing">
                        <svg viewBox="0 0 120 120" aria-hidden>
                            {entries.map(([name, num], i) => {
                                const size = (num / total) * 100,
                                    offset = acc;
                                acc += size;
                                const gap = entries.length === 1 ? 0 : Math.min(0.75, size * 0.15);
                                return (
                                    <circle
                                        key={i}
                                        onPointerEnter={() => set(i)}
                                        onPointerLeave={() => set(null)}
                                        cx="60"
                                        cy="60"
                                        r="49"
                                        pathLength="100"
                                        stroke={colors[i]}
                                        strokeWidth={sel === i ? 19 : 15}
                                        strokeDasharray={size - gap + " 100"}
                                        strokeDashoffset={-offset}
                                        fill="none"
                                    />
                                );
                            })}
                        </svg>
                        <div>
                            <strong>{format(active?.[1] ?? total)}</strong>
                            <small>{active?.[0] ?? "Total leads"}</small>
                        </div>
                    </div>
                    <div className="legend">
                        {entries.map(([name, num], i) => (
                            <div
                                tabIndex={0}
                                aria-label={name + " " + format(num)}
                                key={i}
                                className={sel === i ? "lit" : ""}
                                onPointerEnter={() => set(i)}
                                onPointerLeave={() => set(null)}
                                onFocus={() => set(i)}
                                onBlur={() => set(null)}
                            >
                                <i style={{ background: colors[i] }} />
                                <span title={name}>{name}</span>
                                <b>
                                    {sel === i
                                        ? format(num)
                                        : ((num / total) * 100).toFixed(1).replace(".0", "") + "%"}
                                </b>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </section>
    );
}
function Team({ staff, recent }) {
    const [done, set] = useState(false);
    return (
        <section className="panel team">
            <Title
                side={
                    <div className="mode">
                        <button aria-pressed={!done} onClick={() => set(false)}>
                            Open
                        </button>
                        <button aria-pressed={done} onClick={() => set(true)}>
                            Done
                        </button>
                    </div>
                }
            >
                {done ? "Recently done" : "Staff workload"}
            </Title>
            {done
                ? recent.map((t) => (
                      <div className="row" key={t.id}>
                          <div>
                              {t.title}
                              <small>
                                  {t.assignee || "Unassigned"}
                                  {t.lead_name && (
                                      <>
                                          {" "}
                                          · <Link href={"/admin/leads/" + t.lead_id}>{t.lead_name}</Link>
                                      </>
                                  )}
                              </small>
                          </div>
                          <small>{fmtRelative(t.completed_at)}</small>
                      </div>
                  ))
                : staff.map(({ id, name, role, open, overdue }, i) => (
                      <div className="row" key={id}>
                          <span className={"avatar a" + (i % 3)}>
                              {name
                                  .split(" ")
                                  .slice(0, 2)
                                  .map((s) => s[0])
                                  .join("")
                                  .toUpperCase()}
                          </span>
                          <div>
                              {name}
                              <small>{role && label(role)}</small>
                          </div>
                          <span className="end">
                              {open} open<small>{overdue} overdue</small>
                          </span>
                      </div>
                  ))}
            {!(done ? recent : staff).length && (
                <small>{done ? "No recent completions" : "No assigned open tasks"}</small>
            )}
        </section>
    );
}
function Pipeline({ pipeline }) {
    const [all, set] = useState(false);
    const max = Math.max(1, ...pipeline.map((p) => p.count));
    return (
        <section className="panel pipe">
            <Title
                side={
                    pipeline.length > 5 && (
                        <button className="link" onClick={() => set(!all)} aria-expanded={all}>
                            {all ? "Show fewer" : "All " + pipeline.length + " stages"}
                            {all ? <ChevronUp size={14} /> : <ChevronDown size={14} />}
                        </button>
                    )
                }
            >
                Lead pipeline
            </Title>
            {pipeline.slice(0, all ? pipeline.length : 5).map(({ stage, count }) => (
                <div className="stage" key={stage}>
                    {stage}
                    <div>
                        <span style={{ width: (count / max) * 100 + "%" }} />
                    </div>
                    <b>{format(count)}</b>
                </div>
            ))}
            {!pipeline.length && <small>No stages yet</small>}
        </section>
    );
}
function Eligibility({ buckets }) {
    const scores = ["85+", "70-84", "50-69", "30-49", "<30"].map((s, i) => [
        s,
        buckets[s] || 0,
        ["#145646", "#7bb568", "#e7d26b", "#f5ac65", "#df7961"][i],
    ]);
    const total = scores.reduce((n, [, count]) => n + count, 0);
    return (
        <section className="panel scores">
            <Title>AI eligibility</Title>
            <small>{format(total)} assessed leads</small>
            <div className="scoreline">
                {scores
                    .filter(([, n]) => n > 0)
                    .map(([s, n, c]) => (
                        <i key={s} style={{ flex: n, background: c }} />
                    ))}
            </div>
            {scores.map(([s, n, c]) => (
                <div key={s}>
                    <i style={{ background: c }} />
                    {s}
                    <b>{n}</b>
                </div>
            ))}
        </section>
    );
}

export default function SuperDashboard({
    kpis = {},
    pipeline = [],
    sources = [],
    aiBuckets = {},
    taskByDept = [],
    topAssignees = [],
    recentDone = [],
    upcomingBookings = [],
    bookingsConfirmed = 0,
    bookingsPending = 0,
    recentAssessments = [],
    activity = [],
    generatedAt,
    ticketSummary,
}) {
    const metrics = [
        ["Total leads", format(kpis.total_leads), Users, "+" + format(kpis.new_leads_7d), "in 7 days"],
        ["Converted", format(kpis.converted_total), UserRoundCheck, null, "Students, cases & tenants"],
        ["Open tasks", format(kpis.open_tasks), SquareCheckBig, format(kpis.overdue_tasks), "overdue"],
        [
            "Bookings this week",
            format(kpis.bookings_this_week),
            CalendarDays,
            format(kpis.bookings_today),
            "today",
        ],
    ];
    const rows = taskByDept.map((d) => [label(d.department), d.open, d.done_7d, d.overdue]);
    return (
        <div className="lv-dashboard">
            <Head title="Super Admin Dashboard" />
            <div className="heading">
                <div>
                    <h1>Super Dashboard</h1>
                    <div className="description">
                        Cross-department overview{" "}
                        {generatedAt && (
                            <span title={fmtTime(generatedAt)}>Updated {fmtRelative(generatedAt)}</span>
                        )}
                    </div>
                </div>
                <div className="filters">
                    <span className="date">
                        <CalendarDays size={16} />
                        {date(generatedAt ? new Date(generatedAt) : new Date())}
                    </span>
                    <Link className="switch" href="/admin/dashboard">
                        Standard dashboard
                        <ArrowUpRight size={15} />
                    </Link>
                </div>
            </div>
            <Metrics items={metrics} />
            <div className="grid">
                <Tasks rows={rows} />
                <Sources sources={sources} total={kpis.total_leads} />
                <OpenRequestsCard summary={ticketSummary} />
                <Team staff={topAssignees} recent={recentDone} />
                <Pipeline pipeline={pipeline} />
                <Eligibility buckets={aiBuckets} />
                <section className="panel">
                    <Title>Upcoming bookings</Title>
                    <small>
                        {bookingsConfirmed} confirmed · {bookingsPending} pending
                    </small>
                    {!upcomingBookings.length && <small>No upcoming bookings</small>}
                    {upcomingBookings.map((b) => (
                        <div className="row" key={b.id}>
                            <span className="calday">{fmtDate(b.appointment_date)}</span>
                            <div>
                                {b.lead_id ? (
                                    <Link href={"/admin/leads/" + b.lead_id}>{b.name}</Link>
                                ) : (
                                    b.name
                                )}
                                <small>
                                    {b.service_type || "Consultation"} · {b.consultant_name || "Unassigned"}
                                </small>
                            </div>
                            <span className="end">
                                {b.appointment_time}
                                <small>
                                    <StatusPill status={b.status} />
                                </small>
                            </span>
                        </div>
                    ))}
                </section>
                <section className="panel">
                    <Title>Free assessments</Title>
                    <small>Recent submissions</small>
                    {!recentAssessments.length && <small>No submissions yet</small>}
                    {recentAssessments.map((l) => (
                        <Link className="row" href={"/admin/leads/" + l.id} key={l.id}>
                            <div>
                                {l.name} <em>#{l.lead_id}</em>
                                <small>
                                    {l.stage || "Unstaged"} · {fmtRelative(l.created_at)}
                                </small>
                            </div>
                            <AiStatusPill status={l.ai_analysis_status} />
                        </Link>
                    ))}
                </section>
                <section className="panel full">
                    <Title>Cross-department activity</Title>
                    {!activity.length && <small>No recent activity</small>}
                    {activity.map((a) => (
                        <div className="row" key={a.id}>
                            <span className="pill">{label(a.portal)}</span>
                            <div>
                                {a.description || a.action}
                                <small>
                                    {a.actor_name}
                                    {a.actor_role && " · " + label(a.actor_role)}
                                </small>
                            </div>
                            <small title={fmtTime(a.created_at)}>{fmtRelative(a.created_at)}</small>
                        </div>
                    ))}
                </section>
            </div>
        </div>
    );
}
