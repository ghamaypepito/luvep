import { starterViews } from './starter-views.js'

const hasService = person => Object.keys(person.work ?? {}).length > 0

export const allContacts = {
    id: 'queue-all',
    name: 'All Contacts',
    description: 'Contacts from every source, listed once across all services.',
    empty: 'No contacts yet.',
    matches: Boolean,
}

export const unassigned = {
    id: 'queue-unassigned',
    name: 'Unassigned',
    description: 'Contacts without a linked service. Choose Add service in the contact’s Linked services panel.',
    empty: 'All contacts have a linked service.',
    matches: person => Boolean(person) && !hasService(person),
}

export const assigned = {
    id: 'queue-assigned',
    name: 'Assigned',
    description: 'Contacts linked to at least one service.',
    empty: 'No contacts have a linked service yet.',
    matches: person => Boolean(person) && hasService(person),
}

export const directorySources = [allContacts, unassigned, assigned]

export function contactQueue(route, id, db) {
    const saved = route === 'intake' && id && (db?.contactViews?.triage?.views?.find(view => view.id === id)
        ?? (id.startsWith('starter-') && starterViews('triage', db).find(view => view.id === id)))
    if (saved) {
        const source = directorySources.find(queue => queue.id === saved.sourceId) ?? allContacts
        return { id, name: saved.name, matches: source.matches, source, custom: true }
    }
    return route === 'intake' ? directorySources.find(queue => queue.id === id) ?? null : null
}

export function isContactQueue(route, id, db) {
    return Boolean(contactQueue(route, id, db))
}

export function leadSourceLabel(source) {
    const labels = {
        registration: 'Website registration',
        'social-inbox': 'Social media',
        'csv-import': 'CSV import',
        referral: 'Referral',
        'education-enrolment': 'Education enrolment form',
        'free-assessment': 'Assessment form',
        manual: 'Manually added',
        'phone-inquiry': 'Phone inquiry',
        'walk-in': 'Walk-in',
        other: 'Other',
    }
    const value = String(source ?? '').trim()
    return labels[value] ?? (value ? value.replace(/[-_]+/g, ' ').replace(/^./, letter => letter.toUpperCase()) : 'Unknown')
}

export function addQueueSamples(db) {
    const sources = {
        'Sam Rivera': ['sam.rivera@example.com', 'New lead', 'registration', 'Registered through the website. A service hasn’t been selected.'],
        'Alex Santos': ['alex.santos@example.com', 'Follow up', 'referral', 'Referred by a partner. Confirm which service they need.'],
        'Taylor Lim': ['taylor.lim@example.com', 'New lead', 'social-inbox', 'Asked about available services on Messenger.'],
    }
    if (db.independentQueueSamplesAdded) return
    for (const [name, [email, stage, source, note]] of Object.entries(sources)) {
        const existing = db.people.find(person => person.details?.email === email)
        if (existing) {
            existing.source ??= source
            continue
        }
        const id = db.people.length
        db.people.push({ name, stage, source, work: {}, details: { email }, notes: [note] })
        db.threads.push(source === 'social-inbox'
            ? { id, name, ch: 0, time: '11:24', messages: [['Hi, what services do you offer?']] }
            : { id, name, contactOnly: true, messages: [] })
    }
    db.independentQueueSamplesAdded = true
}
