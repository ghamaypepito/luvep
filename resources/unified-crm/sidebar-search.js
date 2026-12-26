import { directorySources, allContacts } from './contact-queues.js'
import { starterViews } from './starter-views.js'

// Build from the same permission-filtered data as the sidebar. View ids are local to a workspace.
export function sidebarViews(scope, db, viewProvider) {
    const directory = scope === 'triage'
    const model = db.contactViews?.[scope] ?? (directory ? { views: [] } : undefined)
    const links = [
        { name: 'Inbox', page: 0, id: directory ? allContacts.id : null },
        ...(directory ? directorySources.map(source => ({ ...source, page: 5 })) : [
            { name: 'Contacts', page: 1, id: null },
            { name: 'Follow-ups', page: 3, id: null },
        ]),
    ]
    const starters = starterViews(scope, db)
    const views = viewProvider(model, scope)
    return { links, starters, views }
}

const normalize = text => text.toLowerCase().normalize('NFD').replace(/\p{M}/gu, '').replace(/[-_]+/g, ' ')

export function searchSidebar(query, workspaces, db, viewProvider) {
    const words = normalize(query).trim().split(/\s+/)
    return workspaces.flatMap(([scope, title, Icon]) => {
        const { links, starters, views } = sidebarViews(scope, db, viewProvider)
        return [
            ...links,
            ...starters.map(view => ({ ...view, group: 'starters' })),
            ...views.map(view => ({ ...view, group: view.access === 'personal' ? 'mine' : 'shared' })),
        ].flatMap(({ name, id, page = 5, description, group }) => {
            const label = normalize(name || '')
            const text = normalize([title, name, description].join(' '))
            if (!words.every(word => text.includes(word))) return []
            return [{ scope, title, Icon, name, page, id, group, rank: words.every(word => label.includes(word)) ? 0 : 1 }]
        })
    }).sort((a, b) => a.rank - b.rank)
}
