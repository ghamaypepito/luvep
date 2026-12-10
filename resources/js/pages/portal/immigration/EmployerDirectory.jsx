import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import { Archive, ArrowDown, ArrowLeftRight, ArrowUp, ArrowUpDown, Copy, ExternalLink, FileText, KeyRound, Paperclip, Pencil, TrendingUp } from "lucide-react";
import RowMenu from "../../../components/immigration/RowMenu";
import { toast } from "sonner";
import { EmployerDocuments, EmployerDocumentUpload, EmployerPagination, employerWorkspace } from "../../../components/immigration/EmployerDocuments";
import { EmployerForm } from "./EmployerJobChecks";

const panel = "rounded-xl border border-gray-200 bg-white p-5";
const link = "font-semibold text-teal-800 hover:underline";
const date = new Intl.DateTimeFormat("en-NZ", { dateStyle: "medium", timeStyle: "short", timeZone: "Pacific/Auckland" });

const primary = "rounded-lg bg-teal-800 px-4 py-2 text-sm font-semibold text-white disabled:opacity-60";
const tab = "rounded-lg px-3 py-1.5 font-medium text-gray-600 aria-pressed:bg-teal-50 aria-pressed:text-teal-900";
const dot = "h-2 w-2 shrink-0 rounded-full ";
const priorityDots = {
    urgent: dot + "bg-rose-500", high: dot + "bg-orange-500", medium: dot + "bg-yellow-400",
    low: dot + "bg-emerald-500", done: dot + "bg-teal-700", none: dot + "bg-gray-300",
};
const stageColors = [
    "bg-gray-400", "bg-sky-500", "bg-violet-500", "bg-teal-500", "bg-lime-500", "bg-cyan-500",
    "bg-indigo-500", "bg-amber-500", "bg-emerald-500", "bg-rose-500", "bg-stone-500",
].map(color => "mt-1 w-4 rounded-t-sm " + color);


function PortalAccess({ employer }) {
    const [saving, setSaving] = useState(false);
    if (employer.portal_account_exists) return <span className="text-gray-600">Portal account created</span>;
    if (employer.portal_requested_at) return <span className="text-gray-600">Portal access requested</span>;
    if (!employer.contact_email) return <span className="text-gray-600">Add an email for portal access</span>;
    return <button type="button" className={link} disabled={saving} onClick={() => {
        setSaving(true);
        router.post(`${employerWorkspace}/${employer.id}/request-access`, {}, {
            preserveScroll: true,
            onError: errors => toast.error(errors.error || "Could not request employer portal access."),
            onFinish: () => setSaving(false),
        });
    }}>Request portal access</button>;
}


function DirectorySummary({ counts, stages, priorities, stage, priority, onFilter }) {
    const buckets = Object.entries(counts.stages);
    const peak = Math.max(1, ...buckets.map(([, count]) => count));
    return <div className="grid gap-4 xl:grid-cols-[minmax(0,3fr)_minmax(280px,1fr)]">
        <section className={panel} aria-label="Employer stage distribution">
            <div className="flex items-center gap-3">
                <TrendingUp size={20} className="text-emerald-600" />
                <div>
                    <h2 className="font-bold text-gray-900">Employer stage distribution</h2>
                    <p className="text-xs text-gray-600">{counts.total} active employers</p>
                </div>
            </div>
            <div className="mt-4 overflow-x-auto pb-2">
                <div className="flex min-w-[650px] gap-1">
                    {buckets.map(([key, count], index) => <button key={key} type="button"
                        disabled={key === "unstaged"} aria-pressed={stage === key}
                        className="grid flex-1 grid-rows-[80px_auto] items-end gap-2 rounded-lg px-0.5 pb-1 text-center hover:bg-teal-50 focus-visible:outline-teal-700 aria-pressed:bg-teal-50"
                        onClick={() => onFilter({ stage: stage === key ? null : key })}>
                        <span className="flex h-full flex-col items-center justify-end text-xs font-semibold tabular-nums text-gray-700">
                            {count}
                            <span className={stageColors[index % stageColors.length]} style={{ height: Math.max(3, count / peak * 60) }} />
                        </span>
                        <span className="self-start break-words text-[10px] leading-tight text-gray-700">{stages[key] ?? "Unstaged"}</span>
                    </button>)}
                </div>
            </div>
        </section>
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-2" aria-label="Employer priorities">
            {Object.entries({ ...priorities, none: "No Priority" }).map(([key, label]) => {
                const count = counts.priorities[key];
                const percent = counts.total ? Math.round(count / counts.total * 100) : 0;
                return <button key={key} type="button" aria-pressed={priority === key}
                    className="rounded-xl border border-gray-200 bg-white px-3 py-2 text-left hover:border-teal-500 aria-pressed:border-teal-500 aria-pressed:bg-teal-50"
                    onClick={() => onFilter({ priority: priority === key ? null : key })}>
                    <span className="flex items-center justify-between gap-1 text-xs font-semibold text-gray-600">
                        {label}<span className={priorityDots[key]} aria-hidden="true" />
                    </span>
                    <span className="flex items-baseline justify-between gap-1">
                        <strong className="text-xl tabular-nums text-gray-900">{count}</strong>
                        <span className="text-xs text-gray-500">{percent}%</span>
                    </span>
                </button>;
            })}
        </div>
    </div>;
}

function ReferralDialog({ employer, staff, onClose }) {
    const dialog = useRef(null);
    const form = useForm({ referred_to: employer.referred_to ?? "", expected_referred_to: employer.referred_to });
    useEffect(() => { dialog.current.showModal(); }, []);
    return <dialog ref={dialog} aria-labelledby="employer-referral-title" onCancel={onClose}
        className="m-auto w-[min(90vw,420px)] rounded-xl p-5 shadow-xl backdrop:bg-gray-900/35">
        <form className="space-y-4" onSubmit={event => {
            event.preventDefault();
            form.patch(employerWorkspace + "/" + employer.id + "/referral", { preserveScroll: true, onSuccess: onClose });
        }}>
            <h2 id="employer-referral-title" className="font-semibold">Refer {employer.legal_name}</h2>
            <label className="block text-sm">Immigration staff
                <select className="mt-1 block w-full rounded-lg border border-gray-200 p-2"
                    value={form.data.referred_to} onChange={event => form.setData("referred_to", event.target.value)}>
                    <option value="">Unassigned</option>
                    {staff.map(person => <option key={person.id} value={person.id}>{person.name}</option>)}
                </select>
            </label>
            {form.errors.referred_to && <p role="alert" className="text-sm text-red-700">{form.errors.referred_to}</p>}
            <div className="flex justify-end gap-3">
                <button type="button" disabled={form.processing} onClick={onClose}>Cancel</button>
                <button className={primary} disabled={form.processing}>Save referral</button>
            </div>
        </form>
    </dialog>;
}

function Directory({ employers, search, canManage, employerStages, employerStageOptions, priorities,
    directoryCounts, directoryView, stageFilter, priorityFilter, referralStaff, sortColumn, sortDirection }) {
    const [query, setQuery] = useState(search);
    const [referring, setReferring] = useState(null);
    const archived = directoryView === "archived";
    const filter = changes => router.get(employerWorkspace, {
        search: query.trim() || null, stage: stageFilter, priority: priorityFilter, view: archived ? "archived" : null,
        sort: sortColumn, direction: sortDirection,
        ...changes,
    }, { preserveState: true, preserveScroll: true });

    const sortHeader = (column, label) => {
        const active = sortColumn === column;
        const direction = active && sortDirection === "asc" ? "desc" : "asc";
        const Icon = active ? (sortDirection === "asc" ? ArrowUp : ArrowDown) : ArrowUpDown;
        return <th scope="col" className="px-4 py-3"
            aria-sort={active ? (sortDirection === "asc" ? "ascending" : "descending") : undefined}>
            <button type="button" className="inline-flex items-center gap-1 rounded hover:text-teal-800 focus-visible:outline-teal-700"
                onClick={() => filter({ sort: column, direction })}>
                {label}<Icon size={13} aria-hidden="true" className={active ? "text-teal-800" : "text-gray-400"} />
            </button>
        </th>;
    };

    const itemsFor = employer => {
        const profile = employerWorkspace + "/" + employer.id;
        const tracking = new URL("/portal/employer/track/" + employer.id, window.location.origin).href;
        const portalStatus = employer.portal_account_exists ? "Portal access" : employer.portal_requested_at
            ? "Portal access requested" : employer.contact_email ? "Request portal access" : "Add employer email for portal access";
        return [
            { key: "copy", label: "Copy tracking link", icon: Copy, onClick: async () => {
                try {
                    await navigator.clipboard.writeText(tracking);
                    toast.success("Employer tracking link copied");
                } catch {
                    toast.error("Could not copy the tracking link.");
                }
            } },
            { key: "docs", label: "Open documents", icon: FileText, href: profile + "?view=documents" },
            { key: "history", label: "File history (" + employer.file_count + ")", icon: Paperclip, href: profile + "?view=files" },
            { key: "open", label: "Open employer", icon: ExternalLink, href: profile },
            !archived && canManage && { key: "refer", label: employer.referred_to ? "Hand off employer" : "Claim / assign",
                icon: ArrowLeftRight, onClick: () => setReferring(employer) },
            !archived && { key: "portal", label: portalStatus, icon: KeyRound,
                disabled: employer.portal_account_exists || employer.portal_requested_at || !employer.contact_email,
                onClick: () => router.post(profile + "/request-access", {}, {
                    preserveScroll: true,
                    onSuccess: () => toast.success("Employer portal access requested."),
                    onError: errors => toast.error(errors.error || "Could not request employer portal access."),
                }) },
            canManage && { key: "edit", label: "Edit employer", icon: Pencil, href: profile + "?view=edit#edit-employer" },
            canManage && { key: "archive", label: archived ? "Restore employer" : "Archive employer", icon: Archive,
                danger: !archived, onClick: () => {
                    if (!archived && !window.confirm("Archive " + employer.legal_name + "?")) return;
                    router.patch(profile + "/archive", { archived: !archived }, {
                        preserveScroll: true, onError: () => toast.error("Could not update the employer archive."),
                    });
                } },
        ].filter(Boolean);
    };

    return <>
        {!archived && <DirectorySummary counts={directoryCounts} stages={employerStages} priorities={priorities}
            stage={stageFilter} priority={priorityFilter} onFilter={filter} />}
        <div className="flex flex-wrap items-end justify-between gap-3">
            <form className="flex flex-wrap items-end gap-2" onSubmit={event => { event.preventDefault(); filter({}); }}>
                <label className="space-y-1 text-sm font-medium">
                    <span className="block">Search employer name or identifier</span>
                    <input type="search" className="rounded-lg border border-gray-200 px-3 py-2" value={query} onChange={event => setQuery(event.target.value)} />
                </label>
                <button className={primary}>Search</button>
            </form>
            <Link href={employerWorkspace + "/job-checks"} className={link}>Job Check pipeline</Link>
        </div>
        {canManage && !archived && <details className={panel}>
            <summary className="cursor-pointer font-semibold">Add employer</summary>
            <EmployerForm stages={employerStageOptions} priorities={priorities} />
        </details>}
        <section className="rounded-xl border border-gray-200 bg-white" aria-label="Employer directory">
            <div className="flex flex-wrap items-center gap-3 border-b border-gray-100 p-3 text-sm">
                <button type="button" aria-pressed={!archived} className={tab}
                    onClick={() => filter({ view: null, stage: null, priority: null })}>Active employers</button>
                <button type="button" aria-pressed={archived} className={tab}
                    onClick={() => filter({ view: "archived", stage: null, priority: null })}>Archived employers</button>
                {(stageFilter || priorityFilter) && <button type="button" className={link}
                    onClick={() => filter({ stage: null, priority: null })}>Clear stage and priority filters</button>}
                <span className="ml-auto text-gray-600">{employers.total} employers</span>
            </div>
            {employers.data.length === 0 ? <p className="p-5 text-sm text-gray-600">No matching employers.</p> :
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[680px] text-left text-sm">
                        <thead className="border-b border-gray-100 bg-gray-50 text-xs text-gray-600"><tr>
                            {sortHeader("employer", "Employer")}
                            {sortHeader("stage", "Stage")}
                            <th scope="col" className="px-4 py-3">Refer</th>
                            {sortHeader("updated", "Updated")}
                            <th scope="col" className="px-4 py-3">Actions</th>
                        </tr></thead>
                        <tbody className="divide-y divide-gray-100">
                            {employers.data.map(employer => <tr key={employer.id} className="hover:bg-gray-50/50">
                                <td className="p-4">
                                    <Link href={employerWorkspace + "/" + employer.id} className={link}>{employer.legal_name}</Link>
                                    <p className="text-xs text-gray-600">{employer.employer_identifier}</p>
                                    {employer.priority && <span className="mt-1 inline-flex items-center gap-1 text-xs text-gray-600">
                                        <span className={priorityDots[employer.priority]} aria-hidden="true" />{priorities[employer.priority]}
                                    </span>}
                                </td>
                                <td className="p-4">{employerStages[employer.stage] ?? "Not set"}</td>
                                <td className="p-4">{employer.referrer?.name ?? "Unassigned"}</td>
                                <td className="p-4">
                                    {employer.updated_at ? date.format(new Date(employer.updated_at)) : "—"}
                                    {employer.updater && <p className="text-xs text-gray-600">by {employer.updater.name}</p>}
                                    {employer.update_summary && <p className="text-xs text-gray-600">{employer.update_summary}</p>}
                                </td>
                                <td className="p-4"><RowMenu label={"Actions for " + employer.legal_name} items={itemsFor(employer)} /></td>
                            </tr>)}
                        </tbody>
                    </table>
                </div>}
            {(employers.prev_page_url || employers.next_page_url) && <div className="px-4 pb-4"><EmployerPagination collection={employers} /></div>}
        </section>
        {referring && <ReferralDialog employer={referring} staff={referralStaff} onClose={() => setReferring(null)} />}
    </>;
}

function Profile({ employer, employerStages, employerStageOptions, jobStages, jobChecks, canManage,
    categories, documents, priorities, directoryView, fileHistory }) {
    const details = [
        ["Trading name", employer.trading_name],
        ["NZBN or INZ employer ID", employer.employer_identifier],
        ["Stage", employerStages[employer.stage]],
        ["Employer contact", employer.contact_name],
        ["Employer email", employer.contact_email],
        ["Accreditation expiry", employer.accreditation_expires_on],
        ["Approved positions", employer.approved_positions],
    ];

    const accreditation = <section className={panel}>
        <h2 className="mb-3 font-semibold">Accreditation evidence</h2>
        <EmployerDocuments documents={documents} categories={categories} />
        {canManage && <EmployerDocumentUpload action={employerWorkspace + "/" + employer.id + "/documents"}
            categories={{ accreditation: categories.accreditation }} />}
    </section>;
    if (directoryView === "documents" || fileHistory) return <>
        <Link href={employerWorkspace + "/" + employer.id} className={link}>Back to employer overview</Link>
        {fileHistory ? <section className={panel}>
            <h2 className="mb-3 font-semibold">File history</h2>
            <EmployerDocuments documents={fileHistory.data} categories={categories} showDate />
            <EmployerPagination collection={fileHistory} />
        </section> : accreditation}
    </>;

    return <>
        <Link href={employerWorkspace} className={link}>Back to employers</Link>
        <section className={panel}>
            <h2 className="font-semibold">Employer overview</h2>
            <div className="mt-2 text-sm"><PortalAccess employer={employer} /></div>
            <dl className="mt-3 grid gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                {details.map(([label, value]) => <div key={label} className="break-words">
                    <dt className="text-gray-600">{label}</dt><dd className="font-medium">{value ?? "Not recorded"}</dd>
                </div>)}
            </dl>
            {employer.business_activity && <div className="mt-4 text-sm">
                <h3 className="font-medium">Business products and services</h3>
                <p className="whitespace-pre-wrap">{employer.business_activity}</p>
            </div>}
            {employer.internal_notes && <div className="mt-4 text-sm">
                <h3 className="font-medium">Internal notes</h3>
                <p className="whitespace-pre-wrap">{employer.internal_notes}</p>
            </div>}
            {canManage && <details id="edit-employer" className="mt-4" open={directoryView === "edit" || undefined}>
                <summary className="cursor-pointer text-sm font-semibold">Edit employer</summary>
                <EmployerForm employer={employer} stages={employerStageOptions} priorities={priorities} />
            </details>}
        </section>
        {accreditation}
        <section className={panel}>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-semibold">Job Checks</h2>
                <Link href={`${employerWorkspace}/job-checks`} className={link}>Open Job Check pipeline</Link>
            </div>
            {jobChecks.data.length ? <ul className="divide-y text-sm">
                {jobChecks.data.map(job => <li key={job.id} className="flex flex-wrap justify-between gap-2 py-3">
                    <Link href={`${employerWorkspace}/job-checks/${job.id}`} className={link}>{job.role_title}</Link>
                    <span>{jobStages[job.stage]} · {job.assignee?.name ?? "Unassigned"}</span>
                </li>)}
            </ul> : <p className="text-sm text-gray-600">No Job Checks to display.</p>}
            <EmployerPagination collection={jobChecks} />
        </section>
    </>;
}

export default function EmployerDirectory(props) {
    const title = props.employer?.legal_name ?? "List of Employers";
    const { auth } = usePage().props;
    return <main className="mx-auto max-w-6xl space-y-4 px-4 py-6">
        <Head title={title} />
        <h1 className="text-2xl font-bold text-gray-900">{title}</h1>
        {!props.employer && <Link href={`${employerWorkspace}/job-checks`} className={`${link} inline-block text-sm`}>Job Checks</Link>}
        {auth?.modules?.includes("employer_portal_invitation") &&
            <Link href="/admin/portal-invitations/employers" className={`${link} inline-block text-sm`}>Employer Portal Invitations</Link>}
        {props.employer ? <Profile key={props.employer.id} {...props} /> : <Directory {...props} />}
    </main>;
}
