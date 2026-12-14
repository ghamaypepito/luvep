import { Fragment, useId, useState } from 'react';
const clock = value => {
    const match = /^(\d{2}):(\d{2})/.exec(value || '');
    if (!match) return '—';
    const hour = Number(match[1]);
    return `${hour % 12 || 12}:${match[2]} ${hour >= 12 ? 'PM' : 'AM'}`;
};
const hours = (value, signed = false) => value == null ? '—' : `${signed && value >= 0 ? '+' : ''}${Number(value).toFixed(2)}`;
export default function RecentDays({ entries = [], today, renderDetails }) {
    const [expanded, setExpanded] = useState(null);
    const id = useId();
    const past = entries.filter(entry => entry.work_date < today).sort((a, b) => b.work_date.localeCompare(a.work_date));
    const months = new Map();
    for (const entry of past) {
        const month = entry.work_date.slice(0, 7);
        if (!months.has(month)) months.set(month, []);
        months.get(month).push(entry);
    }
    const toggle = entry => setExpanded(current => current === entry.id ? null : entry.id);
    return <section className="hr-panel" aria-labelledby={`${id}-title`}>
        <div className="hr-section-bar"><h2 id={`${id}-title`}>Recent days</h2><p>Open a day to view its saved details (read-only).</p></div>
        {past.length === 0 && <p>No past days yet.</p>}
        {[...months].map(([month, days]) => {
            const label = new Intl.DateTimeFormat('en', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${month}-01T00:00:00Z`));
            return <section className="mt-6" key={month} aria-labelledby={`${id}-month-${month}`}>
            <h3 className="mb-3" id={`${id}-month-${month}`}>{label}</h3>
            <div className="hr-table-wrap"><table>
            <caption className="sr-only">Daily time records for {label}. Net and variance are in hours.</caption>
            <thead><tr>{['Date', 'Day', 'In', 'Out', 'Net', 'Var', 'Attendance', 'Tasks', 'Open'].map(label => <th scope="col" key={label}>{label}</th>)}</tr></thead>
            <tbody>{days.map(entry => <Fragment key={entry.id}>
                <tr onClick={() => toggle(entry)} className="cursor-pointer">
                    <th scope="row"><button type="button" className="hr-button-secondary" aria-expanded={expanded === entry.id} aria-controls={`${id}-day-${entry.id}`} onClick={event => { event.stopPropagation(); toggle(entry); }} aria-label={`View record for ${entry.work_date}`}>{entry.work_date}</button></th>
                    <td>{entry.day}</td><td>{clock(entry.time_in)}</td><td>{clock(entry.time_out)}</td><td>{hours(entry.net_hrs)}</td>
                    <td>{hours(entry.variance, true)}</td><td>{entry.attendance || '—'}</td><td>{entry.tasks_count}</td><td>{entry.open_count}</td>
                </tr>
                {expanded === entry.id && <tr id={`${id}-day-${entry.id}`}><td colSpan={9}><p className="hr-notice">Saved record for {entry.work_date} · read-only</p>{renderDetails?.(entry)}</td></tr>}
            </Fragment>)}</tbody>
        </table></div>
        </section>;
        })}
    </section>;
}
