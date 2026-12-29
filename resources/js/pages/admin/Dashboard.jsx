import { useState } from "react";
import { Head, Link, usePage } from "@inertiajs/react";
import {
    Users,
    CalendarDays,
    UserCheck,
    ClipboardList,
    ArrowUpRight,
    ChevronLeft,
    ChevronRight,
    Search,
    X,
} from "lucide-react";
import { Title, Metrics, BarChart, date, format } from "@/components/AdminDashboard";
import OpenRequestsCard from "@/components/OpenRequestsCard";

function Calendar({ today, kpis }) {
    const rate = kpis.leads ? Math.round(1000 * kpis.converted / kpis.leads) / 10 : null;
    const [offset, move] = useState(0);
    const days = Array.from(
        { length: 7 },
        (_, i) =>
            new Date(
                today.getFullYear(),
                today.getMonth(),
                today.getDate() - ((today.getDay() + 6) % 7) + i + 7 * offset,
            ),
    );
    return (
        <div className="widgets">
            <section className="panel calendar">
                <Title
                    side={
                        <div className="arrows">
                            {[-1, 1].map((n, i) => (
                                <button
                                    key={n}
                                    aria-label={i ? "Next week" : "Previous week"}
                                    onClick={() => move(offset + n)}
                                >
                                    {i ? <ChevronRight size={16} /> : <ChevronLeft size={16} />}
                                </button>
                            ))}
                        </div>
                    }
                >
                    {date(days[3], { month: "long", year: "numeric" })}
                </Title>
                <div className="days">
                    {days.map((d) => (
                        <span key={+d} title={date(d)} className={date(d) === date(today) ? "now" : ""}>
                            {date(d, { weekday: "short" })}
                            <b>{d.getDate()}</b>
                        </span>
                    ))}
                </div>
            </section>
            <section className="panel community">
                <div>
                    <h2>Conversion rate</h2>
                    <div className="note">{format(kpis.converted)} of {format(kpis.leads)} new leads</div>
                </div>
                <div className="mini" style={{ "--rate": (rate ?? 0) + "%" }}>{rate == null ? "—" : rate + "%"}</div>
            </section>
        </div>
    );
}
function Recent({ bookings }) {
    const [q, set] = useState(""),
        [search, toggle] = useState(false);
    const matches = bookings.filter((b) =>
        [b.service, b.id, b.status, b.date].join(" ").replaceAll("_", " ").toLowerCase().includes(q.trim().toLowerCase()),
    );
    return (
        <section className="panel recent">
            <Title
                side={
                    <div className="arrows">
                        <button
                            aria-label="Search bookings"
                            onClick={() => {
                                set("");
                                toggle(!search);
                            }}
                        >
                            {search ? <X size={16} /> : <Search size={16} />}
                        </button>
                        <Link aria-label="Bookings" href="/admin/booking">
                            <ArrowUpRight size={16} />
                        </Link>
                    </div>
                }
            >
                Recent bookings
            </Title>
            {search && (
                <input
                    autoFocus
                    placeholder="Search bookings"
                    aria-label="Filter recent bookings"
                    value={q}
                    onChange={(e) => set(e.target.value)}
                />
            )}
            {matches.map(({ service, date, id, status }) => (
                <div className="row" key={id}>
                    <span className="service">
                        <CalendarDays size={17} />
                    </span>
                    <div>
                        {service?.replaceAll("_", " ")}
                        <small>
                            {date} · #{id}
                        </small>
                    </div>
                    <span className="end">
                        <small className={status?.toLowerCase() === "confirmed" ? "paid" : "pending"}>{status}</small>
                    </span>
                </div>
            ))}
            {!matches.length && <p role="status">{bookings.length ? "No matching bookings." : "No bookings for this period."}</p>}
        </section>
    );
}

export default function Dashboard({ ticketSummary, period = "Month", today: todayISO, months = [], kpis = {}, bookings = [] }) {
    const { auth } = usePage().props;
    const today = todayISO ? new Date(todayISO + "T12:00:00") : new Date();
    const dayAt = (n) => new Date(today.getFullYear(), today.getMonth(), today.getDate() + n);
    const monday = -((today.getDay() + 6) % 7);
    const dates = {
        Day: date(today),
        Week:
            date(dayAt(monday), { day: "numeric", month: "short" }) +
            " – " +
            date(dayAt(monday + 6), { day: "numeric", month: "short", year: "numeric" }),
        Month:
            "1 – " +
            date(new Date(today.getFullYear(), today.getMonth() + 1, 0), {
                day: "numeric",
                month: "short",
                year: "numeric",
            }),
        Year: today.getFullYear(),
    };

    const metrics = [
        ["New leads", format(kpis.leads), Users, null, "Created this period"],
        ["Converted", format(kpis.converted), UserCheck, null, "Of these new leads"],
        ["Open tasks", format(kpis.open_tasks), ClipboardList, null, "Created this period"],
        ["Bookings", format(kpis.bookings), CalendarDays, null, "By appointment date"],
    ];
    return (
        <div className="lv-dashboard">
            <Head title="Admin Dashboard" />
            <div className="heading">
                <div>
                    <h1>Dashboard</h1>
                    <div className="description">
                        Leads, tasks and bookings
                    </div>
                </div>
                <div className="filters">
                    <div className="mode" aria-label="Dashboard date range">
                        {["Day", "Week", "Month", "Year"].map((p) => (
                            <Link key={p} href={"/admin/dashboard?period=" + p} aria-current={p === period ? "page" : undefined}>
                                {p}
                            </Link>
                        ))}
                    </div>
                    <span className="date">
                        <CalendarDays size={16} />
                        {dates[period]}
                    </span>
                    {auth?.user?.role === "super_admin" && (
                        <Link className="switch" href="/admin/super-dashboard">
                            Super Dashboard
                            <ArrowUpRight size={15} />
                        </Link>
                    )}
                </div>
            </div>
            <Metrics items={metrics} />
            <div className="grid">
                <section className="panel chartPanel">
                    <Title
                        side={
                            <Link aria-label="Open leads" className="square" href="/admin/leads">
                                <ArrowUpRight size={17} />
                            </Link>
                        }
                    >
                        New leads overview
                    </Title>
                    <div className="key">
                        <span>
                            <i />
                            Leads · Last 6 months
                        </span>
                    </div>
                    <BarChart standard data={months} />
                </section>
                <Calendar today={today} kpis={kpis} />
                <Recent bookings={bookings} />
                <OpenRequestsCard summary={ticketSummary} />
            </div>
        </div>
    );
}
