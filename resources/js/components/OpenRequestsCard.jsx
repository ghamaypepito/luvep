import { Link } from "@inertiajs/react";
import { ArrowUpRight, ChevronRight } from "lucide-react";

import { Title } from "./AdminDashboard";
const PRIORITY_DOT = {
    low: "bg-gray-300",
    normal: "bg-gray-400",
    high: "bg-amber-500",
    urgent: "bg-rose-500",
};
const ago = (iso) => {
    if (!iso) return "";
    const d = Math.floor((Date.now() - new Date(iso).getTime()) / 86400000);
    return d <= 0 ? "today" : d === 1 ? "yesterday" : `${d}d ago`;
};

/**
 * Compact dashboard widget — open system-request count + the latest few,
 * linking to the full board. Triagers see it; it does not duplicate the board.
 */
export default function OpenRequestsCard({ summary = { open_count: 0, recent: [] } }) {
    const { open_count = 0, recent = [] } = summary || {};

    return (
        <section className="panel tickets">
            <Title
                side={
                    <Link className="link" href="/admin/system-tickets">
                        View all <ArrowUpRight size={15} />
                    </Link>
                }
            >
                System tickets <small className="count">{open_count} open</small>
            </Title>
            {recent.length === 0 && <small>No open tickets</small>}
            {recent.map((t) => (
                <Link key={t.id} className="row" href="/admin/system-tickets">
                    <i
                        className={"priority " + (PRIORITY_DOT[t.priority] || "bg-gray-300")}
                        title={t.priority}
                    />
                    <div>
                        {t.title}
                        <small>
                            {t.department || "—"} · {ago(t.created_at)}
                        </small>
                    </div>
                    <span className="ref">{t.ticket_ref}</span>
                    <ChevronRight size={15} />
                </Link>
            ))}
        </section>
    );
}
