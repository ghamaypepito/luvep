import { Link } from "@inertiajs/react";

function formatDate(value) {
    return new Intl.DateTimeFormat("en-NZ", { dateStyle: "long", timeZone: "UTC" }).format(new Date(value + "T00:00:00Z"));
}

export default function ColdLeadDetails({ enquiry }) {
    const fields = [
        ["Preferred suburbs", enquiry.suburbs.join(", ")],
        ["Other suburb or area", enquiry.other_suburb],
        ["Home size", enquiry.home_size],
        ["Household size", enquiry.household_size],
        ["Furnishing", enquiry.furnishing],
        ["Maximum weekly rent", "NZ$" + Number(enquiry.weekly_budget).toLocaleString("en-NZ")],
        ["Preferred move-in date", formatDate(enquiry.move_in_date)],
        ["Length of stay", enquiry.stay_duration],
        ["Additional requirements", enquiry.requirements],
        ["Source", enquiry.source],
    ];

    return <div className="mx-auto max-w-3xl px-4 py-6 sm:px-8">
        <nav aria-label="Enquiry lists" className="flex flex-wrap gap-x-5 gap-y-2 text-sm font-semibold text-emerald-800">
            <Link href="/portal/accommodation/leads" className="hover:underline">Back to Cold Leads</Link>
            <Link href="/portal/accommodation/onboarding?stage=registration" className="hover:underline">Back to Onboarding</Link>
        </nav>
        <article className="mt-4 rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
            <div className="flex flex-wrap items-center gap-3">
                <h1 className="break-words text-2xl font-bold">{enquiry.full_name}</h1>
                <span className="rounded-full bg-emerald-50 px-2.5 py-1 text-sm font-medium text-emerald-900">Cold Lead</span>
            </div>
            <div className="mt-4 flex flex-wrap gap-x-5 gap-y-2 text-sm">
                <a href={"mailto:" + enquiry.email} className="break-all text-emerald-800 underline">{enquiry.email}</a>
                <a href={"tel:" + enquiry.phone} className="text-emerald-800 underline">{enquiry.phone}</a>
                <Link href={`/portal/accommodation/communications/home-enquiry/${enquiry.id}`} className="font-semibold text-emerald-800 hover:underline">Communications</Link>
            </div>
            <dl className="mt-5 divide-y divide-slate-200 border-t border-slate-200 text-sm">
                {fields.filter(([, value]) => value != null).map(([label, value]) => <div key={label} className="grid gap-1 py-3 sm:grid-cols-[minmax(10rem,1fr)_2fr]">
                    <dt className="font-semibold">{label}</dt>
                    <dd className="whitespace-pre-wrap break-words text-slate-700">{value}</dd>
                </div>)}
            </dl>
        </article>
    </div>;
}
