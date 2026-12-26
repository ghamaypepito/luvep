import {starterViews} from './starter-views'
import {ProgramNoteDialog, ProgramNoteCells} from './program-notes'
import {sharedDetails, useSummaryFields} from './shared-contact-fields'
import {SocialReplyComposer,SocialReplySetup} from './social-reply'
import {ActivitySkeleton, CrmStartupSkeleton} from './loading-skeleton'
import {AccountSettings} from './account-settings'
import {CircleUserRound} from 'lucide-react'
import React,{useState} from 'react'
import {AvatarPhoto, avatarInitials} from '../js/components/ui/Avatar'
import {BulkContactEdit} from './bulk-contact-edit'
import {sharedActivityFields, sharedContactActivity, summarizeActivityEmail} from './shared-activity'
import {LastActivityLink} from './last-activity-link'
import {connectCrm, contactRow} from './connected-crm'
import {contactPortals, conversationPortals, crmParams, crmUrl, parseCrmLocation, lastView, rememberView} from './crm-location'
import {addDemoActivity, addDemoEngagements} from './demo-activity'
import {logActivity, logChatReply} from './timeline'
import {PortalFieldCell} from './custom-fields'
import {convertCustomFieldValue, portalFieldCatalog, seedPortalFields} from './portal-fields'
import {ContactFilters, ContactGroup, ContactSort, ManageContactFields, activeConditions, compareContacts, filterFields, matchesFilters, newCondition, relationshipStages} from './contact-grid'
import {WorkspaceNavigation} from './workspace-navigation'
import {addQueueSamples, directorySources, allContacts, unassigned as unassignedQueue, contactQueue} from './contact-queues'
import {SavedContactViews, contactViewsFor, newContactView, suggestedCopyName} from './saved-contact-views'
import {LeadIdentityDialog, ManualLeadDialog, findContactMatches, normalizeEmail} from './lead-identity'
import {ContactRecord} from './contact-record'
import {addDuplicateCheckInquiries, addMockContacts} from './mock-contacts'
import {InquiryBoard, followUpDay, calendarDay} from './inquiry-board'
import {createRoot} from 'react-dom/client'
import {Inbox,LockKeyhole,Users,GraduationCap,Globe,Languages,House,Search,Send,Plus,ChevronRight,RotateCcw,ArrowLeft,Check,Link2,MessageCircle,NotebookPen,PanelsTopLeft,ArrowUpRight,Instagram,Facebook,Clock,Columns3,MoveRight,GripVertical,ListFilter,ChevronsUpDown,MoveVertical,ArrowDownUp,Eye,ChevronDown,ArrowDownAZ,ArrowUpZA,ArrowRight,Pencil} from 'lucide-react'
const services=['Education','Immigration','English','Accommodation'],icons=[GraduationCap,Globe,Languages,House]; let steps=[['Consultation','Program selected','Application sent','Offer received','Enrolled'],['Assessment','Agreement','Documents','Visa lodged','Decision received'],['Placement test','Review','Mock exam','Exam taken'],['Preferences','Viewing','Agreement','Moved in']]; const colors=['#4266d9','#8152c6','#078872','#c16b23'],teams=['Mia Torres','Jay Lee','Sofia Cruz','Alex Tan']
const names=['Isabel Reyes','James Chen','Alyssa Santos','Paolo Garcia','Hana Park','Oliver Cruz','Grace Lim','Marco Diaz']
const seed=()=>({people:names.map((name,i)=>({name,stage:i===0?'Qualified':'Client',work:[{0:1,2:1},{1:3},{0:3,1:2,3:0},{},{2:2},{3:1},{},{0:1}][i],notes:[]})),threads:names.map((name,i)=>({name,id:[3,6].includes(i)?null:i,ch:i%3,time:['10:42','10:31','10:18','09:56','09:44','09:22','09:06','08:51'][i],messages:i?[[['','I uploaded my visa documents.','Can we schedule a viewing?','How do I apply to study in NZ?','When is the next mock exam?','Thanks for the rental options!','Do you offer visa consultations?','Is the July intake still open?'][i]]]:[['Hi! I’m looking to study nursing in Auckland next July. Can you help with the application?'],['Hi Isabel! Yes, we can help. Have you chosen a program or taken an English test yet?',1],['I’ve shortlisted two schools. I’m preparing for the PTE with your team now.'],['Great, I’ll coordinate with our education team. Is there anything else you need?',1],['Can you also help with my student visa and finding a room near campus?']]}))})
const channel=['Messenger','Instagram','WhatsApp'],key='luvep-demo-3'
const crmRoot = document.querySelector('#root')
const adminHome = crmRoot.dataset.adminHome
function Avatar({ name, ch, src }) {
    const Icon = [Facebook, Instagram, MessageCircle][ch]
    const background = ['#f9dfcb', '#d7e6fc', '#ebdefb', '#d2eee3', '#f8dce7'][names.indexOf(name) % 5] || '#d9ecee'
    return <span className="avatar" style={{background}} aria-hidden="true">
        <AvatarPhoto src={src} loading="lazy" className="contact-avatar-photo">{avatarInitials(name)}</AvatarPhoto>
        {Icon && <i style={{background: ['#3077fa', '#d14891', '#0baf75'][ch]}}><Icon size={11}/></i>}
    </span>
}
function App({ connection }) {
    const [emailActivity, setEmailActivity] = useState(() => connection?.emailActivity ?? {})
    const previewEmailCache = React.useRef(new Map())
    const loadPreviewEmails = React.useCallback(id => {
        if (!previewEmailCache.current.has(id)) {
            const load = connection.emails(id).then(result => result.emails.map(summarizeActivityEmail)).catch(error => {
                previewEmailCache.current.delete(id)
                throw error
            })
            previewEmailCache.current.set(id, load)
        }
        return previewEmailCache.current.get(id)
    }, [connection])
    const updateEmailActivity = React.useCallback((id, emails) => {
        previewEmailCache.current.delete(id)
        setEmailActivity(current => {
            const previous = current[id]
            let latest = previous
            for (const email of emails) {
                if (Number.isFinite(Date.parse(email.at)) && (!latest || Date.parse(email.at) >= Date.parse(latest.at))) {
                    latest = summarizeActivityEmail(email)
                }
            }
            return latest === previous ? current : { ...current, [id]: latest }
        })
    }, [])
    const [account, setAccount] = useState(connection?.emailAccount)
    const [replyStatus, setReplyStatus] = useState(() => account?.staffLinked ? 'checking' : 'not_linked')
    const [linkingSocial, setLinkingSocial] = useState(false)
    const socialLinkInFlight = React.useRef(false)
    const [socialLinkError, setSocialLinkError] = useState(null)
    const setupKey = 'unified-crm-highlevel-setup-' + account?.userId
    const [setupDismissed, setSetupDismissed] = useState(() => localStorage.getItem(setupKey) === 'dismissed')
    const checkReplyAccess = React.useCallback(async () => {
        setReplyStatus('checking')
        try {
            const { status } = await connection.checkReplyAccess()
            setReplyStatus(status)
        } catch {
            setReplyStatus('unverified')
        }
    }, [connection])
    async function linkSocialAccount(source) {
        if (socialLinkInFlight.current) return
        socialLinkInFlight.current = true
        setSocialLinkError(null)
        setLinkingSocial(true)
        try {
            setAccount(await connection.linkHighLevelAccount())
        } catch (error) {
            setSocialLinkError({ source, message: error.message })
        } finally {
            socialLinkInFlight.current = false
            setLinkingSocial(false)
        }
    }
    const [syncError, setSyncError] = useState('')
    const [inboxError, setInboxError] = useState('')
    const loadingThreads = React.useRef(new Set())
    const [db, set] = useState(() => {
        if (connection) return connection.db
        const data = JSON.parse(localStorage.getItem(key)) || seed()
        if (!data.mockContactsAdded) {
            addMockContacts(data, calendarDay())
        }
        if (!data.mockContactDetailsAdded) {
            for (const [index, person] of data.people.entries()) {
                if (index >= 32) continue
                person.details ??= {
                    email: person.name.toLowerCase().replaceAll(' ', '.') + '@example.com',
                    country: index % 4 === 1 ? 'New Zealand' : 'Philippines',
                    ...(index % 5 === 0 ? { affiliate: 'Pacific Study Partners · Demo' } : {}),
                }
                if (index === 0) {
                    person.tasks ??= [{ title: 'Confirm target intake with Education', done: false }]
                }
            }
            data.mockContactDetailsAdded = true
        }
        if (!data.mockEmailHistoryAdded) {
            const isabel = data.people.find(person => person.name === 'Isabel Reyes')
            if (isabel) {
                isabel.emails ??= []
                isabel.emails.push({
                    incoming: true, from: 'isabel.reyes@example.com',
                    subject: 'Nursing program shortlist',
                    body: 'Hi Mia, I’ve shortlisted two nursing programs for July. Could you confirm whether either one requires an English test before applying?',
                    at: new Date(Date.now() - 86400000).toISOString(),
                })
            }
            data.mockEmailHistoryAdded = true
        }
        addDemoActivity(data)
        addDemoEngagements(data)
        if (!data.mockIdentityNumbersAdded) {
            const fixtures = {
                'Isabel Reyes': { phone: '+64 21 000 0101' },
                'Alyssa Santos': { whatsapp: '+63 917 000 0102' },
            }
            for (const person of data.people) {
                const numbers = fixtures[person.name]
                if (numbers) person.details = { ...numbers, ...person.details }
            }
            data.mockIdentityNumbersAdded = true
        }
        addDuplicateCheckInquiries(data, calendarDay())
        seedPortalFields(data)
        addQueueSamples(data)
        const visibleContacts = new Set(data.threads.map(thread => thread.id))
        data.people.forEach((person, id) => {
            if (!visibleContacts.has(id)) data.threads.push({ id, name: person.name, contactOnly: true, messages: [] })
        })
        localStorage.setItem(key, JSON.stringify(data))
        return data
    })
    const [viewHistory] = useState(() => {
        if (connection) return connection.personalLayouts
        try { return JSON.parse(localStorage.getItem('unified-crm:demo:last-views')) ?? {} }
        catch { return {} }
    })
    const [location, setLocation] = useState(() => {
        const params = crmParams()
        const explicit = ['page', 'view', 'thread', 'contact', 'filter', 'pane', 'tab'].some(key => params.has(key))
        const restored = !explicit && lastView(viewHistory, params.get('portal'))
        return parseCrmLocation(db, contactViewsFor, restored || params)
    })
    const currentLocation = React.useRef(location)
    currentLocation.current = location
    const { page, route, filter, mobile, contactTab } = location
    React.useEffect(() => {
        // Store only the destination, never a particular person's record or message.
        rememberView(location, db, viewHistory, (key, value) => {
            if (connection) connection.saveLayout(key, value, true).catch(error => setSyncError(error.message))
            else {
                try { localStorage.setItem('unified-crm:demo:last-views', JSON.stringify(viewHistory)) }
                catch { /* Demo storage is optional. */ }
            }
        })
        if (window.location.pathname.replace(/\/$/, '') === '/portal/unified-crm' || !crmParams().has('page')) {
            window.history.replaceState(null, '', crmUrl(location, db))
        }
    }, [route, page, location.viewId])
    const socialIntake = Boolean(connection && route === 'intake' && (page === 0 || page === 3))
    React.useEffect(() => {
        if (socialIntake && account?.staffLinked) checkReplyAccess()
    }, [socialIntake, account?.staffLinked, checkReplyAccess])
    const setupPrompt = socialIntake && replyStatus === 'not_linked' && !setupDismissed &&
        <SocialReplySetup onLink={() => linkSocialAccount('prompt')} busy={linkingSocial}
            error={socialLinkError?.source === 'prompt' ? socialLinkError.message : ''}
            onDismiss={() => {
                localStorage.setItem(setupKey, 'dismissed')
                setSetupDismissed(true)
            }}/>
    const contactReturnPage = location.viewId ? 5 : 1
    const idx = location.thread
    const [q, Q] = useState('')
    const listPositions = React.useRef(new Map())
    function listQuery(workspace, view, viewId) {
        return [1, 5].includes(view) ? listPositions.current.get(workspace + ':' + (viewId ?? 'contacts'))?.query ?? '' : ''
    }
    const [modal, M] = useState('')
    const [leadIndex, setLeadIndex] = useState(null)
    const [manualLeadOpen, setManualLeadOpen] = useState(false)
    const [linkedIndex, setLinkedIndex] = useState(null)
    const [draft, D] = useState({})
    React.useEffect(() => {
        function restoreLocation() {
            const next = parseCrmLocation(db, contactViewsFor)
            setLocation(next)
            Q(listQuery(next.route, next.page, next.viewId))
            M('')
            setLeadIndex(null)
            setManualLeadOpen(false)
        }
        window.addEventListener('popstate', restoreLocation)
        return () => window.removeEventListener('popstate', restoreLocation)
    }, [db])
    const { people, threads } = db
    const directoryInbox = page === 0 && location.viewId === allContacts.id
    const workspaceTitle = directoryInbox ? allContacts.name : route === 'intake' ? 'Social Intake' : services[route]

    function destinations(thread) {
        return conversationPortals(thread, people)
    }

    function inWorkspace(thread) {
        if (directoryInbox) return !thread.contactOnly && thread.id != null && Boolean(people[thread.id])
        const routes = destinations(thread)
        return route === 'intake' ? routes.length === 0 : routes.includes(route)
    }

    const usingContactTable = page === 1 || page === 5
    const selectedQueue = contactQueue(route, location.viewId, db)
    const queueCount = selectedQueue ? people.filter(selectedQueue.matches).length : 0
    const queueDemoUrl = document.getElementById("root").dataset.demoEnabled === "1" && selectedQueue && connection && queueCount === 0 ? (() => {
        const url = crmUrl({ route, page: 5, viewId: selectedQueue.id }, db)
        url.searchParams.set('mode', 'demo')
        return url.href
    })() : null
    const belongsInContactTable = thread => thread.id != null && (selectedQueue
        ? selectedQueue.matches(people[thread.id])
        : inWorkspace(thread) || (route !== 'intake' && people[thread.id]?.work[route] != null))
    let list = threads.map((thread, i) => ({ ...thread, i })).filter(thread => {
        if (usingContactTable ? !belongsInContactTable(thread) : page !== 4 && (thread.contactOnly || !inWorkspace(thread))) return false
        if (page === 0 && filter !== 'All' &&
            (filter === 'New' ? thread.id != null : channel[thread.ch] !== filter)) return false
        return (thread.name + ' ' + (people[thread.id]?.name || '')).toLowerCase().includes(q.toLowerCase())
    })
    const channelsByContact = new Map()
    if (usingContactTable) {
        for (const thread of threads) {
            if (thread.contactOnly || !belongsInContactTable(thread)) continue
            if (!channelsByContact.has(thread.id)) channelsByContact.set(thread.id, new Set())
            channelsByContact.get(thread.id).add(channel[thread.ch])
        }
    }
    if (usingContactTable) {
        const byContact = new Map()
        for (const thread of list) {
            const current = byContact.get(thread.id)
            if (!current || (current.contactOnly && !thread.contactOnly) || (!inWorkspace(current) && inWorkspace(thread))) byContact.set(thread.id, thread)
        }
        list = [...byContact.values()]
    }
    const selectedIndex = page === 4
        ? (threads[idx]?.id === location.contact ? idx : threads.findIndex(thread => thread.id === location.contact))
        : list.some(thread => thread.i === idx) ? idx : list[0]?.i
    const t = threads[selectedIndex]
    const p = people[t?.id]

    function save() {
        if (connection) connection.save(db)
            .then(() => set(current => ({ ...current })))
            .catch(error => setSyncError(error.message))
        else localStorage.setItem(key, JSON.stringify(db))
        set({ ...db })
        M('')
    }

    async function loadThread(index) {
        const thread = threads[index]
        if (!connection || !thread || thread.contactOnly || thread.historyLoaded || loadingThreads.current.has(thread.key)) return
        setInboxError('')
        loadingThreads.current.add(thread.key)
        try {
            const result = await connection.messages(thread.key)
            const receivedIds = new Set(result.messages.map(message => message[4]).filter(Boolean))
            thread.messages = [...result.messages, ...thread.messages.filter(message =>
                message[3] === 'local-preview' || (message[3] === 'highlevel-sent' && !receivedIds.has(message[4])))]
            thread.historyLoaded = true
            set(current => ({ ...current }))
        } catch (error) {
            setInboxError(error.message)
        } finally {
            loadingThreads.current.delete(thread.key)
        }
    }

    function socialReplyFor(thread) {
        if (!socialIntake || !thread || thread.contactOnly) return
        return {
            status: replyStatus,
            onLink: () => linkSocialAccount('composer'),
            onCheck: checkReplyAccess,
            busy: linkingSocial,
            linkError: socialLinkError?.source === 'composer' || !setupPrompt ? socialLinkError?.message : '',
            onSend: async (message, requestId) => {
                try {
                    const result = await connection.sendSocialReply(thread.key, message, requestId)
                    if (!thread.messages.some(item => item[4] === result.message[4])) thread.messages.push(result.message)
                    thread.updatedAt = result.message[2]
                    thread.snippet = message
                    thread.time = new Date(thread.updatedAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
                    set(current => ({ ...current }))
                } catch (error) {
                    if (error.replyAccess) setReplyStatus(error.replyAccess)
                    throw error
                }
            },
        }
    }

    React.useEffect(() => {
        if (page === 0) loadThread(selectedIndex)
        if (page === 4 && t?.id != null) {
            threads.forEach((thread, index) => {
                if (thread.id === t.id && !thread.contactOnly) loadThread(index)
            })
        }
    }, [page, selectedIndex])


    function changeLocation(next, replace = false) {
        const url = crmUrl(next, db)
        if (url.href !== window.location.href) {
            window.history[replace ? 'replaceState' : 'pushState'](null, '', url)
        }
        setLocation(next)
    }

    function navigate(workspace, view = 0, index = null, pane = 0, options = {}) {
        Q(listQuery(workspace, view, options.viewId))
        changeLocation({
            route: workspace, page: view, thread: index, mobile: pane, filter: 'All',
            contact: view === 4 ? threads[index]?.id ?? location.contact : null,
            contactTab: options.tab ?? 'Overview',
            documentStatus: options.documentStatus ?? '',
            activityId: options.activityId ?? null,
            viewId: options.viewId ?? null,
        }, options.replace)
    }

    function openContact(index, tab = 'Overview', activityId = null, documentStatus = '') {
        navigate(route, 4, index, 0, { tab, activityId, documentStatus, viewId: page === 5 || directoryInbox ? location.viewId : null })
    }

    function contactActivityUrl(index) {
        return crmUrl({
            route, page: 4, thread: index, contact: threads[index]?.id,
            contactTab: 'Activity', viewId: page === 5 ? location.viewId : null,
        }, db).href
    }

    function switchContactPortal(portal) {
        if (!p || portal === route || !contactPortals(t.id, db).includes(portal)) return
        navigate(portal, 4, selectedIndex, 0, { tab: contactTab === 'Education pathway' && portal !== '0' ? 'Overview' : contactTab, activityId: location.activityId })
    }

    function addContactToPortal(portal) {
        if (!p || !services[portal] || contactPortals(t.id, db).includes(portal)) return
        // Keep existing conversation routes when adding a service to the contact.
        for (const thread of threads) {
            if (thread.id === t.id && thread.routes == null) thread.routes = [...destinations(thread)]
        }
        p.work[portal] = 0
        if (!connection) logActivity(p, 'update', 'Added to ' + services[portal], 'Starting stage · ' + steps[portal][0])
        save()
        navigate(portal, 4, selectedIndex, 0, { tab: contactTab === 'Education pathway' && portal !== '0' ? 'Overview' : contactTab, activityId: location.activityId })
    }

    function open(index, pane = 1) {
        changeLocation({ ...location, thread: index, mobile: pane })
    }

    function B(pane) {
        changeLocation({ ...location, mobile: pane }, true)
    }

    function F(value) {
        changeLocation({ ...location, filter: value, thread: null })
    }

    function log(text) {
        p.notes.unshift(text)
    }

    function routeInquiry(destination, index = selectedIndex, stayOnBoard = false) {
        const thread = threads[index]
        const contact = people[thread.id]
        const routes = destinations(thread)
        thread.routes = [...new Set([...routes, destination])]
        const scheduled = followUpDay(thread, index, route)
        if (scheduled != null && thread.portalFollowUps?.[destination] == null) {
            thread.portalFollowUps = { ...thread.portalFollowUps, [destination]: scheduled }
        }
        if (contact) contact.work[destination] ??= 0
        logActivity(thread, 'update', 'Inquiry routed to ' + services[destination], 'Assigned to ' + teams[destination])
        save()
        if (!stayOnBoard) navigate(destination, 0, index, 1)
    }

    function serviceAssignments(thread, person) {
        destinations(thread).forEach(destination => { person.work[destination] ??= 0 })
    }

    async function createLead(index, details) {
        const thread = threads[index]
        if (!thread || thread.id != null) return 'This conversation is already linked.'
        const email = normalizeEmail(details.email)
        if (!email) return 'An email address is required.'
        if (findContactMatches(details, existingContacts).some(match => match.exact)) {
            return 'These details are already on a contact. Link that contact to continue.'
        }
        let person
        if (connection) {
            try {
                person = await connection.save(db, { key: thread.key, email, phone: details.phone.trim(), whatsapp: details.whatsapp.trim() })
            } catch (error) {
                return error.message
            }
        } else {
            person = { name: thread.name, stage: 'New lead', work: {}, notes: [],
                details: { email, phone: details.phone.trim(), whatsapp: details.whatsapp.trim() } }
        }
        serviceAssignments(thread, person)
        thread.id = people.push(person) - 1
        if (connection) threads.push(contactRow(person, thread.id))
        logActivity(thread, 'update', 'Lead created', 'From ' + channel[thread.ch])
        setLeadIndex(null)
        save()
    }

    function linkContact(index, threadIndex = selectedIndex) {
        const thread = threads[threadIndex]
        const person = people[index]
        if (!thread || thread.id != null || !person) return
        const routes = destinations(thread)
        serviceAssignments(thread, person)
        thread.routes = routes
        thread.id = index
        logActivity(thread, 'update', 'Conversation linked to contact', channel[thread.ch] + ' · ' + thread.name)
        setLinkedIndex(threadIndex)
        save()
    }

    function openManualLead() {
        if (!selectedQueue || page !== 5) navigate('intake', 5, null, 0, { viewId: unassignedQueue.id })
        setManualLeadOpen(true)
    }

    function openTriageContact(id) {
        const person = people[id]
        const index = threads.findIndex(thread => thread.id === id && thread.contactOnly)
        const target = index >= 0 ? index : threads.findIndex(thread => thread.id === id)
        if (target < 0) return
        const unassigned = unassignedQueue.matches(person)
        const portal = unassigned ? 'intake' : Object.keys(person.work ?? {})[0] ?? 'intake'
        setManualLeadOpen(false)
        navigate(portal, 4, target, 0, { viewId: unassigned ? unassignedQueue.id : null })
    }

    async function addTriageLead(details) {
        if (findContactMatches(details, people).some(match => match.exact)) {
            return 'These details already belong to an existing contact.'
        }
        const person = connection ? await connection.addUnassignedLead(details) : {
            name: [details.firstName, details.lastName].filter(Boolean).join(' '),
            stage: 'New lead', work: {}, notes: [], source: details.source,
            details: { email: normalizeEmail(details.email), phone: details.phone, whatsapp: details.whatsapp },
        }
        const id = people.push(person) - 1
        threads.push(connection ? contactRow(person, id) : { id, name: person.name, contactOnly: true, messages: [] })
        if (!connection) {
            logActivity(person, 'update', 'Lead created', 'Added to All Contacts · Unassigned')
            localStorage.setItem(key, JSON.stringify(db))
        }
        set(current => ({ ...current }))
        openTriageContact(id)
        return ''
    }

    const existingContacts = people.flatMap((person, index) =>
        threads.some(thread => thread.id === index) ? [{ id: index, name: person.name, details: person.details, avatarUrl: person.avatarUrl }] : [])

    const navItems = [['intake', 'Social Intake', MessageCircle], ...services.map((name, j) => [String(j), name, icons[j]])]
    const viewScope = selectedQueue ? 'triage' : route
    const [sidebar, setSidebar] = useState(() => {
        if (connection) return connection.personalLayouts['sidebar-groups'] ?? {}
        try { return JSON.parse(localStorage.getItem('unified-crm:demo:sidebar-groups')) ?? {} }
        catch { return {} }
    })
    function saveSidebar(patch) {
        const next = { ...sidebar, ...patch }
        setSidebar(next)
        if (connection) {
            connection.personalLayouts['sidebar-groups'] = next
            connection.saveLayout('sidebar-groups', next, true).catch(error => setSyncError(error.message))
        } else {
            try { localStorage.setItem('unified-crm:demo:sidebar-groups', JSON.stringify(next)) }
            catch { /* Demo storage is optional. */ }
        }
    }
    const storedViewModel = db.contactViews?.[viewScope] ?? (selectedQueue ? { views: [] } : undefined)
    const contactViews = contactViewsFor(storedViewModel, route)
    const viewModel = { ...storedViewModel, views: contactViews, selected: location.viewId }
    const [viewToEdit, setViewToEdit] = useState(null)
    const savedView = contactViews.find(view => view.id === location.viewId)
    const starters = starterViews(viewScope, db)
    const starter = !savedView && starters.find(view => view.id === location.viewId)
    const activeView = selectedQueue ?? savedView ?? starter
    const owner = { ownerId: account?.userId ?? 'demo', ownerName: account?.name ?? 'Demo user' }
    function layoutFor(view) {
        const scope = route + ':' + view.id
        const layout = structuredClone(view.access ? view.grid ?? {} : connection?.personalLayouts[scope] ?? view.grid ?? {})
        delete layout.openFieldCategory
        delete layout.organizeFields
        return layout
    }

    function storeViews(model) {
        db.contactViews = { ...db.contactViews, [viewScope]: model }
        save()
    }

    function removeSavedView(id) {
        const active = location.viewId === id
        storeViews({
            views: contactViews.filter(view => view.id !== id),
            selected: active ? null : location.viewId,
        })
        if (!active) return
        if (selectedQueue) changeLocation({ ...location, viewId: allContacts.id }, true)
        else if (page === 4) changeLocation({ ...location, viewId: null }, true)
        else navigate(route, 1, null, 0, { replace: true })
    }

    function openSavedView(id) {
        navigate(route, 5, null, 0, { viewId: id })
    }
    const customFields = db.customContactFields?.[route] ?? []
    const fieldAccess = db.fieldAccess === 'staff' ? 'staff' : 'admin'
    const valuesForField = fieldKey => people.flatMap(person => {
        const value = person.customFieldValues?.[fieldKey]
        return Array.isArray(value) ? value : value == null || value === '' ? [] : [value]
    })
    const additionalFields = portalFieldCatalog(steps, customFields.map(field => ({
        ...field, usedOptions: [...new Set(valuesForField(field.key).map(String))],
    })), route, Boolean(connection))

    function updateFieldGrids(revise) {
        if (db.contactGrids?.[route]) db.contactGrids[route] = revise(db.contactGrids[route])
        const workspaceViews = db.contactViews?.[route]
        if (!workspaceViews) return
        workspaceViews.views = workspaceViews.views.map(view =>
            view.grid && view.access !== 'locked' ? { ...view, grid: revise(view.grid) } : view)
    }

    function previewCustomFieldType(update) {
        if (fieldAccess !== 'admin') return { error: 'Only portal admins can edit fields.' }
        const existing = customFields.find(field => field.key === update.key)
        if (!existing || existing.type === update.type) return { error: 'Choose a different custom field type.' }
        const values = people.flatMap((person, id) => {
            const before = person.customFieldValues?.[existing.key]
            if (before == null || before === '' || Array.isArray(before) && !before.length) return []
            const result = convertCustomFieldValue(before, update)
            return [{ id, name: person.name, before, after: result.value, error: result.error }]
        })
        const views = [
            { name: 'Contacts', grid: db.contactGrids?.[route] },
            ...(db.contactViews?.[route]?.views ?? []),
        ].flatMap(({ name, grid }) => {
            const filters = grid?.conditions?.filter(rule => rule.field === update.key) ?? []
            return filters.length ? [{ name, filters }] : []
        })
        return { from: existing.type, to: update.type, values, views }
    }

    function editCustomField(update, reviewed) {
        if (fieldAccess !== 'admin') return 'Only portal admins can edit fields.'
        const existing = customFields.find(field => field.key === update.key)
        if (!existing) return 'This custom field is unavailable.'
        const used = valuesForField(existing.key)
        const changingType = update.type !== existing.type
        if (!changingType && update.choices && used.some(value => !update.choices.includes(value))) {
            return 'Change existing contact values before removing an option in use.'
        }
        if (changingType) {
            const plan = previewCustomFieldType(update)
            if (plan.error) return plan.error
            if (!reviewed || JSON.stringify(reviewed) !== JSON.stringify(plan)) {
                return 'Contact values or view filters changed. Go back and preview the change again.'
            }
            if (plan.values.some(row => row.error)) return 'Resolve the blocked values before changing the type.'
            for (const row of plan.values) people[row.id].customFieldValues[existing.key] = row.after
        }
        const { choices, ...original } = existing
        db.customContactFields[route] = customFields.map(field => field.key === update.key ? { ...original, ...update } : field)
        updateFieldGrids(grid => ({
            ...grid,
            conditions: grid.conditions?.filter(rule => rule.field !== existing.key ||
                (existing.type === update.type && (!update.choices || !rule.value || update.choices.includes(rule.value)))),
        }))
        save()
    }

    function deleteCustomField(fieldKey) {
        if (fieldAccess !== 'admin') return 'Only portal admins can delete fields.'
        if (!customFields.some(field => field.key === fieldKey)) return 'This custom field is unavailable.'
        db.customContactFields[route] = customFields.filter(field => field.key !== fieldKey)
        for (const person of people) {
            if (person.customFieldValues) delete person.customFieldValues[fieldKey]
        }
        updateFieldGrids(grid => ({
            ...grid,
            conditions: grid.conditions?.filter(rule => rule.field !== fieldKey),
            sorts: grid.sorts?.filter(rule => rule.field !== fieldKey),
            groupRules: grid.groupRules?.filter(rule => rule.field !== fieldKey),
            groupBy: grid.groupBy === fieldKey ? '' : grid.groupBy,
            extraVisible: grid.extraVisible?.filter(key => key !== fieldKey),
            hiddenColumns: grid.hiddenColumns?.filter(key => key !== fieldKey),
            columnOrder: grid.columnOrder?.filter(key => key !== fieldKey),
            widths: Object.fromEntries(Object.entries(grid.widths ?? {}).filter(([key]) => key !== fieldKey)),
            groupCollapse: Object.fromEntries(Object.entries(grid.groupCollapse ?? {}).filter(([key]) => !key.includes(JSON.stringify(fieldKey)))),
        }))
        save()
    }
    function preparePortalFields(person, submitted) {
        const changes = additionalFields.flatMap(field => {
            if (!Object.hasOwn(submitted, field.key)) return []
            const input = submitted[field.key]
            const value = field.type === 'multi-select'
                ? [...new Set(Array.isArray(input) ? input : [])]
                : String(input ?? '').trim()
            const previous = field.type === 'multi-select' ? field.value(person) ?? [] : String(field.value(person) ?? '')
            return JSON.stringify(value) === JSON.stringify(previous) ? [] : [{ field, value }]
        })
        for (const { field, value } of changes) {
            if (field.isStage && !field.choices.includes(value)) return { error: 'Choose a valid portal stage.' }
            if (field.type === 'multi-select' && !value.every(choice => field.choices.includes(choice))) return { error: 'Choose valid options for ' + field.label + '.' }
            if (field.type !== 'multi-select' && value && field.choices && !field.choices.includes(value)) return { error: 'Choose a valid ' + field.label + '.' }
            if (value && field.type === 'number' && !Number.isFinite(Number(value))) return { error: 'Enter a number for ' + field.label + '.' }
            if (value && field.type === 'date' && !/^\d{4}-\d{2}-\d{2}$/.test(value)) return { error: 'Enter a date for ' + field.label + '.' }
        }
        return { changes }
    }

    function applyPortalFields(person, changes) {
        for (const { field, value } of changes) {
            if (field.custom) {
                person.customFieldValues = { ...person.customFieldValues, [field.key]: value }
            } else if (field.isStage) {
                person.work[route] = field.choices.indexOf(value)
            } else {
                person.portalData = { ...person.portalData,
                    [route]: { ...person.portalData?.[route], [field.sourceKey]: value },
                }
            }
            if (!connection) logActivity(person, 'update', field.label + ' updated', (Array.isArray(value) ? value.join(', ') : value) || 'Value cleared')
        }
    }

    function savePortalFields(id, submitted) {
        const person = people[id]
        if (!person) return 'This contact is unavailable.'
        const result = preparePortalFields(person, submitted)
        if (result.error) return result.error
        applyPortalFields(person, result.changes)
        if (result.changes.length) save()
        return ''
    }

    function bulkUpdateContacts(ids, key, operation, value) {
        const allowed = new Set(list.map(thread => thread.id))
        const contacts = [...new Set(ids)].map(id => allowed.has(id) ? people[id] : null)
        if (!contacts.length || contacts.some(person => !person)) return { error: 'Some selected contacts are unavailable. Select them again.' }

        if (key === 'relationship') {
            if (operation !== 'set' || !relationshipStages.includes(value)) return { error: 'Choose a relationship status.' }
            const changed = contacts.filter(person => person.stage !== value)
            for (const person of changed) {
                person.stage = value
                if (!connection) logActivity(person, 'update', 'Relationship updated', value)
            }
            if (changed.length) save()
            return { count: changed.length }
        }
        const field = additionalFields.find(item => key === 'stage' ? item.isStage : item.custom && item.key === key)
        if (!field) return { error: 'This field is unavailable.' }
        const updates = []
        for (const person of contacts) {
            if (field.isStage && (operation !== 'set' || person.work[route] == null)) {
                return { error: 'Every selected contact needs an assignment in this portal.' }
            }
            let next = value
            if (field.type === 'multi-select') {
                const current = field.value(person) ?? []
                if (operation === 'clear') next = []
                if (operation === 'add') next = [...current, ...value]
                if (operation === 'remove') next = current.filter(item => !value.includes(item))
            } else if (operation === 'clear') next = ''
            const prepared = preparePortalFields(person, { [field.key]: next })
            if (prepared.error) return { error: person.name + ': ' + prepared.error }
            if (prepared.changes.length) updates.push({ person, changes: prepared.changes })
        }
        for (const { person, changes } of updates) applyPortalFields(person, changes)
        if (updates.length) save()
        return { count: updates.length }
    }

    const threadsByContact = new Map()
    threads.forEach((thread, index) => {
        if (thread.id == null || thread.contactOnly) return
        if (!threadsByContact.has(thread.id)) threadsByContact.set(thread.id, [])
        threadsByContact.get(thread.id).push({ thread, index })
    })
    const activityCache = new Map()
    function activityFor(id) {
        if (!activityCache.has(id)) activityCache.set(id, sharedContactActivity(people[id], threadsByContact.get(id) ?? [], channel, emailActivity[people[id]?.dbId], connection?.leadActivity[people[id]?.dbId]))
        return activityCache.get(id)
    }

    function applyContactServices(workspace, id, next) {
        const person = workspace.people[id]
        const required = person.requiredServices ?? []
        if (required.some(service => !next.has(service))) return { error: 'A portal workflow requires this service.' }
        const current = Object.keys(person.work)
        const added = [...next].filter(service => !current.includes(service))
        const removed = current.filter(service => !next.has(service))
        if (!added.length && !removed.length) return { changed: false }

        // Preserve conversation routes independently of contact membership.
        for (const thread of workspace.threads) {
            if (thread.id === id && thread.routes == null) thread.routes = [...conversationPortals(thread, workspace.people)]
        }
        for (const service of removed) {
            person.serviceDefaults = { ...person.serviceDefaults, [service]: person.work[service] }
            delete person.work[service]
            if (!connection) logActivity(person, 'update', 'Removed from ' + services[service])
        }
        for (const service of added) {
            person.work[service] = person.serviceDefaults?.[service] ?? 0
            if (!connection) logActivity(person, 'update', 'Added to ' + services[service])
        }
        return { changed: true }
    }

    function editContactServices(id, names) {
        const result = applyContactServices(db, id, new Set(names.map(name => String(services.indexOf(name)))))
        if (result.changed) save()
        return result.error
    }

    async function unlinkContactService(service) {
        const id = t.id
        const remaining = Object.keys(p.work).filter(key => key !== service)
        const nextPerson = structuredClone(p)
        const next = {
            ...db,
            people: people.map((person, index) => index === id ? nextPerson : person),
            threads: threads.map(thread => thread.id === id ? { ...thread } : thread),
        }
        const result = applyContactServices(next, id, new Set(remaining))
        if (result.error) throw Error(result.error)
        if (!result.changed) return

        if (connection) await connection.save(next)
        else localStorage.setItem(key, JSON.stringify(next))

        // Commit only the membership changes after persistence succeeds.
        delete p.work[service]
        p.serviceDefaults = { ...p.serviceDefaults, [service]: nextPerson.serviceDefaults[service] }
        if (!connection) p.timeline = nextPerson.timeline
        threads.forEach((thread, index) => {
            if (thread.id === id && thread.routes == null) thread.routes = next.threads[index].routes
        })
        set(current => ({ ...current }))
        if (currentLocation.current !== location) return

        const activityId = connection?.leadActivity[p.dbId]?.[0]?.id
        const target = remaining.length === 0 ? 'intake' : route === service ? remaining[0] : route
        navigate(target, 4, selectedIndex, 0, {
            tab: 'Activity', activityId, viewId: remaining.length === 0 ? unassignedQueue.id : target === route ? location.viewId : null,
            replace: target !== route,
        })
    }

    const layoutKey = route + ':' + (location.viewId ?? 'contacts')
    const tableProps = {
        organizeScroll: connection?.organizeScroll(layoutKey, error => setSyncError(error.message)),
        organizeScrollKey: `unified-crm:organize-scroll:${account?.userId ?? 'demo'}:${layoutKey}`,
        personalLayout: connection?.personalLayouts[layoutKey],
        listPosition: listPositions.current.get(layoutKey),
        rememberList: position => listPositions.current.set(layoutKey, position),
        saveProgramNote: db.canAccessContactProfile && connection ? async (...args) => {
            const notes = await connection.saveProgramNote(...args)
            set(current => ({ ...current }))
            return notes
        } : null,
        loadSummaries: db.canAccessContactProfile ? connection?.summaries : null,
        saveLayout: connection && (grid => {
            connection.personalLayouts[layoutKey] = grid
            set(current => ({ ...current }))
            connection.saveLayout(layoutKey, grid).catch(error => setSyncError(error.message))
        }),
        workspaceTitle, route, people, query: q, setQuery: Q, onDetails: openContact, contactActivityUrl,
        loadActivityEmails: loadPreviewEmails, knownActivityEmails: emailActivity,
        contactChannels: channelsByContact, additionalFields: [...sharedDetails(Boolean(selectedQueue)), ...sharedActivityFields(activityFor), ...additionalFields],
        onBulkEdit: bulkUpdateContacts, onEditServices: editContactServices,
        fieldAccess,
        onFieldAccessChange: access => {
            db.fieldAccess = access
            save()
        },
        onCreateField: field => {
            if (fieldAccess !== 'admin') return
            const definition = { ...field, createdBy: 'Demo Portal Admin', createdAt: new Date().toISOString() }
            db.customContactFields = { ...db.customContactFields, [route]: [...customFields, definition] }
            save()
        },
        onEditField: editCustomField, onPreviewType: previewCustomFieldType, onDeleteField: deleteCustomField,
        onPortalValue: (id, field, value) => savePortalFields(id, { [field.key]: value }),
        gridKey: route + ':contacts',
        grid: db.contactGrids?.[route],
        onGridChange: grid => {
            db.contactGrids = { ...db.contactGrids, [route]: grid }
            save()
        },
        onGroupMove: (id, changes) => {
            const person = people[id]
            if (!person || !changes.length) return false
            const valid = changes.every(({ field, key }) => field === 'relationship'
                ? relationshipStages.includes(key)
                : field === 'stage' && person.work[route] != null && Boolean(steps[route]?.[Number(key)]))
            if (!valid) return false
            for (const { field, key } of changes) {
                if (field === 'relationship') {
                    person.stage = key
                    if (!connection) logActivity(person, 'update', 'Relationship updated', key)
                } else {
                    person.work[route] = Number(key)
                    if (!connection) logActivity(person, 'update', services[route] + ' stage updated', steps[route][Number(key)])
                }
            }
            save()
            return true
        },
    }

    function createView(name, settings, sourceId, template) {
        const view = { ...newContactView(name, settings), ...owner, access: settings.access }
        if (selectedQueue) view.sourceId = sourceId
        if (template) view.grid = structuredClone(template.grid)
        else if (selectedQueue) view.grid = layoutFor({ id: sourceId, grid: db.contactGrids?.[sourceId] })
        storeViews({ views: [...contactViews, view], selected: view.id })
        openSavedView(view.id)
    }

    function copyStarter() {
        saveSidebar({ [viewScope]: { ...sidebar[viewScope], mine: false } })
        createView(suggestedCopyName(starter, contactViews), {
            icon: starter.icon, color: 'Blue', description: starter.description, access: 'personal',
        }, allContacts.id, starter)
    }

    const savedActions = {
        userId: owner.ownerId,
        onAccess: (id, access) => storeViews({ ...viewModel, views: contactViews.map(view => {
            if (view.id !== id) return view
            return view.access ? { ...view, access } : { ...view, ...owner, access, grid: layoutFor(view) }
        }) }),
        sources: selectedQueue ? directorySources : undefined,
        defaultSourceId: selectedQueue?.source?.id ?? selectedQueue?.id,
        onEdit: id => {
            setViewToEdit({ route: viewScope, id })
            if (page !== 5 || location.viewId !== id) openSavedView(id)
        },
        onCreate: createView,
        onDuplicate: (id, name, settings) => {
            const index = contactViews.findIndex(view => view.id === id)
            if (index < 0) return
            const copy = { ...structuredClone(contactViews[index]), grid: layoutFor(contactViews[index]), ...settings, ...owner, id: crypto.randomUUID(), name }
            const views = [...contactViews]
            views.splice(index + 1, 0, copy)
            storeViews({ views, selected: copy.id })
            openSavedView(copy.id)
        },
        onReorder: views => storeViews({ ...viewModel, views }),
        onRename: (id, changes) => storeViews({ ...viewModel,
            views: contactViews.map(view => view.id === id ? { ...view, ...changes } : view),
        }),
        onDelete: removeSavedView,
    }

    function openWorkspace(workspace) {
        if (workspace !== viewScope) {
            const saved = lastView(viewHistory, workspace)
            if (saved) {
                // Resolve against currently accessible views, including deletion and privacy changes.
                const next = parseCrmLocation(db, contactViewsFor, saved)
                navigate(next.route, next.page, null, 0, { viewId: next.viewId })
                return
            }
        }
        if (workspace === 'triage') navigate('intake', 5, null, 0, { viewId: allContacts.id })
        else navigate(workspace, route !== workspace && usingContactTable ? 1 : 0)
    }

    return <main className={'staged-crm ' + (page === 3 || usingContactTable || page === 4 || page === 6 ? 'board-layout' : '')} data-mobile={mobile}>
    <aside className="workspace-nav">
        <strong className="workspace-brand"><img className="workspace-brand-logo" src="/unified-crm/pxlva.png" alt="PXLVA" width="75" height="33"/>
            <span className="workspace-brand-divider" aria-hidden="true"/>
            <img className="workspace-luvep-logo" src="/images/luvep-hr-logo.png" alt="LuvEP" width="44" height="30"/>
        </strong><small className="workspace-brand-caption">Universal CRM<span>Powered by Pxlcode</span></small>
        <WorkspaceNavigation items={navItems} scope={viewScope} location={location} db={db}
            connection={connection} sidebar={sidebar} saveSidebar={saveSidebar} navigate={navigate}
            openWorkspace={openWorkspace} openManualLead={openManualLead} savedActions={savedActions}/>
        {account && <button className={'crm-account-link' + (page === 6 ? ' sel' : '')} aria-current={page === 6 ? 'page' : undefined} onClick={() => navigate(route, 6)}>
            <CircleUserRound/>Account<ChevronRight/>
        </button>}
        {adminHome && <a className="crm-back-to-admin"  href={adminHome}><ArrowLeft size={16}/>Back to Admin</a>}
        {!connection && <button className="reset" title="Reset mock data" onClick={() => M('Reset demo')}><RotateCcw/>Reset demo</button>}
    </aside>
    <div className="workspace-toolbar">
        {page === 6 ? <div className="breadcrumb"><span>Account</span><ChevronRight size={14}/><b>Email settings</b></div> :
        selectedQueue ? <div className="breadcrumb"><b>All Contacts</b>
            {directoryInbox && <><ChevronRight size={14}/><span>Inbox</span></>}
            {selectedQueue !== allContacts && <><ChevronRight size={14}/><span>{selectedQueue.name}</span></>}
            {page === 4 && p && <><ChevronRight size={14}/><span>{p.name}</span></>}</div> :
        <div className="breadcrumb"><span>{workspaceTitle}</span><ChevronRight size={14}/><b>{usingContactTable||page===4?'Contacts':'Inbox'}</b>{page===5&&<><ChevronRight size={14}/><span className="breadcrumb-view">{activeView?.name ?? 'New view'}</span></>}</div>}
        {!directoryInbox && !usingContactTable && page!==4 && page!==6 && <div className="inbox-view-toggle" aria-label="Inbox view">
            <button aria-pressed={page===0} onClick={()=>navigate(route,0)}><Inbox/>Chats</button>
            <button aria-pressed={page===3} onClick={()=>navigate(route,3)}><Columns3/>Follow-ups</button>
        </div>}
    </div>
    {syncError && <div className="crm-sync-error" role="alert">
        <b>Local changes could not be saved</b><p>{syncError}</p>
        <button onClick={() => window.location.reload()}>Reload CRM</button>
    </div>}
    {page === 6 && account ? <AccountSettings account={account} onCheckConnection={connection.checkEmailConnection}
        onLinkAccount={async () => setAccount(await connection.linkHighLevelAccount())}
        onDisconnectGmail={async () => setAccount(await connection.disconnectGmail())}
        onSave={async values => setAccount(await connection.saveEmailAccount(values))}/> :
    page === 4 && p ? <ContactRecord onEmailActivity={updateEmailActivity} account={account} key={route + ':' + t.id} tab={contactTab}
        activityId={location.activityId}
        documentStatus={location.documentStatus}
        onDocumentStatusChange={documentStatus => changeLocation({ ...location, documentStatus }, true)}
        onTabChange={tab => changeLocation({ ...location, contactTab: tab, activityId: null, documentStatus: '' })}
        portalOptions={contactPortals(t.id, db).map(value => ({
            value, label: value === 'intake' ? 'Social Intake' : services[value],
        }))} onPortalChange={switchContactPortal}
        availablePortals={services.flatMap((label, index) => contactPortals(t.id, db).includes(String(index))
            ? [] : [{ value: String(index), label, stage: steps[index][0] }])}
        onAddPortal={addContactToPortal} onUnlinkService={unlinkContactService} person={p} id={t.id}
        connected={Boolean(connection)} connection={connection}
        threads={threads.flatMap((thread, index) => thread.id === t.id && !thread.contactOnly ? [{ thread, index }] : [])}
        selectedIndex={selectedIndex} channels={channel} services={services} steps={steps} teams={teams}
        icons={icons} colors={colors}
        emailOwner={email => existingContacts.find(contact => contact.id !== t.id &&
            normalizeEmail(email) && normalizeEmail(contact.details?.email) === normalizeEmail(email))?.name}
        workspace={selectedQueue ? allContacts.name : workspaceTitle} workspaceKey={route} Avatar={Avatar}
        sharedActivity={activityFor(t.id)} portalFields={additionalFields} onSavePortalFields={values => savePortalFields(t.id, values)}
        onSave={save} onProfileRefresh={() => set(current => ({ ...current }))} backLabel={contactReturnPage === 5 ? activeView?.name ?? 'Contacts' : 'Contacts'} onBack={() => navigate(route, contactReturnPage, null, 0, { viewId: location.viewId })}
        onConversation={index => {
            const target = threads[index]
            const destinationsForThread = destinations(target)
            if (selectedQueue === allContacts || selectedQueue?.custom) return navigate('intake', 0, index, 1, { viewId: allContacts.id })
            navigate(inWorkspace(target) ? route : destinationsForThread[0] ?? 'intake', 0, index, 1)
        }}/>
    : page === 5 && starter ? <ContactsTable key={starter.id} {...tableProps} entries={list}
        grid={starter.grid} personalLayout={undefined} saveLayout={undefined} onGridChange={undefined}
        title={starter.name} description={starter.description} starterEmpty={starter.empty}
        tools={<div className="starter-guide">
            <LockKeyhole size={14}/><b>{route === 'intake' ? 'Starter view' : 'Workflow view'}</b>
            <span>Make a personal copy to change filters and columns.</span>
            <button type="button" onClick={copyStarter}><Plus size={14}/>Save as my view</button>
        </div>}/>
    : page === 5 && selectedQueue && !selectedQueue.custom ? <ContactsTable key={selectedQueue.id} {...tableProps}
        title={selectedQueue.name} workspaceTitle={selectedQueue.name} description={selectedQueue.description}
        entries={list} emptyMessage={selectedQueue.empty}
        tools={<div className="triage-toolbar">
            <button type="button" className="primary" onClick={openManualLead}><Plus size={15}/> Add lead</button>
            {queueDemoUrl && <a href={queueDemoUrl} target="_blank" rel="noopener">Preview with sample contacts <ArrowUpRight size={13}/></a>}
        </div>}
        gridKey={selectedQueue.id} grid={db.contactGrids?.[selectedQueue.id]} onGridChange={grid => {
            db.contactGrids = { ...db.contactGrids, [selectedQueue.id]: grid }
            save()
        }}/>
    : page === 5 ? <SavedContactViews key={route + ':' + (location.viewId === null ? 'create' : 'saved:' + location.viewId)} model={viewModel}
        editRequested={viewToEdit?.route === viewScope && viewToEdit.id === location.viewId}
        onEditHandled={() => setViewToEdit(null)}
        creating={location.viewId === null} onClose={() => navigate(route, 1)}
        onSave={model => {
            if (model.selected === null) {
                removeSavedView(location.viewId)
                return
            }
            storeViews(model)
            if (model.selected !== location.viewId) navigate(route, 5, null, 0, { viewId: model.selected, replace: true })
        }}
        source={selectedQueue?.source} sources={directorySources} people={people} entries={list} channelsByContact={channelsByContact} Table={ContactsTable} tableProps={savedView?.access
            ? { ...tableProps, personalLayout: undefined, saveLayout: undefined,
                panelLayout: tableProps.personalLayout, savePanel: tableProps.saveLayout }
            : tableProps}/>
    : page === 1 ? <ContactsTable key={tableProps.gridKey} {...tableProps} entries={list}/> : page === 3 ? <InquiryBoard key={route} threads={threads} channelNames={channel} Avatar={Avatar}
        onThreadOpen={loadThread} readOnly={Boolean(connection)} setupPrompt={setupPrompt} socialReplyFor={socialReplyFor} inboxStatus={inboxError || db.inboxStatus}
        includesThread={thread => !thread.contactOnly && inWorkspace(thread)} workspace={route} workspaceTitle={workspaceTitle} onSave={save}
        openInInbox={index => navigate(route, 0, index, 2)}
        openContact={index => openContact(index, 'Activity')}
        availablePortals={thread => services.flatMap((title, index) =>
            destinations(thread).includes(String(index)) ? [] : [{ id: String(index), title }])}
        onRoute={(index, portal) => routeInquiry(portal.id, index, true)}
        contacts={existingContacts} onCreateLead={setLeadIndex} onLinkContact={linkContact}/> : <>
    <section className="list"><p className="workspace-label">{workspaceTitle}</p><h1>Inbox <em>{connection ? "HIGHLEVEL" : "DEMO"}</em></h1>{directoryInbox && !list.length && !q && filter === 'All' && <p className="empty-copy">Linked chats will appear here. Find new inquiries in Social Intake.</p>}
{(!directoryInbox || (t && !destinations(t).length)) && setupPrompt}
<label className="search"><Search/><input placeholder="Search people" value={q} onChange={e=>Q(e.target.value)}/></label>
{!page&&<div className="filters">{['All','New',...channel].map((f,i)=>{if(directoryInbox && f==='New') return null;let I=[null,null,Facebook,Instagram,MessageCircle][i];return <button key={f} aria-label={f} title={f} className={filter===f?'active':''} onClick={()=>F(f)}>{I?<I/>:f+(i===1?' '+threads.filter(x=>inWorkspace(x)&&x.id==null).length:'')}</button>})}</div>}
<article>{(inboxError || db.inboxStatus) && <p className="crm-inbox-status" role="status">{inboxError || db.inboxStatus}</p>}{list.map(x=><button key={x.i} className={'thread '+(selectedIndex===x.i?'current':'')} onClick={()=>open(x.i,page?2:1)}><Avatar name={x.name} src={people[x.id]?.avatarUrl} ch={x.ch}/><div><b>{page?people[x.id].name:x.name}</b><span>{page?people[x.id].stage:x.time}</span><p>{page?Object.keys(people[x.id].work).map(j=>services[j]).join(', ')||'No services':x.messages.at(-1)?.[0] || x.snippet || 'Open conversation'}</p></div>{x.id==null&&<u/>}</button>)}{!list.length && (!directoryInbox || q || filter !== 'All') && <p className="empty-copy">{page===1?'No linked contacts here yet.':'No matching conversations.'}</p>}</article></section>
{t ? <><section className="chat"><header><button className="back" onClick={()=>B(0)}><ArrowLeft/></button><Avatar name={t.name} src={p?.avatarUrl} ch={t.ch}/><div><b>{t.name}</b><p>{channel[t.ch]} · {connection ? "HighLevel" : "Luv, Ep"}</p></div><button className="profile" onClick={()=>B(2)}>CRM <ChevronRight/></button></header>
<article key={selectedIndex} ref={el=>{if(el)el.scrollTop=el.scrollHeight}}><center>{t.time ? t.time : 'Conversation history'}</center>{connection && !t.historyLoaded && !inboxError && <ActivitySkeleton variant="messages"/>}{t.messages.map(([msg,out],i)=><div key={i} className={out?'out bubble':'bubble'}>{msg}</div>)}</article>
{connection ? (socialIntake && (!directoryInbox || !destinations(t).length) ? <SocialReplyComposer key={t.key} {...socialReplyFor(t)}/> : <center className="inbox-read-only">Read-only HighLevel preview · Replies are disabled</center>) : <><form onSubmit={e=>{e.preventDefault();if(!draft[selectedIndex]?.trim())return;logChatReply(t,draft[selectedIndex].trim());D({...draft,[selectedIndex]:''});save()}}><input aria-label="Mock reply" placeholder="Write a demo reply…" value={draft[selectedIndex]||''} onChange={e=>D({...draft,[selectedIndex]:e.target.value})}/><button className="primary" aria-label="Send simulated reply"><Send/></button></form><center>Local simulation · No messages leave this device</center></>}</section>
<section className="detail"><header><button className="back" onClick={()=>B(1)}><ArrowLeft/></button><b>{p?'Client profile':'Inquiry details'}</b>{!p&&<Link2/>}</header><article>
<div className="person"><Avatar name={p?.name||t.name} src={p?.avatarUrl}/><h2>{p?.name||t.name}</h2><p>{p?(p.leadCode || 'CRM–10'+(t.id+1))+' · '+channel[t.ch]:'New inquiry · '+channel[t.ch]}</p></div>
{p && <>
    {t.matchedLeadId === p.dbId && connection && <p className="inbox-link-confirmation">Matched by email or phone.</p>}
    {linkedIndex === selectedIndex && <p className="inbox-link-confirmation" role="status">Linked to {p.name}.</p>}
    <button className="open-contact-cta" onClick={() => openContact(selectedIndex, 'Activity')}>
        <Users size={15}/>Open contact record<ArrowUpRight size={15}/>
    </button>
</>}
<div className="routing-box">
    <b>Assigned portals</b>
    <p>{destinations(t).map(destination => services[destination]).join(' · ') || 'Awaiting triage in Social Intake'}</p>
    {destinations(t).length < services.length && <button className="primary wide" onClick={() => M('Route inquiry')}><MoveRight/>Route to portal</button>}
</div>
{!p?<>{t.ambiguousMatch && <p className="inbox-link-confirmation">Multiple contacts have matching details. Choose the correct contact to link.</p>}<button className="wide" onClick={()=>setLeadIndex(selectedIndex)}>Create lead</button><button className="wide" onClick={()=>M('Link existing contact')}>Link existing contact</button></>:<>
<label className="stage">Relationship<select value={p.stage} onChange={e=>{p.stage=e.target.value;if (!connection) logActivity(p,'update','Relationship updated',p.stage);save()}}>{['New lead','Follow up','Qualified','Client','Not a fit'].map(s=><option key={s}>{s}</option>)}</select></label>

{Object.entries(p.work).filter(([j])=>j===route).map(([j,n])=>{let I=icons[j];return <div className="service" key={j} style={{'--c':colors[j]}}><div className="row"><i><I/></i><div><b>{services[j]}</b><p>{teams[j]}</p></div></div><select aria-label={services[j]+' stage'} value={n} onChange={e=>{p.work[j]=+e.target.value;if (!connection) logActivity(p,'update',services[j]+' stage updated',steps[j][e.target.value]);save()}}>{steps[j].map((s,k)=><option value={k} key={s}>{s}</option>)}</select><div className="bars">{steps[j].map((s,k)=><span key={s} style={{background:k<=n?colors[j]:'#e9edf3'}}/>)}</div></div>})}
<div className="title"><b>Activity</b><button onClick={()=>M('Add note')}><NotebookPen/>Note</button></div>{[...p.notes,'First inquiry · '+channel[threads.find(x=>x.id===t.id).ch]].map((x,i)=><p className="note" key={i}>{x}</p>)}
{threads.filter(x=>x.id===t.id).length>1&&threads.map((x,i)=>x.id===t.id&&inWorkspace(x)&&<button className="wide" key={i} onClick={()=>open(i)}>{channel[x.ch]} · {x.name}</button>)}</>}</article></section></> : <section className="chat empty-chat"><Inbox/><p>Select a conversation when one is available.</p></section>}
</>}
{manualLeadOpen && <ManualLeadDialog contacts={people.map((person, id) => ({ ...person, id }))}
    onCreate={addTriageLead} onOpenContact={openTriageContact} onClose={() => setManualLeadOpen(false)}/>}
{leadIndex !== null && <LeadIdentityDialog name={threads[leadIndex].name}
    initialDetails={threads[leadIndex]} contacts={existingContacts}
    onCreate={details => createLead(leadIndex, details)} onLink={contactId => {
        linkContact(contactId, leadIndex)
        setLeadIndex(null)
    }} onClose={() => setLeadIndex(null)}/>}
{modal&&<div className="overlay" onClick={()=>M('')}><div role="dialog" onClick={e=>e.stopPropagation()}><h2>{modal}</h2>{modal==='Route inquiry'?services.map((s,j)=>!destinations(t).includes(String(j))&&<button key={s} className="wide" onClick={()=>routeInquiry(String(j))}>{s} · {teams[j]} <MoveRight/></button>):modal==='Link existing contact'?people.map((x,j)=>people.indexOf(x)===j&&threads.some(z=>z.id===j)&&<button className="wide" key={j} onClick={()=>linkContact(j)}>{x.name}</button>):modal==='Reset demo'?<button className="wide" onClick={()=>{localStorage.removeItem(key);window.location.assign(window.location.pathname)}}>Discard local changes</button>:<form onSubmit={e=>{e.preventDefault();log(e.target.note.value);logActivity(p,'note','Internal note',e.target.note.value);save()}}><input required autoFocus name="note" placeholder="Internal note"/><button>Save</button></form>}<button className="wide" onClick={()=>M('')}>Cancel</button></div></div>}
</main>}
function ContactsTable({
    workspaceTitle, route, entries, people, query, setQuery, onDetails: openDetails, contactActivityUrl, loadActivityEmails, knownActivityEmails,
    listPosition, rememberList, saveProgramNote, personalLayout, saveLayout, panelLayout, savePanel, loadSummaries, organizeScrollKey, organizeScroll,
    title = workspaceTitle + ' contacts', description, tools, starterEmpty, contactChannels, grid: savedGrid = {}, onGridChange, onGroupMove, additionalFields: portalFields = [], fieldAccess, onFieldAccessChange, onCreateField, onEditField, onPreviewType, onDeleteField, onPortalValue, onBulkEdit, onEditServices, emptyMessage = 'Linked contacts will appear here.', hiddenColumns = [],
}) {
    const preferences = personalLayout ?? savedGrid
    const summaries = useSummaryFields(loadSummaries, preferences, people, entries)
    const showPlaceholder = summaries.loading
    const [expandedPrograms, setExpandedPrograms] = useState(listPosition?.expandedPrograms ?? {})
    const [noteTarget, setNoteTarget] = useState(null)
    const [noteSaved, setNoteSaved] = useState(null)
    React.useEffect(() => {
        if (!noteSaved) return
        const timer = setTimeout(() => setNoteSaved(null), 2800)
        return () => clearTimeout(timer)
    }, [noteSaved])
    const pageRef = React.useRef(null)
    const scrollRef = React.useRef(null)
    const restore = React.useRef(listPosition)
    React.useLayoutEffect(() => {
        if (showPlaceholder || !restore.current) return
        const { top, left, pageTop } = restore.current
        scrollRef.current.scrollTo(left, top)
        pageRef.current.scrollTop = pageTop
        restore.current = null
    }, [showPlaceholder])
    function onDetails(...args) {
        const { scrollTop, scrollLeft } = scrollRef.current
        rememberList({ top: scrollTop, left: scrollLeft, pageTop: pageRef.current.scrollTop, query, expandedPrograms })
        openDetails(...args)
    }
    const [now, setNow] = useState(Date.now)
    React.useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 60_000)
        return () => window.clearInterval(timer)
    }, [])
    const stageAlias = portalFields.find(field => field.isStage)?.key
    const additionalFields = [...portalFields.filter(field => !field.isStage), ...summaries.fields]
    const fields = filterFields(channel, services, steps[route], additionalFields)
    const availableKeys = new Set(fields.map(field => field.key))
    const canonical = key => key === stageAlias ? 'stage' : key
    const normalizedRules = (rules, unique = false) => {
        const mapped = rules.map(rule => ({ ...rule, field: canonical(rule.field) }))
            .filter(rule => availableKeys.has(rule.field))
        return unique ? mapped.filter((rule, index) => mapped.findIndex(other => other.field === rule.field) === index) : mapped
    }
    const grid = { ...preferences,
        conditions: normalizedRules(preferences.conditions ?? []),
        sorts: normalizedRules(preferences.sorts ?? [], true),
        columnOrder: (preferences.columnOrder ?? []).map(canonical),
    }
    const required = new Set(['contact', 'stage'])
    const optInKeys = new Set(additionalFields.filter(field => !field.defaultVisible).map(field => field.key))
    const visibleExtra = grid.extraVisible ?? []
    const hidden = [
        ...(grid.hiddenColumns ?? hiddenColumns).filter(key => !required.has(key) && !optInKeys.has(key)),
        ...[...optInKeys].filter(key => !visibleExtra.includes(key)),
    ]
    const rowHeight = grid.rowHeight === 'compact' ? 'compact' : 'expanded'
    const [panel, setPanel] = useState('')
    const [selectedRows, setSelectedRows] = useState([])
    const [bulkOpen, setBulkOpen] = useState(false)
    const [bulkNotice, setBulkNotice] = useState('')
    const [columnMenu, setColumnMenu] = useState(null)
    const [initialFieldEdit, setInitialFieldEdit] = useState(null)
    const [dragColumn, setDragColumn] = useState(null)
    const [columnDrop, setColumnDrop] = useState(null)
    const [dragId, setDragId] = useState(null)
    const [dropTarget, setDropTarget] = useState(null)
    const [dropGroup, setDropGroup] = useState(null)
    const popoverTools = React.useRef(null)
    const menuRef = React.useRef(null)
    const triggerRef = React.useRef(null)

    React.useEffect(() => {
        if (!panel && !columnMenu) return
        function dismiss(event) {
            if (panel && !popoverTools.current?.contains(event.target)) setPanel('')
            if (columnMenu && !menuRef.current?.contains(event.target)) setColumnMenu(null)
        }
        function escape(event) {
            if (event.key !== 'Escape') return
            setPanel('')
            setColumnMenu(null)
            triggerRef.current?.focus()
        }
        document.addEventListener('pointerdown', dismiss)
        document.addEventListener('keydown', escape)
        return () => {
            document.removeEventListener('pointerdown', dismiss)
            document.removeEventListener('keydown', escape)
        }
    }, [panel, columnMenu])
    React.useEffect(() => {
        if (columnMenu) menuRef.current?.querySelector('button')?.focus()
    }, [columnMenu])
    const [resizePreview, setResizePreview] = useState(null)
    const resize = React.useRef(null)
    const [announcement, announce] = useState('')
    const updateGrid = patch => (saveLayout || onGridChange)?.({ ...grid, ...patch })
    const panelSettings = savePanel ? panelLayout ?? {} : grid
    const updatePanel = patch => savePanel ? savePanel({ ...panelSettings, ...patch }) : updateGrid(patch)
    function setFieldVisibility(nextHidden) {
        updateGrid({
            hiddenColumns: nextHidden.filter(key => !required.has(key) && !optInKeys.has(key)),
            extraVisible: [...optInKeys].filter(key => !nextHidden.includes(key)),
        })
    }
    const availableColumns = [
        ['contact', 'Contact', 250], ['relationship', 'Relationship', 155], ['channel', 'Channel', 160],
        ['services', 'Services', 230], ...(steps[route] ? [['stage', 'Portal stage', 168, workspaceTitle]] : []),
        ...additionalFields.map(field => [field.key, field.label, field.width ?? 160, field.group, field]),
    ]
    const columnRank = new Map((grid.columnOrder ?? []).map((key, index) => [key, index]))
    const fieldColumns = availableColumns.slice().sort(([a], [b]) => {
        if (a === 'contact' || b === 'contact') return a === 'contact' ? -1 : 1
        return (columnRank.get(a) ?? Infinity) - (columnRank.get(b) ?? Infinity)
    })
    const visibleFieldColumns = fieldColumns.filter(([key]) => !hidden.includes(key))
    const programToggleKey = visibleFieldColumns.find(column => column[4]?.programRows)?.[0]
    const columns = [['number', '', 58], ...visibleFieldColumns]
    const sorts = grid.sorts ?? []
    const canReorder = !sorts.length
    const headerMinimums = React.useMemo(() => {
        const context = document.createElement('canvas').getContext('2d')
        if (context) context.font = '700 11px -apple-system, BlinkMacSystemFont, Arial, sans-serif'
        return new Map(availableColumns.map(([key, label]) => {
            const characters = [...label]
            const textWidth = context?.measureText(label.toUpperCase()).width ?? characters.length * 8
            const controlSpace = key === 'contact' ? 39 : 55
            const minimum = key === 'contact' ? 184 : 86
            return [key, Math.max(minimum, Math.min(176, Math.ceil(textWidth + characters.length * .5 + controlSpace)))]
        }))
    }, [route, additionalFields.map(field => field.label + ':' + field.key).join('|')])

    function minimumColumnWidth(key) {
        return headerMinimums.get(key) ?? 58
    }
    const clampColumnWidth = (key, value) => Math.max(minimumColumnWidth(key), Math.min(680, value))
    const width = (key, initial) => clampColumnWidth(key, resizePreview?.key === key
        ? resizePreview.width : grid.widths?.[key] ?? initial)
    const minWidth = columns.reduce((sum, [key, , initial]) => sum + width(key, initial), 0) + 150
    const countColumns = columns.length + 1
    const order = grid.order ?? []
    const rank = new Map(order.map((id, i) => [id, i]))
    const ordered = entries.slice().sort((a, b) => (rank.get(a.id) ?? Infinity) - (rank.get(b.id) ?? Infinity))
    const values = new Map(ordered.map(thread => {
        const person = people[thread.id]
        return [thread.id, {
            name: [person.name], email: [person.details?.email], relationship: [person.stage],
            channel: contactChannels?.has(thread.id) ? [...contactChannels.get(thread.id)] : [channel[thread.ch]],
            services: Object.keys(person.work).map(index => services[index]),
            stage: [steps[route]?.[person.work[route]]],
            ...Object.fromEntries(additionalFields.map(field => {
                const value = field.value(person, thread.id)
                return [field.key, Array.isArray(value) ? value : [String(value ?? '')]]
            })),
        }]
    }))
    const displayed = ordered.filter(thread => matchesFilters(values.get(thread.id), grid, fields))
    if (sorts.length) {
        const preciseFields = fields.filter(field => field.sortValue && sorts.some(rule => rule.field === field.key))
        const sortValues = preciseFields.length ? new Map(displayed.map(({ id }) => [id, {
            ...values.get(id),
            ...Object.fromEntries(preciseFields.map(field => [field.key, [field.sortValue(people[id], id)]])),
        }])) : values
        displayed.sort((first, second) => compareContacts(sortValues.get(first.id), sortValues.get(second.id), sorts, fields))
    }

    function showColumnMenu(event, key, label, initial) {
        event.preventDefault()
        const rect = event.currentTarget.getBoundingClientRect()
        const context = event.type === 'contextmenu'
        triggerRef.current = context ? event.currentTarget.querySelector('.column-menu-trigger') : event.currentTarget
        setPanel('')
        setColumnMenu({ key, label, initial, field: fields.find(item => item.key === (key === 'contact' ? 'name' : key)),
            x: Math.max(6, Math.min(context ? event.clientX : rect.left, window.innerWidth - 190)),
            y: Math.max(6, Math.min(context ? event.clientY : rect.bottom + 3, window.innerHeight - 380)) })
    }

    function togglePanel(name, event) {
        triggerRef.current = event.currentTarget
        setColumnMenu(null)
        setInitialFieldEdit(null)
        setPanel(current => current === name ? '' : name)
    }

    const groupFields = fields.filter(field => field.key !== 'email')
    const groupRules = normalizedRules(grid.groupRules ?? (grid.groupBy
        ? [{ field: grid.groupBy, direction: grid.groupDirection ?? 'asc' }]
        : []), true).filter(rule => groupFields.some(field => field.key === rule.field))
    const grouping = groupRules.length > 0
    const writableGroup = field => field === 'stage' || field === 'relationship'
    const canMoveBetweenGroups = groupRules.some(rule => writableGroup(rule.field))
    const choicesFor = field => field === 'stage'
        ? steps[route].map((label, index) => [String(index), label])
        : field === 'relationship' ? relationshipStages.map(label => [label, label]) : []
    const groupFor = (id, field) => {
        if (field === 'stage') return String(people[id].work[route] ?? '')
        if (field === 'relationship') return people[id].stage
        return (values.get(id)?.[field] ?? []).filter(Boolean).slice().sort().join(' · ')
    }

    function buildGroups(rows, depth, parentPath = []) {
        const rule = groupRules[depth]
        if (!rule) return []
        const choices = choicesFor(rule.field)
        const rowsByKey = new Map(depth === 0 ? choices.map(([key]) => [key, []]) : [])
        for (const thread of rows) {
            const key = groupFor(thread.id, rule.field)
            if (!rowsByKey.has(key)) rowsByKey.set(key, [])
            rowsByKey.get(key).push(thread)
        }
        const keys = [...rowsByKey.keys()]
        if (!choices.length) keys.sort((a, b) => compareContacts(
            { [rule.field]: [a] }, { [rule.field]: [b] }, [{ field: rule.field, direction: 'asc' }], fields))
        else {
            const rank = new Map(choices.map(([key], index) => [key, index]))
            keys.sort((a, b) => (rank.get(a) ?? Infinity) - (rank.get(b) ?? Infinity))
        }
        if (rule.direction === 'desc') keys.reverse()
        const labels = new Map(choices)
        return keys.map(key => {
            const label = labels.get(key) ?? (key || (rule.field === 'stage' ? 'No stage' : 'No value'))
            const path = [...parentPath, { field: rule.field, key, label }]
            const id = JSON.stringify(path.map(({ field, key }) => [field, key]))
            const members = rowsByKey.get(key)
            const children = members.length ? buildGroups(members, depth + 1, path) : []
            return { id, depth, path, label, rows: children.length ? [] : members, count: members.length, children,
                collapsed: (grid.groupCollapse?.[id] ?? (depth === 0 ? grid.collapsedGroups?.[rule.field]?.[key] : false)) === true }
        })
    }

    const tree = grouping ? buildGroups(displayed, 0) : []
    function flattenGroups(nodes, includeCollapsed = false) {
        return nodes.flatMap(node => [node, ...(!node.collapsed || includeCollapsed ? flattenGroups(node.children, includeCollapsed) : [])])
    }

    const groups = grouping ? flattenGroups(tree) : [{ id: '', path: [], rows: displayed }]
    const allGroups = flattenGroups(tree, true)
    const groupIndex = new Map(allGroups.map(group => [group.id, group]))

    const visibleIds = groups.flatMap(group => group.collapsed ? [] : group.rows.map(thread => thread.id))
    const visibleSelection = selectedRows.filter(id => visibleIds.includes(id))
    const selectedSet = new Set(visibleSelection)
    const allSelected = visibleIds.length > 0 && visibleSelection.length === visibleIds.length
    const bulkFields = [
        { key: 'relationship', label: 'Relationship status', choices: relationshipStages },
        ...(steps[route] ? [{ key: 'stage', label: 'Portal stage', choices: steps[route] }] : []),
        ...additionalFields.filter(field => field.custom),
    ]

    React.useEffect(() => {
        if (selectedRows.length !== visibleSelection.length) setSelectedRows(visibleSelection)
    }, [selectedRows, visibleIds.join(',')])

    function selectRows(ids) {
        setSelectedRows(ids)
        setBulkNotice('')
    }

    function applyBulk(key, operation, value) {
        const result = onBulkEdit(visibleSelection, key, operation, value)
        if (result.error) return result.error
        setBulkOpen(false)
        setSelectedRows([])
        setBulkNotice(result.count ? 'Updated ' + result.count + ' ' + (result.count === 1 ? 'contact.' : 'contacts.') : 'No values changed.')
        return ''
    }

    function setGroupsCollapsed(changes) {
        updateGrid({ groupCollapse: { ...grid.groupCollapse, ...changes } })
    }

    function clearDrag() {
        setDragId(null)
        setDropTarget(null)
        setDropGroup(null)
    }

    function changesToGroup(id, group) {
        if (id == null || !group?.path.length) return null
        const changes = group.path.filter(item => groupFor(id, item.field) !== item.key)
        return changes.every(item => writableGroup(item.field) && item.key) ? changes : null
    }

    function moveToGroup(id, group) {
        const changes = changesToGroup(id, group)
        if (changes?.length && onGroupMove(id, changes)) {
            announce(people[id].name + ' moved to ' + group.path.map(item => item.label).join(' / '))
        }
        clearDrag()
    }

    function moveRow(source, target, after = false) {
        if (source === target || source == null) return
        const ids = [...new Set([...ordered.map(row => row.id), ...order])].filter(id => id !== source)
        const index = ids.indexOf(target)
        if (index < 0) return
        ids.splice(index + Number(after), 0, source)
        updateGrid({ order: ids })
        announce(people[source].name + ' moved ' + (after ? 'after ' : 'before ') + people[target].name)
    }

    function finishColumnDrag() {
        setDragColumn(null)
        setColumnDrop(null)
    }

    function moveColumn(from, target, after) {
        if (!from || from === target || from === 'contact' || target === 'contact') return
        const keys = fieldColumns.map(([key]) => key).filter(key => key !== from)
        const targetIndex = keys.indexOf(target)
        if (targetIndex === -1) return
        keys.splice(targetIndex + Number(after), 0, from)
        updateGrid({ columnOrder: keys })
        const columnLabel = key => fieldColumns.find(([id]) => id === key)?.[1]
        announce(columnLabel(from) + ' moved ' + (after ? 'after ' : 'before ') + columnLabel(target))
    }

    function adjacentColumn(key, offset) {
        if (key === 'contact') return null
        const target = visibleFieldColumns[visibleFieldColumns.findIndex(([value]) => value === key) + offset]?.[0]
        return target === 'contact' ? null : target
    }

    function renderContactCell(key, thread, person) {
        if (key === 'contact') {
            return <th key={key} scope="row" className="grid-frozen-contact"><div className="contact-identity">
                <Avatar name={person.name} src={person.avatarUrl}/><div><button className="contact-name" onClick={() => onDetails(thread.i)}>{person.name}</button><p>{person.leadCode || 'CRM–10' + (thread.id + 1)}</p></div>
            </div></th>
        }

        let content
        switch (key) {
            case 'relationship':
                content = <PortalFieldCell floating person={person} field={{
                    label: 'Relationship',
                    value: contact => contact.stage,
                    options: relationshipStages.map(stage => [stage, stage]),
                }} onChange={value => {
                    if (!onGroupMove(thread.id, [{ field: 'relationship', key: value }])) return 'Unable to change the relationship.'
                }} renderValue={value => <span className="contact-status">{value}</span>}/>
                break
            case 'channel':
                content = contactChannels?.has(thread.id) ? [...contactChannels.get(thread.id)].join(' · ') : channel[thread.ch] ?? '—'
                break
            case 'services':
                content = <PortalFieldCell field={{
                    label: 'Services', type: 'multi-select', choices: services,
                    value: item => Object.keys(item.work).map(service => services[service]),
                    lockedChoices: person.requiredServices?.map(service => services[service]),
                }} person={person} floating onChange={value => onEditServices(thread.id, value)}
                    renderValue={values => <span className="contact-services">
                        {values.map(service => <span key={service}>{service}</span>)}
                        {!values.length && '—'}
                    </span>}/>
                break
            case 'stage': {
                const stageLabel = steps[route][person.work[route]] ?? '—'
                content = <PortalFieldCell floating person={person} field={{
                    label: 'Portal stage',
                    value: contact => String(contact.work[route] ?? ''),
                    options: steps[route].map((stage, index) => [String(index), stage]),
                }} onChange={person.work[route] == null ? undefined : value => {
                    if (!onGroupMove(thread.id, [{ field: 'stage', key: value }])) return 'Unable to change the portal stage.'
                }} renderValue={() => <span>{stageLabel}</span>}/>
                break
            }
            default: {
                const field = additionalFields.find(item => item.key === key)
                if (field?.programRows) {
                    const programs = field.programRows(person)
                    if (!programs.length) {
                        content = '—'
                        break
                    }
                    const compact = rowHeight === 'compact'
                    const expanded = !!expandedPrograms[person.dbId]
                    const shown = compact && !expanded ? programs.slice(0, 1) : programs
                    const column = key.slice('shared.'.length)
                    const toggle = compact && programs.length > 1 && key === programToggleKey
                    content = <div className="program-cell">
                        {column === 'programNotes' && saveProgramNote
                            ? <ProgramNoteCells programs={shown} onOpen={program => setNoteTarget({ person, program })}/>
                            : <button type="button" className="summary-tab-link program-stack"
                                aria-label={field.label + ': ' + shown.map(item => item[column]).join(', ') + ' · Open Proposals & agreements for ' + person.name}
                                onClick={() => onDetails(thread.i, field.tab)}>
                                {shown.map(program => <span key={program.id} title={program[column] || '—'}>
                                    <span data-verification={column === 'verificationStatus' ? program[column] : undefined}>
                                        {program[column] || '—'}
                                    </span>
                                </span>)}
                            </button>}
                        {toggle && <button type="button" className="program-count" aria-expanded={expanded}
                            aria-label={(expanded ? 'Collapse programs for ' : 'Show all programs for ') + person.name}
                            title={expanded ? 'Collapse programs' : programs.slice(1).map(item => item.proposedPrograms).join(' · ')}
                            onClick={() => setExpandedPrograms(current => ({...current, [person.dbId]: !expanded}))}>
                            {expanded ? '−' : '+' + (programs.length - 1)}
                        </button>}
                    </div>
                    break
                }
                if (field?.tab) {
                    const value = field.value(person, thread.id)
                    const destination = field.tab === 'Files' ? 'Documents' : field.tab === 'Proposals' ? 'Proposals & agreements' : 'Payments'
                    const label = value || (route === '0' && key === 'shared.proposalStatus' && !summaries.error ? 'Open proposals' : '')
                    content = label ? <button type="button" className="summary-tab-link"
                        aria-label={field.label + ': ' + label + ' · Open ' + destination + ' for ' + person.name}
                        title={label + ' · Open ' + destination + ' for ' + person.name}
                        onClick={() => onDetails(thread.i, field.tab, null, field.documentStatus)}>{label}</button> : '—'
                    break
                }
                if (field?.activity) {
                    const { activity, recent, activityCount } = field.activity(thread.id)
                    content = activity ? <LastActivityLink key={activity.id ?? 'last-activity'} entry={activity} recent={recent} activityCount={activityCount} now={now} contactId={person.dbId}
                        loadEmails={knownActivityEmails[person.dbId] ? loadActivityEmails : undefined}
                        onOpen={id => onDetails(thread.i, 'Activity', id)} allActivityHref={() => contactActivityUrl(thread.i)}/> : '—'
                    break
                }
                content = field ? (field.key.startsWith('shared.')
                    ? field.value(person, thread.id) || '—'
                    : <PortalFieldCell field={field} person={person}
                        onChange={value => onPortalValue(thread.id, field, value)}/>) : '—'
            }
        }
        return <td key={key}>{content}</td>
    }

    function saveWidth(key, size) {
        updateGrid({ widths: { ...grid.widths, [key]: clampColumnWidth(key, size) } })
    }

    return <section ref={pageRef} className="contacts-page" aria-labelledby="contacts-title">
        {noteTarget && <ProgramNoteDialog {...noteTarget} onClose={() => setNoteTarget(null)} onSave={async note => {
            const { person, program } = noteTarget
            const result = await saveProgramNote(person.dbId, program.id, note)
            summaries.updateProgramNotes(person.dbId, program.id, result)
            setNoteTarget(null)
            setNoteSaved(program)
        }}/>}
        {noteSaved && <div className="contact-file-toast" role="status"><div className="contact-file-toast-message">
            <strong>Program note saved</strong><span>{noteSaved.proposedPrograms}</span>
        </div></div>}
        <div className="contacts-heading">
            <div>
                <h1 id="contacts-title">{title}</h1>
                {summaries.error && <p role="alert">Related fields unavailable. <button onClick={summaries.reload}>Retry</button></p>}
                {description && <p className="saved-view-description">{description}</p>}
                <p>{showPlaceholder ? 'Loading contacts…' : <>{displayed.length} {displayed.length === 1 ? 'contact' : 'contacts'}</>}</p>
            </div>
            <label className="search contacts-search"><Search/>
                <input aria-label="Search contacts" placeholder="Search contacts" value={query}
                    onChange={event => setQuery(event.target.value)}/>
            </label>
        </div>
        {tools}
        {onGridChange && <div className="contact-grid-tools">
            <div className="contact-popover-tools" ref={popoverTools}>
                <div className="contact-filter-anchor">
                    <button aria-expanded={panel === 'filter'} aria-haspopup="dialog" onClick={event => togglePanel('filter', event)}>
                        <ListFilter size={14}/>Filter {activeConditions(grid.conditions).length > 0 && <span>{activeConditions(grid.conditions).length}</span>}
                    </button>
                    {panel === 'filter' && <ContactFilters fields={fields} grid={grid} update={updateGrid} onClose={() => setPanel('')}/>}
                </div>
                <div className="contact-filter-anchor">
                    <button aria-expanded={panel === 'group'} aria-haspopup="dialog" onClick={event => togglePanel('group', event)}>
                        <ChevronsUpDown size={14}/>Group {groupRules.length > 0 && <span>{groupRules.length}</span>}
                    </button>
                    {panel === 'group' && <ContactGroup fields={groupFields} rules={groupRules} groupCount={allGroups.length}
                        onChange={rules => updateGrid({ groupRules: rules })}
                        onCollapse={collapsed => setGroupsCollapsed(Object.fromEntries(allGroups.map(group => [group.id, collapsed])))}
                        onClose={() => setPanel('')}/>}
                </div>
                <div className="contact-filter-anchor">
                    <button aria-expanded={panel === 'sort'} aria-haspopup="dialog" onClick={event => togglePanel('sort', event)}>
                        <ArrowDownUp size={14}/>Sort {sorts.length > 0 && <span>{sorts.length}</span>}
                    </button>
                    {panel === 'sort' && <ContactSort fields={fields} sorts={sorts} update={rules => updateGrid({ sorts: rules })} onClose={() => setPanel('')}/>}
                </div>
                <div className="contact-filter-anchor">
                    <button aria-expanded={panel === 'fields'} aria-haspopup="dialog" onClick={event => togglePanel('fields', event)}>
                        <Eye size={14}/>Manage fields
                    </button>
                    {panel === 'fields' && <ManageContactFields organizeScroll={organizeScroll} organizeScrollKey={organizeScrollKey} openGroup={panelSettings.openFieldCategory}
                        onGroupChange={openFieldCategory => updatePanel({ openFieldCategory })}
                        organizeFields={panelSettings.organizeFields} onModeChange={organizeFields => updatePanel({ organizeFields })}
                        moveColumn={moveColumn} personal={Boolean(saveLayout)} columns={fieldColumns} hidden={hidden}
                        workspace={workspaceTitle} initialEdit={initialFieldEdit} required={required} fieldAccess={fieldAccess} onFieldAccessChange={onFieldAccessChange}
                        onCreateField={fieldAccess === 'admin' ? field => {
                            onCreateField(field)
                            updateGrid({ extraVisible: [...visibleExtra, field.key] })
                        } : undefined}
                        onEditField={fieldAccess === 'admin' ? onEditField : undefined}
                        onPreviewType={onPreviewType}
                        onDeleteField={fieldAccess === 'admin' ? onDeleteField : undefined}
                        update={setFieldVisibility} onClose={() => setPanel('')}/>}
                </div>
                <div className="contact-filter-anchor">
                    <button aria-expanded={panel === 'row-height'} aria-haspopup="dialog"
                        title={'Current row height: ' + (rowHeight === 'compact' ? 'Compact' : 'Expand to fit')}
                        onClick={event => togglePanel('row-height', event)}>
                        <MoveVertical size={14}/>Row height
                    </button>
                    {panel === 'row-height' && <div className="contact-filters row-height-panel"
                        role="dialog" aria-label="Row height">
                        <div className="contact-filter-heading"><b>Row height</b></div>
                        {[['compact', 'Compact', 'One line per cell'], ['expanded', 'Expand to fit', 'Wrap text and grow rows']]
                            .map(([value, label, description]) => <button key={value} aria-pressed={rowHeight === value}
                                onClick={() => {
                                    setExpandedPrograms({})
                                    updateGrid({ rowHeight: value })
                                    setPanel('')
                                    triggerRef.current?.focus()
                                }}>
                                <span><b>{label}</b><small>{description}</small></span>
                                {rowHeight === value && <Check size={14}/>}
                            </button>)}
                    </div>}
                </div>
            </div>
            {canReorder && !!order.length && <button onClick={() => updateGrid({ order: [] })}>Reset row order</button>}
            {!!grid.columnOrder?.length && <button onClick={() => updateGrid({ columnOrder: [] })}>Reset field order</button>}
            <span className="grid-hint" title="Drag a header to reorder fields. Drag the right edge to resize.">{canMoveBetweenGroups ? 'Drag a row to a group to update its stage' : canReorder ? 'Drag rows to reorder' : 'Clear sorting to reorder rows'}</span>
        </div>}
        {visibleSelection.length > 0 && <div className="contact-bulk-bar">
            <b>{visibleSelection.length} selected</b>
            <button className="primary" onClick={() => setBulkOpen(true)}><Pencil size={14}/>Bulk edit</button>
            <button onClick={() => selectRows([])}>Clear selection</button>
        </div>}
        {bulkNotice && <p role="status" className="contact-bulk-notice">{bulkNotice}</p>}
        {bulkOpen && visibleSelection.length > 0 && <BulkContactEdit count={visibleSelection.length}
            fields={bulkFields} onApply={applyBulk} onClose={() => setBulkOpen(false)}/>}
        <span className="sr-only" role="status">{announcement}</span>
        <div ref={scrollRef} className="contacts-scroll" tabIndex={0} role="region" aria-label="Contact details">
            {showPlaceholder && <span className="sr-only" role="status">Loading contacts</span>}
            <table className="contacts-table contact-grid" aria-busy={showPlaceholder} data-row-height={rowHeight} aria-label={workspaceTitle === allContacts.name ? workspaceTitle : workspaceTitle + ' contacts'} style={{ minWidth }}>
                <colgroup>{columns.map(([key, , initial]) => <col key={key} style={{ width: width(key, initial) }}/>)}
                    <col/>
                </colgroup>
                <thead><tr>
                    {columns.map(([key, label, initial]) => <th key={key} scope="col" aria-label={label || "Row number and order"}
                        className={[
                            key === 'number' ? 'grid-frozen-number' : key === 'contact' ? 'grid-frozen-contact' : '',
                            columnDrop?.key === key ? (columnDrop.after ? 'column-drop-after' : 'column-drop-before') : '',
                        ].filter(Boolean).join(' ')}
                        onDragOver={event => {
                            if (!label || key === 'contact' || !dragColumn || dragColumn === key) return
                            event.preventDefault()
                            const rect = event.currentTarget.getBoundingClientRect()
                            setColumnDrop({ key, after: event.clientX > rect.left + rect.width / 2 })
                        }}
                        onDragLeave={event => {
                            if (!event.currentTarget.contains(event.relatedTarget)) setColumnDrop(current => current?.key === key ? null : current)
                        }}
                        onDrop={event => {
                            if (!label || key === 'contact' || !dragColumn || dragColumn === key) return
                            event.preventDefault()
                            const rect = event.currentTarget.getBoundingClientRect()
                            moveColumn(dragColumn, key, event.clientX > rect.left + rect.width / 2)
                            finishColumnDrag()
                        }}
                        aria-sort={sorts[0]?.field === (key === 'contact' ? 'name' : key) ?
                            (sorts[0].direction === 'asc' ? 'ascending' : 'descending') : undefined}
                        onContextMenu={label && onGridChange ? event => showColumnMenu(event, key, label, initial) : undefined}>
                        {label && key !== 'contact' && onGridChange ? <span className="column-drag-label" draggable tabIndex={0} role="button"
                            aria-label={'Reorder ' + label + ' column'} title={label + ' · Drag to reorder or use Left and Right arrow keys'}
                            onDragStart={event => {
                                event.dataTransfer.effectAllowed = 'move'
                                event.dataTransfer.setData('text/plain', key)
                                setDragColumn(key)
                            }}
                            onDragEnd={finishColumnDrag}
                            onKeyDown={event => {
                                const offset = event.key === 'ArrowLeft' ? -1 : event.key === 'ArrowRight' ? 1 : 0
                                if (!offset) return
                                event.preventDefault()
                                const target = adjacentColumn(key, offset)
                                if (target) moveColumn(key, target, offset > 0)
                            }}><GripVertical size={12}/><span>{label}</span></span>
                            : label || <input type="checkbox" className="grid-select-all" aria-label="Select all visible contacts"
                                checked={allSelected} disabled={showPlaceholder || !visibleIds.length}
                                ref={input => { if (input) input.indeterminate = !allSelected && selectedSet.size > 0 }}
                                onChange={event => selectRows(event.target.checked ? visibleIds : [])}/>}
                        {label && onGridChange && <button className="column-menu-trigger" aria-label={label + ' field menu'}
                            aria-haspopup="menu" aria-expanded={columnMenu?.key === key}
                            onClick={event => showColumnMenu(event, key, label, initial)}><ChevronDown size={13}/></button>}
                        {label && onGridChange && <span className="column-resizer" role="separator" aria-orientation="vertical"
                            tabIndex={0} aria-label={'Resize ' + label} aria-valuemin={minimumColumnWidth(key)} aria-valuemax={680}
                            aria-valuenow={width(key, initial)} title="Drag to resize. Double-click to reset."
                            onDoubleClick={() => saveWidth(key, initial)}
                            onKeyDown={event => {
                                if (!['ArrowLeft', 'ArrowRight'].includes(event.key)) return
                                event.preventDefault()
                                saveWidth(key, width(key, initial) + (event.key === 'ArrowRight' ? 12 : -12))
                            }}
                            onPointerDown={event => {
                                if (event.button !== 0) return
                                const startWidth = event.currentTarget.parentElement.getBoundingClientRect().width
                                resize.current = { x: event.clientX, width: startWidth }
                                event.currentTarget.setPointerCapture(event.pointerId)
                            }}
                            onPointerMove={event => {
                                if (!resize.current) return
                                setResizePreview({ key, width: clampColumnWidth(key, Math.round(resize.current.width + event.clientX - resize.current.x)) })
                            }}
                            onPointerUp={event => {
                                if (!resize.current) return
                                const delta = event.clientX - resize.current.x
                                if (delta) saveWidth(key, Math.round(resize.current.width + delta))
                                resize.current = null
                                setResizePreview(null)
                            }}
                            onPointerCancel={() => { resize.current = null; setResizePreview(null) }}/>}
                    </th>)}
                    <th scope="col"><span className="sr-only">Actions</span></th>
                </tr></thead>
                {showPlaceholder ? <tbody className="contact-grid-skeleton" aria-hidden="true">
                    {Array.from({ length: 5 }, (_, row) => <tr key={row}>
                        {columns.map(([key], column) => <td key={key} className={
                            key === 'number' ? 'grid-frozen-number' : key === 'contact' ? 'grid-frozen-contact' : undefined
                        }>
                            <div className="contact-grid-placeholder">
                                {key === 'contact' && <span className="crm-shimmer contact-placeholder-avatar"/>}
                                <span className="crm-shimmer" style={{ width: key === 'number' ? 14 : (row + column) % 3 === 0 ? '58%' : '76%' }}/>
                            </div>
                        </td>)}
                        <td><div className="contact-grid-placeholder contact-placeholder-action"><span className="crm-shimmer"/></div></td>
                    </tr>)}
                </tbody> : groups.map(group => <tbody key={group.id} aria-label={grouping ? group.path.map(item => item.label).join(' / ') + ' group' : undefined}>
                    {grouping && <tr className={'contact-group-row' + (dropGroup === group.id ? ' group-drop-active' : '')}
                        onDragOver={event => {
                            if (!changesToGroup(dragId, group)?.length) return
                            event.preventDefault()
                            setDropTarget(null)
                            setDropGroup(group.id)
                        }}
                        onDragLeave={event => {
                            if (!event.currentTarget.contains(event.relatedTarget)) setDropGroup(null)
                        }}
                        onDrop={event => {
                            if (!changesToGroup(dragId, group)?.length) return
                            event.preventDefault()
                            moveToGroup(dragId, group)
                        }}>
                        <th scope="rowgroup" colSpan={countColumns}>
                            <button className="contact-group-toggle" aria-expanded={!group.collapsed} style={{ paddingLeft: 5 + group.depth * 18 }}
                                onClick={() => setGroupsCollapsed({ [group.id]: !group.collapsed })}>
                                <ChevronRight size={15}/><b>{group.label}</b><span>{group.count}</span>
                            </button>
                        </th>
                    </tr>}
                    {!group.collapsed && group.rows.map((thread, index) => {
                        const person = people[thread.id]
                        return <tr key={thread.id} className={[
                            selectedSet.has(thread.id) ? 'contact-row-selected' : '',
                            dropTarget?.id === thread.id ? (dropTarget.after ? 'row-drop-after' : 'row-drop-before') : '',
                        ].filter(Boolean).join(' ')}
                            onDragOver={event => {
                                if (dragId == null || dragId === thread.id) return
                                const changes = grouping ? changesToGroup(dragId, group) : []
                                if (!changes || (!canReorder && !changes.length)) return
                                event.preventDefault()
                                const rect = event.currentTarget.getBoundingClientRect()
                                setDropGroup(null)
                                setDropTarget({ id: thread.id, after: event.clientY > rect.top + rect.height / 2 })
                            }}
                            onDrop={event => {
                                if (dragId == null) return
                                event.preventDefault()
                                if (grouping && changesToGroup(dragId, group)?.length) {
                                    moveToGroup(dragId, group)
                                    return
                                }
                                if (canReorder) moveRow(dragId, thread.id, dropTarget?.after ?? false)
                                clearDrag()
                            }}>
                            <td className="grid-row-number grid-frozen-number">
                                {onGridChange && (canReorder || canMoveBetweenGroups) && <button className="row-grip" draggable aria-label={'Reorder ' + person.name}
                                    title="Drag row. With focus, use the Up and Down keys."
                                    onDragStart={event => {
                                        event.dataTransfer.effectAllowed = 'move'
                                        event.dataTransfer.setData('text/plain', String(thread.id))
                                        setDragId(thread.id)
                                    }}
                                    onDragEnd={clearDrag}
                                    onKeyDown={event => {
                                        const offset = event.key === 'ArrowDown' ? 1 : event.key === 'ArrowUp' ? -1 : 0
                                        if (!offset || !canReorder) return
                                        event.preventDefault()
                                        const target = group.rows[index + offset]
                                        if (target) moveRow(thread.id, target.id, offset > 0)
                                    }}><GripVertical size={14}/></button>}
                                <label className="grid-row-select">
                                    <input type="checkbox" aria-label={'Select ' + person.name} checked={selectedSet.has(thread.id)}
                                        onChange={event => selectRows(event.target.checked
                                            ? [...visibleSelection, thread.id] : visibleSelection.filter(id => id !== thread.id))}/>
                                    <span aria-hidden="true">{index + 1}</span>
                                </label>
                            </td>
                            {visibleFieldColumns.map(([key]) => renderContactCell(key, thread, person))}
                            <td><div className="contact-row-actions">
                                {canMoveBetweenGroups && onGroupMove && <label className="group-move-menu" title="Move to group">
                                    <MoveVertical size={14}/>
                                    <select aria-label={'Move ' + person.name + ' to group'} value={group.id}
                                        onChange={event => moveToGroup(thread.id, groupIndex.get(event.target.value))}>
                                        <option value={group.id}>{group.path.map(item => item.label).join(' / ')}</option>
                                        {allGroups.filter(target => changesToGroup(thread.id, target)?.length).map(target =>
                                            <option key={target.id} value={target.id}>{target.path.map(item => item.label).join(' / ')}</option>)}
                                    </select>
                                </label>}
                                <button className="contact-action" onClick={() => onDetails(thread.i)}
                                    aria-label={'Open contact details for ' + person.name}>Open contact details <ArrowUpRight/></button>
                            </div></td>
                        </tr>
                    })}
                    {grouping && !group.collapsed && !group.count && <tr><td colSpan={countColumns} className="group-empty">No contacts in this group</td></tr>}
                    {!grouping && !displayed.length && <tr><td colSpan={countColumns} className="contacts-empty">
                        {summaries.error ? 'Unable to check related records.' : !query && starterEmpty ? starterEmpty :
                            query || activeConditions(grid.conditions).length ? 'No contacts match the current filters.' : emptyMessage}
                    </td></tr>}
                </tbody>)}
                {!showPlaceholder && !groups.length && <tbody><tr><td colSpan={countColumns} className="contacts-empty">No contacts match this view.</td></tr></tbody>}
            </table>
        </div>
        {columnMenu && <div className="contact-column-menu" ref={menuRef} role="menu" aria-label={columnMenu.label + ' actions'}
            style={{ left: columnMenu.x, top: columnMenu.y }}
            onKeyDown={event => {
                const buttons = [...event.currentTarget.querySelectorAll('button:not(:disabled)')]
                const index = buttons.indexOf(document.activeElement)
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault()
                    const offset = event.key === 'ArrowDown' ? 1 : -1
                    buttons[(index + offset + buttons.length) % buttons.length]?.focus()
                }
            }}>
            {columnMenu.field?.custom && fieldAccess === 'admin' && <button role="menuitem" onClick={() => {
                setInitialFieldEdit(columnMenu.key)
                setColumnMenu(null)
                setPanel('fields')
                triggerRef.current = popoverTools.current?.querySelector('[aria-haspopup="dialog"]:last-child')
            }}><Pencil size={15}/>Edit custom field</button>}
            {['asc', 'desc'].map(direction => <button key={direction} role="menuitem" onClick={() => {
                updateGrid({ sorts: [{ field: columnMenu.field.key, direction }, ...sorts.filter(rule => rule.field !== columnMenu.field.key)] })
                setColumnMenu(null)
            }}>{direction === 'asc' ? <ArrowDownAZ size={15}/> : <ArrowUpZA size={15}/>}
                {columnMenu.field.sortLabels ? 'Sort ' + columnMenu.field.sortLabels[direction].toLowerCase()
                    : direction === 'asc' ? 'Sort ascending' : 'Sort descending'}</button>)}
            <button role="menuitem" onClick={() => {
                const condition = newCondition(columnMenu.field)
                updateGrid({ conditions: [...(grid.conditions ?? []), condition] })
                setColumnMenu(null)
                setPanel('filter')
                triggerRef.current = popoverTools.current?.querySelector('button')
            }}><ListFilter size={15}/>Filter by this field</button>
            <button role="menuitem" onClick={() => {
                const field = columnMenu.field.key
                const grouped = groupRules.some(rule => rule.field === field)
                updateGrid({ groupRules: grouped ? groupRules.filter(rule => rule.field !== field)
                    : [...groupRules, { field, direction: 'asc' }] })
                setColumnMenu(null)
            }}><ChevronsUpDown size={15}/>{groupRules.some(rule => rule.field === columnMenu.field.key) ? 'Remove grouping' : 'Group by this field'}</button>
            <button role="menuitem" onClick={() => {
                saveWidth(columnMenu.key, columnMenu.initial)
                setColumnMenu(null)
            }}><MoveVertical size={15}/>Reset column width</button>
            {[-1, 1].map(offset => {
                const target = adjacentColumn(columnMenu.key, offset)
                return <button key={offset} role="menuitem" disabled={!target} onClick={() => {
                    if (!target) return
                    moveColumn(columnMenu.key, target, offset > 0)
                    setColumnMenu(null)
                }}>{offset < 0 ? <ArrowLeft size={15}/> : <ArrowRight size={15}/>}
                    {offset < 0 ? 'Move field left' : 'Move field right'}</button>
            })}
            {!required.has(columnMenu.key) && <button role="menuitem" onClick={() => {
                setFieldVisibility([...hidden, columnMenu.key])
                setColumnMenu(null)
            }}><Eye size={15}/>Hide field</button>}
        </div>}
    </section>
}

const root = createRoot(crmRoot)
if (crmRoot.dataset.mode === 'connected') {
    root.render(<CrmStartupSkeleton/>)
    connectCrm().then(connection => {
        steps = connection.stages
        root.render(<App connection={connection}/>)
    }).catch(error => root.render(<div className="crm-startup" role="alert">
        <h1>Unified CRM could not connect</h1>
        <p>{error.message}</p>
        <button onClick={() => window.location.reload()}>Try again</button>
        <a href={adminHome}>Back to Admin</a>
    </div>))
} else root.render(<App/>)
