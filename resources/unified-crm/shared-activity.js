import { contactTimelineEvents, conversationTimelineEvents, emailActivityId } from './timeline'

const relativeTime = new Intl.RelativeTimeFormat(undefined, { numeric: 'always', style: 'short' })
const timeUnits = [['year', 365 * 86400], ['month', 30 * 86400], ['week', 7 * 86400],
    ['day', 86400], ['hour', 3600], ['minute', 60]]

export function timeAgo(time, now) {
    const elapsed = (time - now) / 1000
    const unit = timeUnits.find(([, seconds]) => Math.abs(elapsed) >= seconds)
    return unit ? relativeTime.format(Math.trunc(elapsed / unit[1]), unit[0]) : 'Just now'
}

function activityEntry(at, label, details) {
    const time = Date.parse(at)
    if (Number.isFinite(time)) return { time, at, label, ...details }
}

function latestContact(current, at, label) {
    const entry = activityEntry(at, label)
    return entry && (!current || entry.time > current.time) ? entry : current
}

export const activityPreviewLimit = 5

export function newestActivity(entries) {
    return entries.filter(Boolean).sort((a, b) => b.time - a.time).slice(0, activityPreviewLimit)
}

function activityExcerpt(text) {
    const normalized = typeof text === 'string' ? text.replace(/\s+/g, ' ').trim() : ''
    return normalized.length > 240 ? normalized.slice(0, 239).trimEnd() + '…' : normalized
}

export function summarizeActivityEmail(email) {
    return {
        id: email.id,
        matchKey: email.matchKey,
        at: email.at,
        incoming: email.incoming,
        subject: email.subject,
        excerpt: activityExcerpt(email.excerpt ?? email.body),
        actor: email.actor,
        from: email.from,
        to: email.to,
    }
}

function emailPreview(email) {
    const party = email.incoming ? email.from : email.to
    const address = party ? (email.incoming ? 'From ' : 'To ') + party : email.contact && 'Contact ' + email.contact
    return {
        heading: email.subject,
        detail: [address, email.actor && 'Sent by ' + email.actor].filter(Boolean).join(' · '),
        text: activityExcerpt(email.excerpt ?? email.body) || 'Open Activity to read the email.',
    }
}

export function emailActivityEntry(email) {
    return activityEntry(email.at, email.incoming ? 'Email received' : 'Email sent', {
        preview: emailPreview(email), id: emailActivityId(email), email,
    })
}

function timelinePreview(event) {
    if (event.kind === 'call') {
        return {
            detail: [event.direction, event.outcome, event.duration && event.duration + ' min'].filter(Boolean).join(' · '),
            text: activityExcerpt(event.text),
        }
    }
    if ((event.kind === 'note' || event.kind === 'chat') && event.text) return { text: activityExcerpt(event.text) }
}

export function sharedContactActivity(person, threads, channels, providerEmail, leadActivity = []) {
    let contact = null
    let undatedChannel = ''
    const entries = []
    for (const { thread, index } of threads) {
        const channel = channels[thread.ch]
        for (const event of conversationTimelineEvents(thread, index, channel)) {
            const label = event.channel ? channel + ' · ' + event.title : event.title
            if (event.kind === 'chat') {
                undatedChannel ||= label
                contact = latestContact(contact, event.at, label)
            }
            entries.push(activityEntry(event.at, label, { preview: timelinePreview(event), id: event.id }))
        }
    }
    for (const email of [...(person.emails ?? []), ...(providerEmail ? [providerEmail] : [])]) {
        const entry = emailActivityEntry(email)
        if (entry) contact = latestContact(contact, entry.at, entry.label)
        entries.push(entry)
    }
    for (const event of leadActivity) {
        const changes = event.changes ?? []
        const label = event.kind === 'note' ? event.title : changes.length === 1 ? changes[0].label + ' updated'
            : changes.length > 1 ? changes.length + ' lead fields updated' : event.title
        entries.push(activityEntry(event.at, label, { id: event.id, actor: event.actor, changes }))
    }
    for (const event of contactTimelineEvents(person.timeline)) {
        if (event.kind === 'call') contact = latestContact(contact, event.at, 'Call · ' + event.outcome)
        entries.push(activityEntry(event.at, event.title, { preview: timelinePreview(event), id: event.id }))
    }
    const recent = newestActivity(entries)
    const [activity] = recent
    const loggedNotes = new Set(person.timeline?.filter(event => event.kind === 'note').map(event => event.text))
    const olderNotes = (person.notes ?? []).filter(note => !loggedNotes.has(note)).length
    const activityCount = entries.length + olderNotes
    return { lastContact: contact?.at, lastActivity: activity?.at, activity, recent, activityCount, contactActivity: contact?.label ?? undatedChannel }
}

export function activityFieldValue(value) {
    if (value == null || value === '') return 'Empty'
    if (typeof value === 'boolean') return value ? 'Yes' : 'No'
    return Array.isArray(value) ? value.join(', ') : String(value)
}

function localDate(at) {
    if (!at) return ''
    const date = new Date(at)
    const part = value => String(value).padStart(2, '0')
    return date.getFullYear() + '-' + part(date.getMonth() + 1) + '-' + part(date.getDate())
}

export function sharedActivityFields(activityFor) {
    return [
        { key: 'shared.lastContact', label: 'Last contact', type: 'date', value: (person, id) => localDate(activityFor(id).lastContact) },
        { key: 'shared.lastActivity', label: 'Last activity', type: 'date', defaultVisible: true, sortLabels: { asc: 'Oldest first', desc: 'Newest first' },
            value: (person, id) => localDate(activityFor(id).lastActivity),
            sortValue: (person, id) => activityFor(id).activity?.time,
            activity: id => activityFor(id) },
        { key: 'shared.contactActivity', label: 'Contact activity', type: 'text', value: (person, id) => activityFor(id).contactActivity },
    ]
}
