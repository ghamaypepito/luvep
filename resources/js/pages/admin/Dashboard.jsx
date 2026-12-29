import { useState } from "react";
import { Head, Link, usePage } from "@inertiajs/react";
import {
    Users,
    CalendarDays,
    Receipt,
    ClipboardList,
    ArrowUpRight,
    ChevronLeft,
    ChevronRight,
    Search,
    X,
    Video,
    Globe2,
    FileText,
} from "lucide-react";
import { Title, Metrics, BarChart, date } from "@/components/AdminDashboard";
import OpenRequestsCard from "@/components/OpenRequestsCard";

// The standard route only supplies live tickets. Keep the existing demo series
// clearly distinguished from the live Super Dashboard and ticket feed.
const bookings = [
    ["Consultation call", "Aria Smith", "#3456791", "$372.00", "Paid", Video],
    ["Visa assessment", "John Doe", "#3456792", "$150.00", "Pending", Globe2],
    ["Document review", "Jane Lane", "#3456793", "$85.00", "Paid", FileText],
];
const metrics = [
    ["Total revenue", "$23,902", Receipt, "+4.2%"],
    ["Active leads", "16,815", Users, "+1.7%"],
    ["New forms", "1,457", ClipboardList, "−2.9%"],
    ["Total bookings", "2,023", CalendarDays, "+0.9%"],
];
function Calendar({ today }) {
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
                    <h2>Community growth</h2>
                    <div className="note">
                        <b>
                            <ArrowUpRight size={14} />
                            0.9%
                        </b>
                        from last month
                    </div>
                </div>
                <div className="mini">65%</div>
            </section>
        </div>
    );
}
function Recent() {
    const [q, set] = useState(""),
        [search, toggle] = useState(false);
    const matches = bookings.filter((b) =>
        b.slice(0, 5).join(" ").toLowerCase().includes(q.trim().toLowerCase()),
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
                    aria-label="Filter sample bookings"
                    value={q}
                    onChange={(e) => set(e.target.value)}
                />
            )}
            {matches.map(([service, name, id, amt, status, Icon]) => (
                <div className="row" key={id}>
                    <span className="service">
                        <Icon size={17} />
                    </span>
                    <div>
                        {service}
                        <small>
                            {name} · {id}
                        </small>
                    </div>
                    <span className="end">
                        {amt}
                        <small className={status === "Paid" ? "paid" : "pending"}>{status}</small>
                    </span>
                </div>
            ))}
            {!matches.length && <p role="status">No matching bookings.</p>}
        </section>
    );
}

export default function Dashboard({ ticketSummary }) {
    const { auth } = usePage().props;
    const [period, change] = useState("Month");
    const today = new Date();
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

    const months = [5000, 4500, 7500, 3500, 6500, 2500].map((v, i) => [
        date(new Date(today.getFullYear(), today.getMonth() - 5 + i, 1), { month: "short" }),
        v,
    ]);
    return (
        <div className="lv-dashboard">
            <Head title="Admin Dashboard" />
            <div className="heading">
                <div>
                    <h1>Dashboard</h1>
                    <div className="description">
                        Leads, revenue and bookings <span>Sample data</span>
                    </div>
                </div>
                <div className="filters">
                    <div className="mode" aria-label="Sample date range">
                        {["Day", "Week", "Month", "Year"].map((p) => (
                            <button key={p} aria-pressed={p === period} onClick={() => change(p)}>
                                {p}
                            </button>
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
            <Metrics items={metrics} trends />
            <div className="grid">
                <section className="panel chartPanel">
                    <Title
                        side={
                            <Link aria-label="Open leads" className="square" href="/admin/leads">
                                <ArrowUpRight size={17} />
                            </Link>
                        }
                    >
                        Total leads overview
                    </Title>
                    <div className="key">
                        <span>
                            <i />
                            Leads · Last 6 months
                        </span>
                    </div>
                    <BarChart standard data={months} />
                </section>
                <Calendar today={today} />
                <Recent />
                <OpenRequestsCard summary={ticketSummary} />
            </div>
        </div>
    );
}
