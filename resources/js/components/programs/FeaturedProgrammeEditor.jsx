import React, { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, X } from 'react-feather';
import Top10GreenList from '@/components/ui/Top10GreenList';

const limit = 10;

function ProgrammeName({ card }) {
    return (
        <span>
            <span className="block font-semibold">{card.title}</span>
            <span className="block text-xs text-gray-500">{card.school || 'School not listed'} · Level {card.level}</span>
        </span>
    );
}

export default function FeaturedProgrammeEditor({ catalog, portalBase }) {
    const byId = new Map(catalog.cards.map(card => [card.id, card]));
    const { data, setData, post, processing, errors, recentlySuccessful } = useForm({
        program_ids: catalog.ids.filter(id => byId.has(id)),
    });
    const [query, setQuery] = useState('');
    const [preview, setPreview] = useState(false);
    const ids = data.program_ids;
    const picked = ids.map(id => byId.get(id)).filter(Boolean);
    const search = query.trim().toLowerCase();
    const candidates = catalog.cards.filter(card =>
        !picked.some(entry => entry.qualification === card.qualification)
        && [card.title, card.school, ...card.schools.map(school => school.name)]
            .some(value => value?.toLowerCase().includes(search)),
    );
    const replace = next => setData('program_ids', next);

    function move(index, offset) {
        const next = [...ids];
        [next[index], next[index + offset]] = [next[index + offset], next[index]];
        replace(next);
    }

    return (
        <section aria-label="Best 10 editor" className="rounded-xl border border-gray-200 bg-white p-5 sm:p-6">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-lg font-bold text-gray-900">Best 10 programmes</h2>
                <span className="text-sm font-medium text-gray-600">{picked.length} of {limit} selected</span>
            </div>
            <p className="mt-1 text-sm text-gray-600">Choose and order published programmes for Education Journey. The public list updates when you publish.</p>
            {!catalog.published && catalog.ids.length < limit && (
                <p className="mt-3 rounded-lg bg-amber-50 px-4 py-2 text-sm text-amber-900">
                    Only {catalog.ids.length} of the requested starting programmes are currently published in this catalogue.
                </p>
            )}
            <div className="mt-5 grid gap-6 lg:grid-cols-2">
                <div>
                    <label htmlFor="featured-programme-search" className="mb-2 block text-sm font-semibold">Find a programme</label>
                    <input
                        id="featured-programme-search"
                        value={query}
                        onChange={event => setQuery(event.target.value)}
                        placeholder="Search programme or school"
                        className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"
                    />
                    <ul className="mt-2 max-h-80 divide-y divide-gray-200 overflow-y-auto rounded-lg border border-gray-200">
                        {candidates.map(card => (
                            <li key={card.id}>
                                <button
                                    type="button"
                                    disabled={ids.length >= limit || processing}
                                    onClick={() => replace([...ids, card.id])}
                                    className="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-gray-50 disabled:opacity-50"
                                >
                                    <ProgrammeName card={card} />
                                    <span className="shrink-0 text-xs font-semibold text-emerald-800">Add</span>
                                </button>
                            </li>
                        ))}
                        {!candidates.length && <li className="p-3 text-sm text-gray-500">No matching programmes.</li>}
                    </ul>
                </div>
                <div>
                    <h3 className="mb-2 text-sm font-semibold">Display order</h3>
                    <ol className="divide-y divide-gray-200 rounded-lg border border-gray-200">
                        {picked.map((card, index) => (
                            <li key={card.id} className="flex items-center gap-3 px-3 py-2 text-sm">
                                <span className="w-5 shrink-0 text-center font-semibold text-gray-500">{index + 1}</span>
                                <div className="min-w-0 flex-1"><ProgrammeName card={card} /></div>
                                <div className="flex shrink-0">
                                    <button type="button" className="p-2 disabled:opacity-30" disabled={index === 0 || processing} onClick={() => move(index, -1)} aria-label={`Move ${card.title} up`}><ArrowUp size={15} /></button>
                                    <button type="button" className="p-2 disabled:opacity-30" disabled={index === ids.length - 1 || processing} onClick={() => move(index, 1)} aria-label={`Move ${card.title} down`}><ArrowDown size={15} /></button>
                                    <button type="button" className="p-2" disabled={processing} onClick={() => replace(ids.filter(id => id !== card.id))} aria-label={`Remove ${card.title}`}><X size={15} /></button>
                                </div>
                            </li>
                        ))}
                        {!picked.length && <li className="p-3 text-sm text-gray-500">Choose programmes to start the lineup.</li>}
                    </ol>
                </div>
            </div>
            <div className="mt-5 flex flex-wrap items-center gap-3">
                <button type="button" disabled={!picked.length} aria-expanded={preview} onClick={() => setPreview(!preview)} className="rounded-lg border px-4 py-2 text-sm font-semibold disabled:opacity-50">
                    {preview ? 'Hide preview' : 'Preview lineup'}
                </button>
                <button type="button" disabled={picked.length !== limit || processing} onClick={() => post(`${portalBase}/programs/best-10`, { preserveScroll: true })} className="rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">
                    {processing ? 'Publishing…' : 'Publish Best 10'}
                </button>
                {recentlySuccessful && <p role="status" className="text-sm text-emerald-800">Lineup published.</p>}
                {Object.values(errors).length > 0 && <p role="alert" className="text-sm text-red-700">{Object.values(errors)[0]}</p>}
            </div>
            {preview && picked.length > 0 && (
                <div className="mt-6 overflow-hidden rounded-lg border border-gray-200">
                    <Top10GreenList key={ids.join(',')} featuredPrograms={picked} preview />
                </div>
            )}
        </section>
    );
}
