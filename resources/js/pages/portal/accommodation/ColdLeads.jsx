import { Link } from "@inertiajs/react";

const path = "/portal/accommodation/leads";

function Pagination({ page }) {
    if (page.last_page <= 1) return null;
    return <nav aria-label="Pagination" className="mt-3 flex items-center gap-4 text-sm">
        {page.prev_page_url && <Link href={page.prev_page_url}>Previous</Link>}
        <span>Page {page.current_page} of {page.last_page}</span>
        {page.next_page_url && <Link href={page.next_page_url}>Next</Link>}
    </nav>;
}

function Table({ columns, page, renderRow, empty }) {
    return <>
        <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
            <table className="w-full text-left text-sm">
                <thead className="bg-slate-50">
                    <tr>{columns.map(column => <th scope="col" key={column} className="px-4 py-3">{column}</th>)}</tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                    {page.data.map(renderRow)}
                    {!page.data.length && <tr><td colSpan={columns.length} className="px-4 py-6 text-slate-600">{empty}</td></tr>}
                </tbody>
            </table>
        </div>
        <Pagination page={page} />
    </>;
}

export default function ColdLeads({ enquiries, registrations }) {
    return <div className="mx-auto max-w-6xl space-y-8 px-4 py-6 sm:px-8">
        <div className="flex flex-wrap items-center justify-between gap-3">
            <h1 className="text-2xl font-bold">Cold Leads</h1>
            <a href="/accommodation/help-me-find-a-home" className="font-semibold text-emerald-800 hover:underline">Open public enquiry form</a>
        </div>
        <section>
            <h2 className="mb-3 text-lg font-semibold">Home enquiries ({enquiries.total})</h2>
            <Table page={enquiries} columns={["Name", "Email", "Phone", "Preferred suburbs", "Weekly budget", "Status"]}
                empty="No home enquiries yet." renderRow={lead => <tr key={lead.id}>
                    <td className="px-4 py-3"><Link className="font-semibold text-emerald-800 hover:underline" href={path + "/home-enquiries/" + lead.id}>{lead.full_name}</Link></td>
                    <td className="px-4 py-3">{lead.email}</td>
                    <td className="whitespace-nowrap px-4 py-3">{lead.phone}</td>
                    <td className="px-4 py-3">{lead.suburbs.map(suburb => suburb === "Other suburb or area" ? lead.other_suburb : suburb).join(", ")}</td>
                    <td className="whitespace-nowrap px-4 py-3">{"NZ$" + Number(lead.weekly_budget).toLocaleString("en-NZ")}</td>
                    <td className="whitespace-nowrap px-4 py-3"><span className="rounded-full bg-emerald-50 px-2 py-1 font-medium text-emerald-900">Cold Lead</span></td>
                </tr>} />
        </section>
        <section>
            <h2 className="mb-3 text-lg font-semibold">Cold registrations ({registrations.total})</h2>
            <Table page={registrations} columns={["Name", "Email", "Phone"]} empty="No active cold registrations."
                renderRow={lead => <tr key={lead.id}>
                    <td className="px-4 py-3"><Link className="font-semibold text-emerald-800 hover:underline" href={"/portal/accommodation/applications/" + lead.id}>{lead.full_legal_name}</Link></td>
                    <td className="px-4 py-3">{lead.email}</td>
                    <td className="whitespace-nowrap px-4 py-3">{lead.mobile}</td>
                </tr>} />
        </section>
    </div>;
}
