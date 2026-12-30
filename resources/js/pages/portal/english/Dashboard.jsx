import { Metrics } from "../../../components/AdminDashboard";
import { Head, Link } from "@inertiajs/react";
import { Languages, Users, Award, ClipboardCheck } from "lucide-react";
import Pagination from "@/components/ui/Pagination";

const fmtDate = (iso) => (iso ? new Date(iso).toLocaleDateString("en-US", { day: "2-digit", month: "short", year: "numeric" }) : "—");

export default function EnglishDashboard({ learnerStats, recentLearners = [], completedReviews }) {
    if (!learnerStats) {
        return (
            <div className="space-y-6">
                <Head title="English Dashboard" />
                <h1>English Dashboard</h1>
                <p role="alert">Test figures are unavailable. Please refresh the page to try again.</p>
            </div>
        );
    }

    const metricsItems = [
        ["Learners tested", learnerStats.total, Users, null, "Marked as taken"],
        ["Logged this month", learnerStats.this_month, Languages, null, "By study plan date"],
        ["IELTS taken", learnerStats.ielts, Award, null, `${learnerStats.ielts_pending} pending`],
        ["PTE taken", learnerStats.pte, ClipboardCheck, null, `${learnerStats.pte_pending} pending`],
    ];

    return (
        <div className="space-y-6 max-w-7xl mx-auto">
            <Head title="English Dashboard" />

            <h1>English Dashboard</h1>
            <div className="lv-dashboard lv-figures">
                <Metrics items={metricsItems} />
            </div>

            <section aria-labelledby="completed-english-reviews" className="bg-white rounded-3xl border border-gray-50 shadow-sm overflow-hidden">
                <div className="px-6 py-5 flex items-center justify-between gap-3">
                    <h2 id="completed-english-reviews" className="text-lg font-bold text-gray-900">Completed English Reviews</h2>
                    <Link href="/portal/english/learners" className="text-sm font-medium text-emerald-700 hover:underline">View learners</Link>
                </div>
                {completedReviews?.data?.length ? (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left">
                            <thead className="bg-gray-50 text-xs font-semibold uppercase text-gray-500">
                                <tr><th className="px-6 py-3">Learner</th><th className="px-6 py-3">Recorded</th></tr>
                            </thead>
                            <tbody className="divide-y divide-gray-50">
                                {completedReviews.data.map(review => (
                                    <tr key={review.id}>
                                        <td className="px-6 py-3 text-sm">
                                            <Link className="font-semibold text-emerald-700 hover:underline" href={`/portal/english/leads/${review.learner_id}`}>{review.name}</Link>
                                            <div className="text-xs text-gray-500">{review.reference}</div>
                                        </td>
                                        <td className="px-6 py-3 text-sm text-gray-600">{fmtDate(review.recorded_at)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : <p className="px-6 pb-5 text-sm text-gray-500">No completed reviews recorded yet.</p>}
                <Pagination links={completedReviews?.links ?? []} />
            </section>

            <div className="bg-white rounded-3xl border border-gray-50 shadow-sm overflow-hidden">
                <div className="px-6 py-5 flex items-center justify-between">
                    <h2 className="text-lg font-bold text-gray-900">Recent test records</h2>
                    <span className="text-xs text-gray-400">Study plans marked as taken</span>
                </div>
                <div className="overflow-x-auto">
                    <table className="w-full text-left">
                        <thead>
                            <tr className="bg-gray-50/50 border-y border-gray-100 text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                <th className="px-6 py-3">Learner</th>
                                <th className="px-6 py-3">Test</th>
                                <th className="px-6 py-3">Score</th>
                                <th className="px-6 py-3">Test date</th>
                                <th className="px-6 py-3">Logged</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-50">
                            {recentLearners.length === 0 ? (
                                <tr><td colSpan={5} className="px-6 py-12 text-center text-gray-400 text-sm">No tests marked as taken.</td></tr>
                            ) : recentLearners.map((l) => (
                                <tr key={l.id} className="hover:bg-gray-50/40">
                                    <td className="px-6 py-3"><div className="font-semibold text-gray-900 text-sm">{l.name}</div><div className="text-xs text-gray-400">{l.email || "—"}</div></td>
                                    <td className="px-6 py-3 text-sm text-gray-600">{l.test_type?.trim() || "Unspecified"}</td>
                                    <td className="px-6 py-3 text-sm text-gray-600">{l.test_score || "—"}</td>
                                    <td className="px-6 py-3 text-sm text-gray-500">{fmtDate(l.test_date)}</td>
                                    <td className="px-6 py-3 text-sm text-gray-500">{fmtDate(l.created_at)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            <div className="bg-emerald-50 border border-emerald-100 rounded-3xl p-6 text-sm text-emerald-900">
                <p className="font-semibold mb-1">Other test types ({learnerStats.other}) · Unspecified ({learnerStats.unspecified})</p>
                <p>Each learner counts once in the total and once per test type taken. Academic tests count under IELTS or PTE. Pending selections and archived leads are excluded from taken counts.</p>
            </div>
        </div>
    );
}
