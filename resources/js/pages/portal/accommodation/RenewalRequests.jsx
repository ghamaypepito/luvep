import { Head, Link, useForm } from '@inertiajs/react';
import Pagination from '@/components/ui/Pagination';

function RenewalRequest({ request }) {
    const form = useForm({});
    const search = new URLSearchParams({ search: request.email });

    return <article className="space-y-3 rounded-xl border bg-white p-4">
        <h2 className="font-bold">{request.name}</h2>
        <dl className="grid gap-2 text-sm sm:grid-cols-3">
            <div><dt className="font-semibold">Email</dt><dd className="break-all">{request.email}</dd></div>
            <div><dt className="font-semibold">Phone</dt><dd>{request.phone}</dd></div>
            <div><dt className="font-semibold">Current rental</dt><dd>{request.property}</dd></div>
        </dl>
        <div className="flex flex-wrap items-center gap-4 text-sm">
            <Link className="font-semibold text-[#1F5A8B] underline" href={`/portal/accommodation/tenants?${search}`}>Find tenant by email</Link>
            <button type="button" disabled={form.processing} className="rounded-lg border px-3 py-2 font-semibold"
                onClick={() => form.post(`/portal/accommodation/renewals/requests/${request.id}/review`, { preserveScroll: true })}>Mark reviewed</button>
        </div>
    </article>;
}

export default function RenewalRequests({ requests }) {
    return <main className="mx-auto max-w-5xl space-y-4 p-4">
        <Head title="Public renewal requests" />
        <Link href="/portal/accommodation/renewals" className="text-sm font-semibold text-[#1F5A8B] underline">Tenant Renewal Pipeline</Link>
        <h1 className="text-2xl font-bold">Public renewal requests</h1>
        <p className="text-sm text-gray-600">Verify the requester against the tenancy, then send the renewal form from the existing tenant’s renewal record.</p>
        {requests.data.map((request) => <RenewalRequest key={request.id} request={request} />)}
        {requests.data.length === 0 && <p className="rounded-xl border bg-white p-4 text-sm">No requests awaiting review.</p>}
        <Pagination links={requests.links} />
    </main>;
}
