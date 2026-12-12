import React, { useMemo, useState } from 'react';

/**
 * The three presentational strips that make up a lead profile's Overview tab:
 * the five-tile stat bar under the header, the six-step progress rail, and the
 * activity timeline.
 *
 * Everything rendered here is a fact counted server-side in
 * LeadController::buildOverview(). Nothing is inferred in the browser — where a
 * figure is unknown the payload sends null and these components say so, rather
 * than showing a plausible-looking number.
 *
 * Shared by every portal that renders the profile (admin, sales, education,
 * immigration, agent, sub-agent …) so the read of "where is this lead" is
 * identical wherever staff open it.
 */

const fmtDateTime = (iso) => {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    return d.toLocaleString('en-NZ', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
};
const fmtDate = (iso) => {
    if (!iso) return '';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? '' : d.toLocaleDateString('en-NZ', { day: 'numeric', month: 'short', year: 'numeric' });
};
const fmtTime = (iso) => {
    if (!iso) return '';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? '' : d.toLocaleTimeString('en-NZ', { hour: '2-digit', minute: '2-digit' }).toLowerCase();
};

/** "6 hours" / "3 days" — how long the lead has sat where it is. */
const sinceLabel = (iso) => {
    if (!iso) return null;
    const t = new Date(iso).getTime();
    if (Number.isNaN(t)) return null;
    const hours = Math.floor((Date.now() - t) / 3600000);
    if (hours < 1) return 'less than an hour';
    if (hours < 24) return `${hours} hour${hours === 1 ? '' : 's'}`;
    const days = Math.floor(hours / 24);
    return `${days} day${days === 1 ? '' : 's'}`;
};

function Chip({ tone = 'gray', children }) {
    const tones = {
        gray: 'bg-gray-100 text-gray-600',
        amber: 'bg-amber-50 text-amber-700',
        red: 'bg-red-50 text-red-700',
        emerald: 'bg-emerald-50 text-emerald-700',
    };
    return (
        <span className={`inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold whitespace-nowrap ${tones[tone]}`}>
            {children}
        </span>
    );
}

function Tile({ label, value, chip, caption, valueTone = 'text-gray-900' }) {
    return (
        <div className="px-4 py-3 min-w-0">
            <p className="text-[9.5px] font-bold uppercase tracking-[0.12em] text-gray-400 truncate">{label}</p>
            <div className="flex items-baseline gap-1.5 mt-1 min-w-0">
                <span className={`text-[14px] font-bold truncate ${value ? valueTone : 'text-gray-300'}`}>
                    {value || 'Not set'}
                </span>
                {chip}
            </div>
            {caption && <p className="text-[10.5px] text-gray-400 mt-0.5 leading-snug line-clamp-2">{caption}</p>}
        </div>
    );
}

function StudentLastContactTile({ contact }) {
    if (!contact) {
        return <Tile label="Last contact" value="No contact recorded" valueTone="text-gray-600" />;
    }

    const { at, days, activity } = contact;
    const bands = [
        [28, 'bg-red-200 text-red-950'],
        [21, 'bg-red-50 text-red-800'],
        [14, 'bg-orange-200 text-orange-950'],
        [7, 'bg-orange-50 text-orange-800'],
        [0, 'bg-emerald-50 text-emerald-800'],
    ];
    const [, tone] = bands.find(([minimum]) => days >= minimum);
    const date = new Date(at).toLocaleDateString('en-NZ', {
        timeZone: 'Pacific/Auckland', day: 'numeric', month: 'short', year: 'numeric',
    });

    const age = days === 0 ? 'Today' : `${days} ${days === 1 ? 'day' : 'days'} ago`;

    return (
        <Tile
            label="Last contact"
            value={<time dateTime={at}>{date}</time>}
            valueTone={`rounded px-1.5 py-0.5 ${tone}`}
            caption={activity ? `${activity} · ${age}` : age}
        />
    );
}

/**
 * Profile stat bar for stage, owner, readiness, programs and last contact.
 *
 * Renders the grid only — no card of its own. It is mounted inside the profile
 * header's card so the two read as one block, which is also why the top border
 * lives here rather than as a gap between two cards.
 *
 * Keeps the stats on one row, scrolling horizontally on narrow screens.
 */
export function LeadStatStrip({ overview, showShortlistNames = false, studentAppliedOn, onEditShortlist }) {
    if (!overview) return null;
    const { stage, owner, readiness, programs, last_contact: lastContact } = overview;

    const isStudentProfile = studentAppliedOn !== undefined;
    const blockingCount = readiness?.blocking?.length || 0;
    const stageSince = sinceLabel(stage?.since);
    const shortlistedPrograms = (programs?.titles || []).filter((program) => program.title);
    const shortlistLabel = onEditShortlist ? (
        <button
            type="button"
            onClick={onEditShortlist}
            className="inline-flex items-center gap-1 text-left uppercase text-green-800 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-green-700"
        >
            Programs shortlisted <span aria-hidden="true">▾</span>
        </button>
    ) : 'Programs shortlisted';

    return (
        <div className="border-t border-gray-100 overflow-x-auto">
        <div className={`grid divide-x divide-gray-100 ${isStudentProfile ? "grid-cols-4 min-w-[580px]" : "grid-cols-5 min-w-[720px]"}`}>
            {!isStudentProfile && <Tile
                label="Stage"
                value={stage?.label}
                chip={stage?.day != null && <Chip>Day {stage.day}</Chip>}
                caption={stageSince ? `in this stage ${stageSince}` : null}
            />}
            <Tile
                label="Owner"
                value={owner?.name}
                caption={owner?.assigned_at ? `assigned ${fmtDateTime(owner.assigned_at)}` : 'not assigned yet'}
            />
            {isStudentProfile ? <Tile label="Applied On" value={studentAppliedOn} /> : <Tile
                label="Record readiness"
                value={readiness ? `${readiness.percent}%` : null}
                chip={blockingCount > 0 && <Chip tone="amber">{blockingCount} blocking</Chip>}
                caption={readiness ? `${readiness.filled} of ${readiness.total} fields filled` : null}
            />}
            {showShortlistNames ? (
                <div className="min-w-0 px-4 py-3">
                    <p className="text-[9.5px] font-bold uppercase tracking-[0.12em] text-gray-400">{shortlistLabel}</p>
                    {shortlistedPrograms.length ? (
                        <ul aria-label="Shortlisted programs" className="mt-1 space-y-1 text-xs font-semibold text-gray-900">
                            {shortlistedPrograms.map((program) => (
                                <li key={program.id} className="break-words">{program.title}</li>
                            ))}
                        </ul>
                    ) : <p className="mt-1 text-xs text-gray-500">None shortlisted yet</p>}
                </div>
            ) : (
                <Tile
                    label={shortlistLabel}
                    value={programs ? String(programs.count) : null}
                    chip={programs?.count > 0 && (
                        programs.chosen_id
                            ? <Chip tone="emerald">Chosen</Chip>
                            : <Chip tone={programs.sent ? 'gray' : 'amber'}>{programs.sent ? 'Sent' : 'Not sent'}</Chip>
                    )}
                    caption={shortlistedPrograms.map((program) => program.title).join(', ') || 'none shortlisted yet'}
                />
            )}
            {Object.hasOwn(overview, 'student_last_contact') ? (
                <StudentLastContactTile contact={overview.student_last_contact} />
            ) : (
                <Tile
                    label="Last contact"
                    value={lastContact?.label}
                    caption={lastContact
                        ? `${fmtDateTime(lastContact.at)} · ${lastContact.replied ? 'replied' : 'no reply'}`
                        : 'no messages sent yet'}
                />
            )}
        </div>
        </div>
    );
}

// Each step's rail colour. `blocked` is amber rather than red on purpose: it is
// work outstanding, not a failure — the red is saved for overdue commitments.
const STATE_BAR = {
    done: 'bg-emerald-600',
    active: 'bg-amber-500',
    blocked: 'bg-amber-500',
    todo: 'bg-gray-200',
};

/**
 * The six-step rail: created → details → documents → assessment → proposal →
 * agreement.
 *
 * Always six across. The steps are a sequence, so wrapping them onto a second
 * row breaks the thing the rail is for — on a narrow screen the row scrolls
 * sideways instead, which keeps the order readable.
 */
export function LeadProgressStrip({ overview }) {
    if (!overview?.steps?.length) return null;

    return (
        <section className="bg-white rounded-2xl border border-gray-100 shadow-sm px-5 py-4">
            <h2 className="text-[15px] font-bold text-gray-900 mb-3">
                Where this lead is
                {overview.stage?.day != null && (
                    <span className="text-[12px] font-normal text-gray-400 ml-2">Day {overview.stage.day}</span>
                )}
            </h2>

            <div className="overflow-x-auto">
                <div className="grid grid-cols-6 gap-x-4 min-w-[620px]">
                    {overview.steps.map((s) => (
                        <div key={s.key} className="min-w-0">
                            <div className={`h-[3px] rounded-full ${STATE_BAR[s.state] || STATE_BAR.todo}`} />
                            <p className={`text-[13px] font-bold mt-2 truncate ${s.state === 'todo' ? 'text-gray-400' : 'text-gray-900'}`}>
                                {s.label}
                            </p>
                            <p className="text-[11px] text-gray-400 mt-0.5 leading-snug truncate" title={s.caption}>{s.caption}</p>
                        </div>
                    ))}
                </div>
            </div>
        </section>
    );
}

// Rows arrive as { kind, title, detail, reference, actor_name, actor_role, date }
// from LeadController::buildActivity — NOT the raw ActivityLog columns. Reading
// them as `action`/`description`/`created_at` silently rendered blank rows.
const KIND_CHIP = [
    [/mail|email|message|campaign|notif/i, 'Email', 'bg-gray-100 text-gray-600'],
    [/request|blocked|missing|pending/i, 'Action needed', 'bg-amber-50 text-amber-700'],
    [/delete|revoke|fail|reject/i, 'Removed', 'bg-red-50 text-red-700'],
    [/^source\./i, 'Source', 'bg-gray-100 text-gray-600'],
    [/stage|status|convert/i, 'Stage', 'bg-gray-100 text-gray-600'],
];
const chipFor = (a) => {
    const hay = `${a.kind || ''} ${a.title || ''}`;
    for (const [re, label, cls] of KIND_CHIP) {
        if (re.test(hay)) return [label, cls];
    }
    return [null, null];
};
const dotFor = (a) => {
    const [label] = chipFor(a);
    if (label === 'Action needed') return 'bg-amber-500';
    if (label === 'Removed') return 'bg-red-500';
    return 'bg-emerald-600';
};

const RECENT_ACTIVITY_TYPES = ['All', 'Notes', 'Email', 'Calls', 'Other'];
const ACTIVITY_PAGE_SIZE = 20;

function activityType(entry) {
    if (/call/i.test(entry.kind || '')) return 'Calls';
    if (/mail/i.test(entry.kind || '')) return 'Email';
    return 'Other';
}

/** Chronological feed for the lead. The staff Overview also includes saved notes. */
export function LeadActivityTimeline({ activity = [], pending = [], notes, renderNote, children }) {
    const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || 'local';
    const [type, setType] = useState('All');
    const [search, setSearch] = useState('');
    const [limit, setLimit] = useState(ACTIVITY_PAGE_SIZE);
    const isRecent = Array.isArray(notes);
    const query = search.trim().toLowerCase();
    const entries = useMemo(() => {
        const events = activity.map((entry, index) => ({
            entry, date: entry.date, type: activityType(entry), key: entry.key || `event-${index}`,
            text: [entry.title, entry.detail, entry.reference, entry.actor_name, entry.actor_role],
        }));
        if (!notes) return events;

        return [
            ...events,
            ...notes.map(note => ({
                note, date: note.created_at, type: 'Notes', key: `note-${note.id}`,
                text: [note.body, note.author_name, note.author_role, note.kind,
                    note.pre_screened_by, note.goal_setting_by, note.goal_setting_status, ...(note.programs || [])],
            })),
        ].sort((a, b) => (Date.parse(b.date) || 0) - (Date.parse(a.date) || 0)
            || (b.note?.id ?? 0) - (a.note?.id ?? 0));
    }, [activity, notes]);
    const matches = entries.filter(row => (type === 'All' || row.type === type
        || (type === 'Calls' && (row.note?.pre_screen_mode === 'call' || row.note?.follow_up_channel === 'phone')))
        && (!query || row.text.some(value => String(value ?? '').toLowerCase().includes(query))));
    const shown = isRecent ? matches.slice(0, limit) : matches;
    const pendingRows = type === 'All' && !query && shown.length === matches.length ? pending : [];

    return (
        <section aria-label={isRecent ? 'Recent Activity' : undefined} className="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
            <div className="flex items-center justify-between gap-3 px-5 py-3.5 border-b border-gray-100 bg-gray-50/40">
                <h2 className="text-[14px] font-bold text-gray-900">
                    {isRecent ? 'Recent Activity' : 'Activity'} <span className="text-[11px] font-normal text-gray-500 ml-1">{matches.length} {isRecent ? 'entries' : matches.length === 1 ? 'event' : 'events'}</span>
                </h2>
                <span className="text-right text-[11px] text-gray-500">{isRecent && 'Newest first · '}All times {tz}</span>
            </div>
            {isRecent && <div className="space-y-3 border-b border-gray-100 px-5 py-4">
                {children}
                <div role="group" aria-label="Activity type" className="flex flex-wrap gap-1.5">
                    {RECENT_ACTIVITY_TYPES.map(label => <button key={label} type="button" aria-pressed={type === label}
                        onClick={() => { setType(label); setLimit(ACTIVITY_PAGE_SIZE); }}
                        className="rounded-full border border-gray-200 px-3 py-1 text-xs font-semibold text-gray-700 aria-pressed:border-green-200 aria-pressed:bg-green-50">
                        {label}
                    </button>)}
                </div>
                <input type="search" aria-label="Search activity" placeholder="Search activity…"
                    value={search} onChange={event => { setSearch(event.target.value); setLimit(ACTIVITY_PAGE_SIZE); }}
                    className="w-full rounded-lg border border-gray-200 px-3 py-2 text-sm" />
            </div>}

            {shown.length === 0 && pendingRows.length === 0 ? (
                <p className="px-5 py-10 text-center text-[12px] text-gray-500">
                    {type !== 'All' || query ? 'No activity matches these filters.' : 'No activity recorded for this lead yet.'}
                </p>
            ) : (
                <ul className="divide-y divide-gray-50">
                    {shown.map(({ entry: a, note, key }) => {
                        if (note) return renderNote(note);
                        const [chip, chipCls] = chipFor(a);
                        // Who / what, on one line under the title. Entries with no
                        // actor (a source record, say) fall back to their detail.
                        const sub = [
                            a.actor_name ? `${a.actor_name}${a.actor_role ? ` · ${a.actor_role}` : ''}` : null,
                            a.detail,
                            a.reference,
                        ].filter(Boolean).join(' · ');
                        return (
                            <li key={key} className="flex items-start gap-3 px-5 py-3">
                                <div className="w-[86px] shrink-0 pt-0.5">
                                    <p className="text-[11px] font-mono text-gray-500 leading-tight">{fmtDate(a.date)}</p>
                                    <p className="text-[11px] font-mono text-gray-400 leading-tight">{fmtTime(a.date)}</p>
                                </div>
                                <span className={`w-2 h-2 rounded-full shrink-0 mt-[7px] ${dotFor(a)}`} />
                                <div className="min-w-0 flex-1">
                                    <p className="text-[13px] font-semibold text-gray-900 flex items-center gap-2 flex-wrap">
                                        {a.title || a.kind}
                                        {chip && (
                                            <span className={`inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-bold uppercase tracking-wider ${chipCls}`}>
                                                {chip}
                                            </span>
                                        )}
                                    </p>
                                    {sub && <p className="text-[11.5px] text-gray-400 mt-0.5 leading-snug">{sub}</p>}
                                </div>
                            </li>
                        );
                    })}

                    {/* What has not happened yet, shown hollow so it never reads as done. */}
                    {pendingRows.map((p) => (
                        <li key={p.key} className="flex items-start gap-3 px-5 py-3">
                            <div className="w-[86px] shrink-0 pt-0.5">
                                <p className="text-[11px] font-mono text-gray-300 leading-tight">Pending</p>
                                <p className="text-[11px] font-mono text-gray-300 leading-tight">—</p>
                            </div>
                            <span className="w-2 h-2 rounded-full border border-gray-300 bg-white shrink-0 mt-[7px]" />
                            <div className="min-w-0 flex-1">
                                <p className="text-[13px] font-semibold text-gray-400">{p.label}</p>
                                <p className="text-[11.5px] text-gray-400 mt-0.5 leading-snug">{p.caption}</p>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {shown.length < matches.length && <div className="border-t border-gray-100 px-5 py-3">
                <button type="button" onClick={() => setLimit(value => value + ACTIVITY_PAGE_SIZE)}
                    className="rounded-lg border border-gray-200 px-3 py-1.5 text-xs font-semibold text-gray-700">Show older activity</button>
            </div>}
        </section>
    );
}
