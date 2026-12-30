import { useRef, useState } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { Users, Search, Plus } from "lucide-react";
import Pagination from "@/components/ui/Pagination";

const fmtDate = (iso) =>
    iso ? new Date(iso).toLocaleDateString("en-US", { day: "2-digit", month: "short", year: "numeric" }) : "—";

function LearnerStage({ learner, stages }) {
    const form = useForm({});
    const stage = learner.english_stage ?? "";

    return (
        <>
            <select aria-label={`Stage for ${learner.name}`} value={stage} disabled={form.processing}
                onChange={event => {
                    const nextStage = event.target.value;
                    form.transform(() => ({ stage: nextStage }));
                    form.patch(`/portal/english/learners/${learner.id}/stage`, { preserveScroll: true });
                }}
                className="rounded-lg border border-gray-200 bg-white px-2.5 py-1 text-sm text-gray-700 disabled:opacity-60">
                {!Object.hasOwn(stages, stage) && <option value={stage} disabled>{stage || "Select stage"}</option>}
                {Object.entries(stages).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </select>
            {form.errors.stage && <p role="alert" className="mt-1 text-xs text-red-700">{form.errors.stage}</p>}
        </>
    );
}

function AddLearner() {
    const dialog = useRef(null);
    const form = useForm({ first_name: "", last_name: "", email: "", phone: "" });
    const fields = [
        { key: "first_name", label: "Given names", required: true, autoComplete: "given-name" },
        { key: "last_name", label: "Family name", autoComplete: "family-name" },
        { key: "email", label: "Email", type: "email", autoComplete: "email" },
        { key: "phone", label: "Phone", type: "tel", autoComplete: "tel" },
    ];

    return <>
        <button type="button" onClick={() => dialog.current.showModal()}
            className="inline-flex items-center gap-2 rounded-xl bg-emerald-800 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-900">
            <Plus size={15} /> Add learner
        </button>
        <dialog ref={dialog} aria-labelledby="new-english-learner"
            className="fixed inset-0 m-auto w-[calc(100%-2rem)] max-w-lg rounded-2xl bg-white p-6 text-gray-900 shadow-xl backdrop:bg-black/40">
            <form className="space-y-4" onSubmit={event => {
                event.preventDefault();
                form.post("/portal/english/learners");
            }}>
                <div>
                    <h2 id="new-english-learner" className="text-lg font-bold">Add learner</h2>
                    <p className="mt-1 text-sm text-gray-500">For an existing client, open their profile and use Add pathway.</p>
                </div>
                {form.errors.identity && <p role="alert" className="text-sm text-red-700">{form.errors.identity}</p>}
                {fields.map(field => (
                    <label key={field.key} className="block text-sm font-medium">
                        {field.label}
                        <input className="mt-1 w-full rounded-xl border border-gray-200 px-3 py-2"
                            type={field.type ?? "text"} required={field.required} autoComplete={field.autoComplete}
                            disabled={form.processing}
                            value={form.data[field.key]} onChange={event => form.setData(field.key, event.target.value)} />
                        {form.errors[field.key] && <span className="mt-1 block text-xs text-red-700">{form.errors[field.key]}</span>}
                    </label>
                ))}
                <p className="text-xs text-gray-500">Email and phone are optional. Enter either to check for an existing record.</p>
                <div className="flex justify-end gap-2">
                    <button type="button" className="rounded-lg px-3 py-2 text-sm" disabled={form.processing}
                        onClick={() => dialog.current.close()}>Cancel</button>
                    <button type="submit" disabled={form.processing}
                        className="rounded-lg bg-emerald-800 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Save learner</button>
                </div>
            </form>
        </dialog>
    </>;
}

export default function Learners({ learners = { data: [], links: [] }, stages = {}, legacyStages = [], filters = {} }) {
    const [search, setSearch] = useState(filters.search ?? "");
    const rows = learners?.data ?? [];
    const reviewForm = useForm({});

    const applyFilters = (next = {}) => {
        const params = {
            stage: next.stage !== undefined ? next.stage : filters.stage ?? "",
            search: next.search !== undefined ? next.search : search,
        };
        // Drop empties so the URL stays clean.
        Object.keys(params).forEach((k) => !params[k] && delete params[k]);
        router.get("/portal/english/learners", params, { preserveState: true, preserveScroll: true, replace: true });
    };

    return (
        <div className="space-y-6 max-w-7xl mx-auto">
            <Head title="English Learners" />

            <header className="flex items-end justify-between gap-4 flex-wrap">
                <div>
                    <h1 className="text-2xl font-bold text-gray-900 flex items-center gap-2">
                        <Users className="w-6 h-6 text-emerald-600" /> Learners
                    </h1>
                    <p className="text-sm text-gray-500 mt-1">Leads enrolled with the English team (PTE / DIY prep).</p>
                </div>
                <AddLearner />
            </header>

            {/* Filters */}
            <div className="flex flex-wrap items-center gap-3">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        applyFilters({ search });
                    }}
                    className="relative flex-1 min-w-[220px] max-w-sm"
                >
                    <Search className="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Search name, email, phone…"
                        className="w-full pl-9 pr-3 py-2 rounded-xl border border-gray-200 text-sm focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 outline-none"
                    />
                </form>

                <select
                    aria-label="Filter by stage"
                    value={filters.stage ?? ""}
                    onChange={(e) => applyFilters({ stage: e.target.value })}
                    className="px-3 py-2 rounded-xl border border-gray-200 text-sm bg-white focus:ring-2 focus:ring-emerald-500 outline-none"
                >
                    <option value="">All stages</option>
                    {Object.entries(stages).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                    {legacyStages.map(stage => <option key={stage} value={stage}>{stage}</option>)}
                    {filters.stage && !Object.hasOwn(stages, filters.stage) && !legacyStages.includes(filters.stage) &&
                        <option value={filters.stage}>{filters.stage}</option>}
                </select>
            </div>

            {/* Table */}
            <div className="bg-white rounded-3xl border border-gray-50 shadow-sm overflow-hidden">
                <div className="overflow-x-auto">
                    <table className="w-full text-left">
                        <thead>
                            <tr className="bg-gray-50/50 border-y border-gray-100 text-xs font-semibold text-gray-500 uppercase tracking-wider">
                                <th className="px-6 py-3">Learner</th>
                                <th className="px-6 py-3">Phone</th>
                                <th className="px-6 py-3">Stage</th>
                                <th className="px-6 py-3">English Review</th>
                                <th className="px-6 py-3">Last activity</th>
                                <th className="px-6 py-3 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-50">
                            {rows.length === 0 ? (
                                <tr>
                                    <td colSpan={6} className="px-6 py-16 text-center">
                                        <p className="text-sm font-semibold text-gray-600">No learners match these filters.</p>
                                    </td>
                                </tr>
                            ) : (
                                rows.map((l) => (
                                    <tr key={l.id} className="hover:bg-gray-50/40">
                                        <td className="px-6 py-3">
                                            <div className="font-semibold text-gray-900 text-sm">{l.name}</div>
                                            <div className="text-xs text-gray-400">{l.email || "—"}</div>
                                        </td>
                                        <td className="px-6 py-3 text-sm text-gray-600">{l.phone || "—"}</td>
                                        <td className="px-6 py-3">
                                            <LearnerStage learner={l} stages={stages} />
                                        </td>
                                        <td className="px-6 py-3 text-sm">
                                            {l.review_recorded_at ? (
                                                <span className="font-medium text-emerald-700">Completed · {fmtDate(l.review_recorded_at)}</span>
                                            ) : (
                                                <button type="button" className="text-sm font-medium text-emerald-700 hover:underline disabled:opacity-50"
                                                    disabled={reviewForm.processing}
                                                    onClick={() => {
                                                        if (window.confirm(`Mark English Review complete for ${l.name}?`)) {
                                                            reviewForm.post(`/portal/english/learners/${l.id}/review-completion`, { preserveScroll: true });
                                                        }
                                                    }}>Mark review complete</button>
                                            )}
                                        </td>
                                        <td className="px-6 py-3 text-sm text-gray-500">{fmtDate(l.last_activity)}</td>
                                        <td className="px-6 py-3 text-right">
                                            <Link
                                                href={`/portal/english/leads/${l.id}`}
                                                className="text-sm font-medium text-emerald-700 hover:text-emerald-800 hover:underline"
                                            >
                                                View profile
                                            </Link>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </div>

            <Pagination links={learners?.links ?? []} />
        </div>
    );
}
