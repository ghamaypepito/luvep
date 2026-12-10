import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { dateLabel } from './Insights';

const categories = [
    ['move_ins', 'Move-Ins'],
    ['move_outs', 'Move-Outs'],
    ['renewals', 'Tenant Renewals'],
];

export default function WeeklyTenancyActivity({ activity, preset }) {
    const [selected, setSelected] = useState(null);
    const title = categories.find(([key]) => key === selected)?.[1];
    const rows = activity?.[selected] ?? [];

    if (!activity) return <p role="alert" className="ai-error">Tenancy activity could not be loaded. Refresh to try again.</p>;

    return <>
        <div className="ai-tenancy-cards" aria-label="Weekly tenancy activity">
            {categories.map(([key, label]) => (
                <button key={key} type="button" aria-expanded={selected === key}
                    aria-controls={selected === key ? 'weekly-tenancy-details' : undefined}
                    onClick={() => setSelected(selected === key ? null : key)}>
                    <span>
                        <span className="ai-metric-label block">{label}</span>
                        <span className="ai-metric-value block">{activity[key].length}</span>
                    </span>
                    <ChevronRight aria-hidden="true" size={20} />
                </button>
            ))}
        </div>
        {title && <section id="weekly-tenancy-details" className="ai-panel" aria-labelledby="weekly-tenancy-heading">
            <h2 id="weekly-tenancy-heading">{title} · {preset === 'last_week' ? 'Last week' : 'This week'}</h2>
            {rows.length ? <div className="overflow-x-auto">
                <table className="mt-3 w-full text-left text-sm">
                    <thead><tr className="border-b border-gray-200">
                        {['Tenant', 'Property', 'Date', 'Status', 'Actions'].map(label =>
                            <th key={label} scope="col" className="p-3">{label}</th>)}
                    </tr></thead>
                    <tbody>{rows.map(row => <tr key={row.id} className="border-b border-gray-100">
                        <td className="p-3 font-semibold">{row.tenant || '—'}</td>
                        <td className="p-3">{row.property || '—'}</td>
                        <td className="whitespace-nowrap p-3"><time dateTime={row.date}>{dateLabel(row.date, { year: 'numeric' })}</time></td>
                        <td className="p-3">{row.status}</td>
                        <td className="whitespace-nowrap p-3">
                            {row.tenant_url ? <Link className="font-semibold underline" href={row.tenant_url}>View tenant</Link> : 'Record unavailable'}
                        </td>
                    </tr>)}</tbody>
                </table>
            </div> : <p className="ai-empty">No completed records for this period.</p>}
        </section>}
    </>;
}
