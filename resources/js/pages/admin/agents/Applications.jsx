import { useState } from "react";
import { Head, Link, router } from "@inertiajs/react";
import Pagination from "../../../components/ui/Pagination";
import RowMenu from "../../../components/immigration/RowMenu";
import { confirmDialog } from "../../../components/ui/ConfirmDialog";
import { affiliateAccountActionLabels, confirmAffiliateAccountAction } from "../../../components/affiliate/AccountActions";

const applicationsPath = "/admin/agents/applications";

export default function Applications({ applications, search = "", archived = false }) {
    const [query, setQuery] = useState(search);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const filters = (includeArchived, term) => ({ ...(includeArchived ? { archived: 1 } : {}), ...(term ? { search: term } : {}) });
    const act = async (row, action) => {
        if (busy) return;
        const deleting = action === "delete-application";
        const archiving = action === "archive-application";
        const confirmed = deleting
            ? await confirmDialog({ title: "Delete application", message: `Permanently delete the application for ${row.name}?`, confirmText: "Delete application", tone: "danger" })
            : archiving
            ? await confirmDialog({ title: "Archive application", message: "Move this application to Archived and close it to further edits and review. Its details will remain available to administrators.", confirmText: "Archive application" })
            : await confirmAffiliateAccountAction(action, row.account_state);
        if (!confirmed) return;
        setBusy(true);
        setError("");
        router.visit(deleting ? row.delete_url : archiving ? row.archive_url : row.lifecycle_url, {
            method: deleting ? "delete" : "post",
            data: deleting || archiving ? {} : { action, expected: row.account_state },
            preserveScroll: true,
            preserveState: true,
            onError: errors => setError(errors.application || errors.user || "Refresh the list and try again."),
            onFinish: () => setBusy(false),
        });
    };

    return <div className="space-y-6">
        <Head title="Affiliate applications" />
        <header className="flex flex-wrap items-end justify-between gap-4">
            <div><h1 className="text-3xl font-semibold">Affiliate applications</h1>
                <p className="mt-2 text-sm text-[#53655a]">Find new registrations here. Verify and submit the application before review. Approved applicants appear in Affiliate Overview.</p></div>
            <div className="flex flex-wrap gap-2">
                <a href="/affiliate/apply" target="_blank" rel="noreferrer" className="affiliate-button">Open application form</a>
                <Link href="/admin/agents/applications/register" className="affiliate-button affiliate-button-primary">Register partner</Link>
            </div>
        </header>
        <nav aria-label="Application status" className="flex flex-wrap gap-2">
            <Link className={`affiliate-button ${!archived ? "affiliate-button-primary" : ""}`} aria-current={!archived ? "page" : undefined}
                href={applicationsPath} data={filters(false, search)}>Applications</Link>
            <Link className={`affiliate-button ${archived ? "affiliate-button-primary" : ""}`} aria-current={archived ? "page" : undefined}
                href={applicationsPath} data={filters(true, search)}>Archived</Link>
        </nav>
        <form className="flex flex-wrap items-center gap-2" onSubmit={event => {
            event.preventDefault();
            router.get(applicationsPath, filters(archived, query.trim()));
        }}>
            <input aria-label="Applicant name or email" placeholder="Search by name or email" className="rounded-lg border px-3 py-2 text-sm"
                value={query} maxLength={255} onChange={event => setQuery(event.target.value)} />
            <button className="affiliate-button" type="submit">Search</button>
            {search && <Link className="affiliate-button" href={applicationsPath} data={filters(archived, "")}>Clear search</Link>}
        </form>
        {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
        <div className="overflow-x-auto rounded-2xl border border-[#e1e7dc] bg-white">
            <table className="w-full text-left text-sm">
                <thead className="bg-[#f4f7f1] text-xs text-[#53655a]"><tr>{["Applicant", "Type", "Country or location", "Status", "Submitted", "Actions"].map(label =>
                    <th key={label} scope="col" className="px-5 py-3">{label}</th>)}</tr></thead>
                <tbody>{applications.data.map(row => <tr className="border-t border-[#e5ebe1]" key={row.id}>
                    <td className="px-5 py-4"><Link className="font-semibold text-[#285d46] underline" href={row.detail_url}>{row.name}</Link><small className="mt-1 block">{row.email}</small></td>
                    <td className="px-5 py-4 capitalize">{row.applicant_type}</td>
                    <td className="px-5 py-4">{row.location}</td><td className="px-5 py-4">{row.status}</td>
                    <td className="px-5 py-4">{row.submitted_at ? new Date(row.submitted_at).toLocaleDateString("en-NZ") : "Not submitted"}</td>
                    <td className="px-5 py-4"><RowMenu label={`Actions for ${row.name}`} items={[
                        { key: "view", label: "View application", href: row.detail_url },
                        ...(row.account_actions || []).map(action => ({
                            key: action, label: affiliateAccountActionLabels[action], danger: true, disabled: busy, onClick: () => act(row, action),
                        })),
                        ...(row.archive_url ? [{ key: "archive-application", label: "Archive application", danger: true, disabled: busy, onClick: () => act(row, "archive-application") }] : []),
                        ...(row.delete_url ? [{ key: "delete-application", label: "Delete application", danger: true, disabled: busy, onClick: () => act(row, "delete-application") }] : []),
                    ]} /></td>
                </tr>)}</tbody>
            </table>
            {!applications.data.length && <p className="p-8 text-center text-sm text-[#53655a]">{search ? "No applications match this name or email." : archived ? "No archived applications." : "No affiliate applications yet."}</p>}
        </div>
        <Pagination links={applications.links} />
    </div>;
}
