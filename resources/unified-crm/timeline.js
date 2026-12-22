export function logActivity(record, kind, title, text = '') {
    record.timeline ??= []
    const id = kind === 'note' ? 'note-' + crypto.randomUUID() : undefined
    record.timeline.unshift({ id, kind, title, text, at: new Date().toISOString() })
}

export function logChatReply(thread, text) {
    thread.messages.push([text, 1, new Date().toISOString(), 'local-preview'])
}

export function contactTimelineEvents(events = [], scope) {
    const occurrences = new Map()
    return events.slice().reverse().map(event => {
        if (event.id) return event
        const time = Date.parse(event.at)
        if (!Number.isFinite(time)) return event
        const kind = event.kind === 'call' || event.kind === 'note' ? event.kind : 'activity-' + event.kind
        const key = (scope ? 'activity-' + scope + '-' + event.kind : kind) + '-' + time
        const ordinal = (occurrences.get(key) ?? 0) + 1
        occurrences.set(key, ordinal)
        return { ...event, id: key + '-' + ordinal }
    }).reverse()
}

export function conversationTimelineEvents(thread, index, channel) {
    const scope = thread.key ?? index
    const updated = Date.parse(thread.updatedAt)
    const summaryId = 'chat-' + scope + '-summary-' + updated
    const messages = contactTimelineEvents(thread.messages.map(([text, outgoing, at, source]) => ({
        kind: 'chat', channel, title: source === 'local-preview' ? 'Local test reply' : outgoing ? 'Reply sent' : 'Message received',
        text, at, index,
    })).reverse(), scope)
    const matches = messages.filter(message => Date.parse(message.at) === updated)
    if (matches.length === 1) matches[0].aliases = [summaryId]

    const summary = Number.isFinite(updated) && matches.length !== 1 ? [{
        id: summaryId, kind: 'chat', channel, title: 'Conversation update', text: thread.snippet,
        at: thread.updatedAt, index,
    }] : []

    return [...contactTimelineEvents(thread.timeline, scope), ...messages, ...summary]
}

function emailSummaryId(email) {
    const time = Date.parse(email.at)
    if (!Number.isFinite(time)) return
    const key = email.matchKey ? '-' + email.matchKey : ''
    return 'email-time-' + time + (email.incoming ? '-in' : '-out') + key
}

export function emailActivityId(email) {
    return email.id ? 'email-id-' + encodeURIComponent(email.id) : emailSummaryId(email)
}

export function findActivityTarget(events, id) {
    if (!id) return
    const exact = events.filter(event => event.id === id || event.aliases?.includes(id))
    if (exact.length === 1) return exact[0]

    const summary = /^email-time-(\d+)-(in|out)(?:-([a-f0-9]{64}))?$/.exec(id)
    if (!summary) return
    const [, time, direction, matchKey] = summary
    const candidates = events.filter(({ email }) => {
        if (!email || Boolean(email.incoming) !== (direction === 'in')) return false
        const difference = Math.abs(Date.parse(email.at) - Number(time))
        // HighLevel's conversation timestamp may lag the individual email timestamp.
        return matchKey ? email.matchKey === matchKey && difference <= 5000 : difference === 0
    })
    const sameTime = candidates.filter(({ email }) => Date.parse(email.at) === Number(time))
    if (sameTime.length === 1) return sameTime[0]
    if (candidates.length === 1) return candidates[0]
}
