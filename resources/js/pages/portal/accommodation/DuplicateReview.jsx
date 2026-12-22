import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';

const path = '/portal/accommodation/duplicate-review';

function Record({ record, group = [] }) {
    return <div className="min-w-0 rounded-lg border bg-gray-50 p-3 text-sm">
        <Link href={record.url} className="font-semibold text-[#1F5A8B] underline">{record.name}</Link>
        <p>{record.label}</p>
        <p className="break-all">{record.email || 'No email'} · {record.phone || 'No phone'}</p>
        {group.length > 1 && <p className="mt-2">Shared profile with {group.filter(({ key }) => key !== record.key).map(({ name, label }) => `${name} (${label})`).join(', ')}</p>}
    </div>;
}

function Candidate({ candidate, search }) {
    const { first, second, reasons, firstGroup, secondGroup } = candidate;
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const review = (decision) => router.post(path, { first: first.key, second: second.key, decision, search: search || undefined, ...(decision === 'merged' ? { confirm: true } : {}) }, {
        preserveScroll: true,
        onStart: () => { setBusy(true); setError(''); },
        onError: (errors) => setError(errors.decision || 'The review could not be saved.'),
        onFinish: () => setBusy(false),
    });

    return <article className="space-y-3 rounded-xl border bg-white p-4">
        <h3 className="font-semibold">{reasons.join(' · ')}</h3>
        <div className="grid gap-3 sm:grid-cols-2"><Record record={first} group={firstGroup} /><Record record={second} group={secondGroup} /></div>
        {confirming ? <div className="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm">
            <p>Confirm that both records and any linked profiles belong to the same person. Applications, tenancy periods, agreements, and payments stay with their original records.</p>
            <button type="button" disabled={busy} className="mr-3 rounded bg-[#1F5A8B] px-3 py-2 font-semibold text-white"
                onClick={() => review('merged')}>Confirm merge</button>
            <button type="button" disabled={busy} onClick={() => setConfirming(false)}>Cancel</button>
        </div> : <div className="flex flex-wrap gap-2 text-sm">
            <button type="button" disabled={busy} className="rounded bg-[#1F5A8B] px-3 py-2 font-semibold text-white" onClick={() => setConfirming(true)}>Approve merge</button>
            <button type="button" disabled={busy} className="rounded border px-3 py-2 font-semibold" onClick={() => review('dismissed')}>Dismiss match</button>
        </div>}
        {error && <p role="alert" className="text-sm text-red-700">{error}</p>}
    </article>;
}

export default function DuplicateReview({ candidates, groups, recentReviews, search }) {
    const [query, setQuery] = useState(search);
    return <main className="mx-auto max-w-5xl space-y-5 p-4">
        <Head title="Review possible duplicates" />
        <Link href="/portal/accommodation/onboarding?stage=registration" className="text-sm font-semibold text-[#1F5A8B] underline">Registration / Leads</Link>
        <h1 className="text-2xl font-bold">Review possible duplicates</h1>
        <p className="text-sm text-gray-600">Check that each pair belongs to the same person before approving a merge. A matching name, email, or phone may belong to different people.</p>
        <form className="flex flex-wrap gap-2" onSubmit={(event) => {
            event.preventDefault();
            router.get(path, query.trim() ? { search: query.trim() } : {});
        }}>
            <input type="search" aria-label="Search duplicate matches" placeholder="Search name, email or phone" maxLength={150}
                value={query} onChange={(event) => setQuery(event.target.value)} className="min-w-56 rounded-lg border px-3 py-2 text-sm" />
            <button type="submit" className="rounded-lg border bg-white px-4 py-2 text-sm font-semibold">Search</button>
        </form>
        <section className="space-y-3" aria-label="Possible matches">
            {candidates.data.map((candidate) => <Candidate key={candidate.first.key + '/' + candidate.second.key} candidate={candidate} search={search} />)}
            {!candidates.data.length && <p className="rounded-xl border bg-white p-4 text-sm">No possible matches on this page.</p>}
            <nav aria-label="Duplicate review pages" className="flex gap-4 text-sm font-semibold text-[#1F5A8B] underline">
                {candidates.prev_page_url && <Link href={candidates.prev_page_url}>Previous</Link>}
                {candidates.next_page_url && <Link href={candidates.next_page_url}>Next</Link>}
            </nav>
        </section>
        {groups.length > 0 && <section className="space-y-3">
            <h2 className="text-lg font-semibold">Merged profiles</h2>
            {groups.map((group) => <article key={group[0].key} className="grid gap-3 rounded-xl border bg-white p-4 sm:grid-cols-2">
                {group.map((record) => <Record key={record.key} record={record} />)}
            </article>)}
        </section>}
        {recentReviews.length > 0 && <section className="space-y-2">
            <h2 className="text-lg font-semibold">Recent reviews</h2>
            <ul className="space-y-2 text-sm">{recentReviews.map((review) => <li key={review.id}>
                <strong>{review.decision === 'merged' ? 'Merged' : 'Dismissed'}</strong> · {review.first?.name || 'Unavailable record'} / {review.second?.name || 'Unavailable record'} · {review.reviewer} · {review.reviewedAt}
            </li>)}</ul>
        </section>}
    </main>;
}
