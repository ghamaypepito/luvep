import { starterViews } from './starter-views.js'
import { allContacts, contactQueue, isContactQueue } from './contact-queues.js'

const portalSlugs = ['education', 'immigration', 'english', 'accommodation']
const pages = { inbox: 0, contacts: 1, 'follow-ups': 3, contact: 4, view: 5, account: 6 }
const tabs = ['Overview', 'Activity', 'Tasks', 'Files', 'Proposals', 'Payments']
const documentStatuses = ['pending', 'submitted', 'accepted', 'under_review', 'needs_attention']
const inboxFilters = ['All', 'New', 'Messenger', 'Instagram', 'WhatsApp']

const workspaces = ['intake', 'triage', ...portalSlugs]
const preferenceKey = workspace => 'last-view:' + workspace

export function rememberView(location, db, layouts, save) {
    const { page, route, viewId } = location
    if (![0, 1, 3, 5].includes(page) || (page === 5 && !viewId)) return
    const workspace = isContactQueue(route, viewId, db) ? 'triage' : portalSlugs[route] ?? 'intake'
    const key = preferenceKey(workspace)
    const next = { page, viewId: page === 5 ? viewId : null, opened: Date.now() }
    layouts[key] = next
    save(key, next)
}

export function lastView(layouts, workspace) {
    workspace = portalSlugs[workspace] ?? workspace
    const name = workspace ?? workspaces.reduce((latest, candidate) =>
        (layouts[preferenceKey(candidate)]?.opened ?? 0) > (layouts[preferenceKey(latest)]?.opened ?? 0)
            ? candidate : latest, 'intake')
    const saved = layouts[preferenceKey(name)]
    if (!workspaces.includes(name) || !saved) return null
    const page = Object.keys(pages).find(key => pages[key] === saved.page)
    if (!['inbox', 'contacts', 'follow-ups', 'view'].includes(page)) return null
    const params = new URLSearchParams({ portal: name, page })
    if (page === 'view' && saved.viewId) params.set('view', saved.viewId)
    return params
}

function readIndex(value) {
    return value != null && /^\d+$/.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : null
}

export function conversationPortals(thread, people) {
    return thread.routes ?? Object.keys(people[thread.id]?.work ?? {})
}

export function contactPortals(id, db) {
    const linked = db.threads.filter(thread => thread.id === id)
    const routes = new Set(Object.keys(db.people[id]?.work ?? {}))
    for (const thread of linked) {
        const destinations = conversationPortals(thread, db.people)
        if (!destinations.length) routes.add('intake')
        for (const destination of destinations) routes.add(destination)
    }
    return ['intake', ...portalSlugs.map((_, index) => String(index))].filter(route => routes.has(route))
}

const basePath = '/portal/unified-crm'

export function crmParams(url = window.location) {
    const params = new URLSearchParams(url.search)
    const [portal, page, record, tab] = url.pathname.slice(basePath.length + 1).split('/')
    if (!workspaces.includes(portal)) return params
    params.set('portal', portal)
    if (page) params.set('page', page)
    if (page === 'view' && record) params.set('view', record)
    if (page === 'contacts' && record) {
        params.set('page', 'contact')
        params.set('contact', record)
        params.set('tab', tab || 'overview')
    }
    return params
}

export function parseCrmLocation(db, viewProvider, search = crmParams()) {
    const params = new URLSearchParams(search)
    const triage = params.get('portal') === 'triage'
    const portal = portalSlugs.indexOf(params.get('portal'))
    const route = portal === -1 ? 'intake' : String(portal)
    const directoryInbox = triage && params.get('page') === 'inbox'
    let page = pages[params.get('page')] ?? 0
    if (triage && !directoryInbox && page !== 4) page = 5
    if (page === 6 && !db.connected) page = 0
    const contactParam = readIndex(params.get('contact'))
    const threadParam = params.get('thread')
    let contact = db.connected && contactParam != null ? db.people.findIndex(person => person.dbId === contactParam) : contactParam
    const thread = db.connected && threadParam != null
        ? db.threads.findIndex(item => item.key === threadParam)
        : readIndex(threadParam)
    const requestView = triage ? contactQueue(route, params.get('view'), db)?.id ?? allContacts.id : params.get('view')
    const validView = isContactQueue(route, requestView, db)
        || viewProvider(db.contactViews?.[route], route).some(view => view.id === requestView)
        || (requestView?.startsWith('starter-') && starterViews(route, db).some(view => view.id === requestView))
    const viewId = validView ? requestView : null
    const tabParam = params.get('tab') === 'documents' ? 'files' : params.get('tab')
    const profileTabs = !db.connected || db.canAccessContactProfile
        ? { assessment: 'Assessment', 'personal-information': 'Personal information',
            ...(route === '0' ? { 'education-pathway': 'Education pathway' } : {}) }
        : {}
    const contactTab = (Object.hasOwn(profileTabs, tabParam) ? profileTabs[tabParam] : null)
        ?? tabs.find(tab => tab.toLowerCase() === tabParam) ?? 'Overview'
    const activityParam = params.get('activity')
    const activityId = page === 4 && contactTab === 'Activity' && /^(?:lead-activity-\d+|(?:activity|chat)-[a-z0-9_-]{1,200}|(?:call|note)-[a-f0-9-]{1,64}|email-time-\d{1,16}-(?:in|out)(?:-[a-f0-9]{64})?|email-id-[\w.%!~*'()-]{1,400})$/.test(activityParam)
        ? activityParam : null
    const mobile = [0, 1, 2].includes(readIndex(params.get('pane'))) ? readIndex(params.get('pane')) : 0
    const filter = inboxFilters.includes(params.get('filter')) && !(directoryInbox && params.get('filter') === 'New') ? params.get('filter') : 'All'

    if (page === 4) {
        const person = db.people[contact]
        const accessible = isContactQueue(route, viewId, db) ? contactQueue(route, viewId, db).matches(person) : contactPortals(contact, db).includes(route)
        if (contact == null || !person || !accessible) {
            contact = null
            page = isContactQueue(route, viewId, db) ? 5 : 1
        }
    }
    if (page === 5 && requestView && !viewId) page = 1

    return {
        documentStatus: page === 4 && contactTab === 'Files' && documentStatuses.includes(params.get('documentStatus'))
            ? params.get('documentStatus') : '',
        route, page, contact: page === 4 ? contact : null,
        thread: db.threads[thread] && (page !== 4 || db.threads[thread].id === contact) ? thread : null,
        viewId: directoryInbox ? allContacts.id : page === 4 || page === 5 ? viewId : null, contactTab, activityId: page === 4 ? activityId : null, mobile, filter,
    }
}

export function crmUrl(location, db) {
    const url = new URL(window.location.href)
    const params = url.searchParams
    for (const key of ['portal', 'page', 'thread', 'contact', 'tab', 'activity', 'documentStatus', 'view', 'pane', 'filter']) params.delete(key)
    const portal = isContactQueue(location.route, location.viewId, db) ? 'triage' : portalSlugs[location.route] ?? 'intake'
    const page = Object.keys(pages).find(key => pages[key] === location.page) ?? 'inbox'
    const path = [basePath, portal, page === 'contact' ? 'contacts' : page]
    if (location.page === 5 && location.viewId) path.push(encodeURIComponent(location.viewId))
    if ((location.page === 0 || location.page === 4) && location.thread != null) {
        const thread = db?.threads[location.thread]
        if (location.page === 0 || !db?.connected || !thread?.contactOnly) {
            params.set('thread', db?.connected ? thread?.key : location.thread)
        }
    }
    if (location.page === 4 && location.contact != null) {
        path.push(db?.connected ? db.people[location.contact]?.dbId : location.contact)
        if (location.contactTab && location.contactTab !== 'Overview') {
            path.push(location.contactTab === 'Files' ? 'documents' : location.contactTab.toLowerCase().replaceAll(' ', '-'))
        }
        if (location.contactTab === 'Files' && documentStatuses.includes(location.documentStatus)) {
            params.set('documentStatus', location.documentStatus)
        }
        if (location.contactTab === 'Activity' && location.activityId) params.set('activity', location.activityId)
    }
    url.pathname = path.join('/')
    if (location.page === 4 && location.viewId) params.set('view', location.viewId)
    if (location.page === 0 && location.mobile) params.set('pane', location.mobile)
    if (location.page === 0 && location.filter && location.filter !== 'All') params.set('filter', location.filter)
    return url
}
