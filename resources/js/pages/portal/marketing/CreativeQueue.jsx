import { useState } from 'react';
import { router } from '@inertiajs/react';
import { format, parseISO } from 'date-fns';
import { ArrowUpRight, CalendarDays, CheckCircle2, ChevronDown } from 'lucide-react';
import { creativeStatuses } from '@/components/creative/AssignedCreativeWork';

function Deadline({ date, today }) {
    if (!date) return <small>No deadline</small>;
    const overdue = date < today;
    const due = date === today ? 'Due today' : overdue ? 'Overdue' : 'Due';
    return <span className={'mk-due' + (overdue ? ' mk-overdue' : '')}>
        <CalendarDays />
        <time dateTime={date}>{due} · {format(parseISO(date), date.slice(0, 4) === today.slice(0, 4) ? 'MMM d' : 'MMM d, yyyy')}</time>
    </span>;
}

export default function CreativeQueue({ requests, today, onFeedback }) {
    const [saving, setSaving] = useState(null);
    const [error, setError] = useState('');
    const update = (request, status) => {
        if (saving || status === request.status) return;
        setSaving(request.id);
        setError('');
        router.post('/creative-requests/' + request.id + '/status', {
            status, expected_status: request.status,
        }, {
            preserveScroll: true,
            onSuccess: () => onFeedback(request.request_ref + ' · ' + creativeStatuses[status]),
            onError: errors => setError(request.request_ref + ' · ' + (errors.status || 'Unable to update status. Please try again.')),
            onFinish: () => setSaving(null),
        });
    };

    return <section className="mk-panel mk-creative" aria-labelledby="creative-title">
        <div className="mk-heading">
            <h2 id="creative-title">Creative requests <span>{requests.length} pending</span></h2>
            <a href="/creative-requests">All requests <ArrowUpRight /></a>
        </div>
        {error && <p className="mk-overdue" role="alert">{error}</p>}
        {!requests.length ? <p className="mk-clear"><CheckCircle2 />No pending creative requests.</p> :
            <ul className="mk-briefs" aria-label="Pending creative requests">
                {requests.map(request => <li key={request.id}>
                    <a className="mk-text" href={'/creative-requests/' + request.id}>
                        <strong>{request.title}</strong>
                        <small>{request.request_ref}{request.submitter && ' · From ' + request.submitter}
                            {request.assignee && ' · Assigned to ' + request.assignee}</small>
                    </a>
                    <Deadline date={request.deadline} today={today} />
                    {request.can_manage ? <div className={'mk-progress mk-' + request.status}>
                        <select aria-label={'Status for ' + request.title + ' ' + request.request_ref}
                            value={request.status} disabled={saving !== null}
                            onChange={event => update(request, event.target.value)}>
                            {Object.entries(creativeStatuses).map(([key, name]) =>
                                <option key={key} value={key}>{saving === request.id && key === request.status ? 'Saving…' : name}</option>)}
                        </select>
                        <ChevronDown />
                    </div> : <span>{creativeStatuses[request.status]}</span>}
                </li>)}
            </ul>}
    </section>;
}