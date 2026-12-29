import { ActivityProgramNote } from './program-notes'
import { ContactPayments, outstandingLabel } from './contact-payments'
import { ContactProposals } from './contact-proposals'
import { ContactDocuments } from './contact-documents'
import { FloatingHelp } from './floating-help'
import {ActivitySkeleton} from './loading-skeleton'
import React, { useEffect, useId, useLayoutEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { PortalContactFields } from './custom-fields'
import { CancelMeeting, ContactEngagement } from './contact-engagement'
import { ContactActivity, EmailComposer, stamp } from './contact-activity'
import { FilePreviewDialog } from './file-preview-dialog'
import { ContactFileUpload } from './contact-file-upload'
import { ContactFileRow } from './contact-file-row'
import { LoadingProfile, PersonalInformation, useProfileRecord } from './contact-assessment'
import { AssessmentWorkspace, EducationWorkspace } from './contact-pathway-details'
import { EducationPathway, EducationPathwayPreview } from './education-pathway-preview'
import { logActivity, logChatReply } from './timeline'
import { QuickReply } from './inquiry-board'
import {
    ArrowLeft, ArrowUpRight, CalendarDays, CheckCircle2, ChevronDown, ChevronRight, ClipboardList,
    FileText, GraduationCap, IdCard, LockKeyhole, Mail, Maximize2, MessageCircle, NotebookPen, Phone, Plus, Search, ListFilter, ArrowDownUp, Unlink, Wallet, X,
} from 'lucide-react'

const lifecycle = ['New lead', 'Follow up', 'Qualified', 'Client', 'Not a fit']
const tabs = ['Overview', 'Activity', 'Tasks', 'Files', 'Proposals', 'Payments']

function sampleRecords(person, names) {
    const files = []
    const invoices = []
    if (person.work[0] >= 1) files.push({ name: 'Study proposal', service: names[0], status: 'Prepared' })
    if (person.work[0] >= 3) files.push({ name: 'Offer of place', service: names[0], status: 'Received' })
    if (person.work[1] >= 2) {
        files.push({ name: 'Consultancy agreement', service: names[1], status: 'Signed' })
        invoices.push({ name: 'Immigration service fee', service: names[1], amount: 450, status: person.work[1] >= 3 ? 'Paid' : 'Due' })
    }
    if (person.work[2] >= 1) invoices.push({ name: 'English review package', service: names[2], amount: 140, status: 'Paid' })
    if (person.work[3] >= 2) files.push({ name: 'Tenancy agreement', service: names[3], status: 'Prepared' })
    return { files, invoices }
}

export function ContactRecord({
    account, onEmailActivity, activityId, documentStatus, onDocumentStatusChange,
    person, id, threads, selectedIndex, channels, services, steps, teams, icons, colors,
    workspace, workspaceKey, connected, connection, sharedActivity, portalFields, onSavePortalFields, Avatar, onBack, onConversation, onSave, onProfileRefresh, emailOwner, tab: requestedTab = 'Overview', onTabChange, portalOptions, onPortalChange, availablePortals, onAddPortal, onUnlinkService, backLabel = 'Contacts',
}) {
    const setTab = onTabChange
    const personalRequested = requestedTab === 'Personal information'
    const assessmentRequested = requestedTab === 'Assessment'
    const educationRequested = requestedTab === 'Education pathway'
    const showProposals = connected && connection.db.canAccessContactProfile
    const unavailable = requestedTab === 'Proposals' && !showProposals
    const tab = unavailable || personalRequested || assessmentRequested || educationRequested ? 'Overview' : requestedTab
    const requestedSection = personalRequested ? 'personal' : assessmentRequested ? 'assessment' : null
    const [educationActivityTarget, setEducationActivityTarget] = useState(null)
    const [openProfileSection, setOpenProfileSection] = useState(requestedSection ?? 'shared')
    const sharedPanelId = useId()
    useEffect(() => {
        if (requestedSection) setOpenProfileSection(requestedSection)
    }, [requestedSection])

    function toggleProfileSection(section) {
        setOpenProfileSection(current => current === section ? null : section)
    }

    const canAccessProfile = !connected || connection.db.canAccessContactProfile
    const isEducation = workspaceKey === '0'
    const educationFields = isEducation ? portalFields.filter(field => field.custom || field.sourceKey === 'intake') : []
    const recordScroller = useRef(null)
    const scroll = useRef({ previous: 0, travel: 0 })
    const [tabsHidden, setTabsHidden] = useState(false)
    const [addPortalOpen, setAddPortalOpen] = useState(false)
    const [serviceToUnlink, setServiceToUnlink] = useState(null)
    const [fileToPreview, setFileToPreview] = useState(null)
    const [successToast, setSuccessToast] = useState(null)
    useEffect(() => {
        if (!successToast) return
        const timer = window.setTimeout(() => setSuccessToast(null), 6000)
        return () => window.clearTimeout(timer)
    }, [successToast])
    const [noteAnchor, setNoteAnchor] = useState(null)
    const [draft, setDraft] = useState('')
    const [composer, setComposer] = useState(null)
    const [engagement, setEngagement] = useState(null)
    const [programNote, setProgramNote] = useState(null)
    const [activityVersion, setActivityVersion] = useState(0)
    const [pathwayRevision, setPathwayRevision] = useState(0)
    const [rescheduleTarget, setRescheduleTarget] = useState(null)
    const [cancelTarget, setCancelTarget] = useState(null)
    const upcomingMeetings = (person.timeline ?? [])
        .filter(event => event.kind === 'meeting' && !event.cancelledAt)
        .map(event => ({ original: event, current: event.currentMeeting ?? event }))
        .filter(({ current }) => Date.parse(current.when) > Date.now())
        .sort((a, b) => Date.parse(a.current.when) - Date.parse(b.current.when))

    function rescheduleMeeting(changes) {
        const previous = rescheduleTarget.current
        rescheduleTarget.original.currentMeeting = changes
        const moved = previous.when !== changes.when
        logActivity(person, 'meeting-change', moved ? 'Meeting rescheduled' : 'Meeting updated',
            changes.title + ' · ' + (moved ? stamp(previous.when) + ' → ' : '') + stamp(changes.when))
        onSave()
        setRescheduleTarget(null)
        setNotice(moved ? 'Meeting rescheduled.' : 'Meeting updated.')
    }

    function cancelMeeting() {
        cancelTarget.original.cancelledAt = new Date().toISOString()
        logActivity(person, 'meeting-change', 'Meeting cancelled',
            cancelTarget.current.title + ' · ' + stamp(cancelTarget.current.when))
        onSave()
        setCancelTarget(null)
        setNotice('Meeting cancelled.')
    }


    function saveEngagement(event) {
        person.timeline ??= []
        person.timeline.unshift(event.kind === 'call' ? { ...event, id: 'call-' + crypto.randomUUID() } : event)
        onSave()
        setEngagement(null)
        setActivityVersion(version => version + 1)
        setTab('Activity')
        setNotice(event.kind === 'meeting' ? 'Meeting added to Activity.' : 'Call added to Activity.')
    }
    const [activeChat, setActiveChat] = useState(null)
    const chat = threads.find(({ index }) => index === activeChat)
    const [notice, setNotice] = useState('')
    function openEmail(mode = 'new', original) {
        const prefix = mode === 'forward' ? 'Fwd: ' : 'Re: '
        setComposer({ mode, original, to: mode === 'forward' ? '' : undefined,
            subject: original ? prefix + original.subject.replace(mode === 'forward' ? /^fwd?:\s*/i : /^re:\s*/i, '') : '' })
    }

    const [emailHistory, setEmailHistory] = useState({ emails: [], canSend: false, notice: null, ready: false })
    const [emailRefresh, setEmailRefresh] = useState(0)
    const [emailLoading, setEmailLoading] = useState(false)
    useEffect(() => {
        if (!connection || (tab !== 'Activity' && !composer)) return
        let current = true
        setEmailLoading(true)
        connection.emails(person.dbId).then(result => {
            if (current) {
                setEmailHistory({ ...result, ready: true })
                onEmailActivity?.(person.dbId, result.emails)
            }
        }).catch(error => {
            if (current) setEmailHistory(previous => ({ ...previous, canSend: false, notice: error.message, ready: true }))
        }).finally(() => {
            if (current) setEmailLoading(false)
        })
        const interval = tab === 'Activity' && connection.emailAccount?.gmailConfigured ? window.setInterval(() => {
            if (document.visibilityState !== 'visible') return
            connection.emails(person.dbId).then(result => {
                if (current) {
                    setEmailHistory({ ...result, ready: true })
                    onEmailActivity?.(person.dbId, result.emails)
                }
            }).catch(() => {})
        }, 45000) : null
        return () => { current = false; window.clearInterval(interval) }
    }, [connection, person.dbId, tab, composer, emailRefresh, onEmailActivity])

    async function saveEmail(email, saveAddress) {
        if (connection) {
            try {
                const sent = await connection.sendEmail(person.dbId, email)
                onEmailActivity?.(person.dbId, [sent])
                setEmailHistory(previous => ({ ...previous, emails: [
                    sent, ...previous.emails.filter(item => item.id !== sent.id),
                ] }))
                setComposer(null)
                setNotice(email.senderKey === 'gmail' ? 'Email accepted by Gmail.' : 'Email accepted by HighLevel.')
            } catch (error) {
                return error.message
            }
            return
        }
        if (saveAddress) {
            const owner = emailOwner(email.to)
            if (owner) return 'This email belongs to ' + owner + '.'
            person.details = { ...person.details, email: email.to }
            setProperties({ ...person.details })
            logActivity(person, 'update', 'Contact email updated')
        }
        person.emails = [email, ...(person.emails ?? [])]
        onSave()
        setComposer(null)
        setActivityVersion(version => version + 1)
        setTab('Activity')
        setNotice('Demo email added to Activity.')
    }

    const [taskDraft, setTaskDraft] = useState('')
    const [editOpen, setEditOpen] = useState(false)
    const [properties, setProperties] = useState(person.details ?? {})
    const activity = person.notes ?? []
    const tasks = person.tasks ?? []
    const serviceEntries = Object.entries(person.work)
    const linkedServiceKeys = Object.keys(person.work).join(',')
    const loadContactFiles = React.useCallback(() => connection.contactFiles(person.dbId), [connection, person.dbId, linkedServiceKeys])
    const { result: fileResult, setResult: setFileResult, loadError: fileError, retry: retryFiles } = useProfileRecord(
        connected && canAccessProfile ? loadContactFiles : null
    )
    const demoRecords = connected ? null : sampleRecords(person, services)
    const files = fileResult?.files ?? demoRecords?.files ?? []
    function openFilePreview(file, source = files) {
        const items = source.filter(item => item.previewUrl || item.downloadUrl)
        const index = items.findIndex(item => item.id === file.id)
        setFileToPreview(index < 0 ? { items: [file], index: 0 } : { items, index })
    }
    async function manageFile(id, input) {
        const result = await connection.manageContactFile(person.dbId, id, input)
        setFileResult(result)
        if (result.activity) {
            setSuccessToast({ title: result.activity.title, detail: result.activity.filename })
            onProfileRefresh()
        }
    }
    const loadPayments = React.useCallback(() => connection.contactPayments(person.dbId), [connection, person.dbId])
    const billing = useProfileRecord(connected && canAccessProfile ? loadPayments : null)
    const invoices = demoRecords?.invoices ?? billing.result?.invoices ?? []
    const money = amount => new Intl.NumberFormat('en-NZ', { style: 'currency', currency: 'NZD', currencyDisplay: 'code' }).format(amount)
    const first = threads[0]?.thread
    const linkedChannels = [...new Set(threads.map(({ thread }) => channels[thread.ch]))]

    function openNote(event) {
        setNotice('')
        setNoteAnchor(event.currentTarget)
    }

    function addNote(event) {
        event.preventDefault()
        if (!draft.trim()) return
        person.notes = [draft.trim(), ...activity]
        logActivity(person, 'note', 'Internal note', draft.trim())
        onSave()
        setDraft('')
        setNoteAnchor(null)
        setNotice('Note added.')
    }

    function addTask(event) {
        event.preventDefault()
        if (!taskDraft.trim()) return
        person.tasks = [...tasks, { title: taskDraft.trim(), done: false }]
        logActivity(person, 'task', 'Task created', taskDraft.trim())
        onSave()
        setTaskDraft('')
    }

    const propertiesList = [
        ['Lead ID', person.leadCode || 'CRM–10' + (id + 1)],
        ['Email', person.details?.email],
        ['Phone', person.details?.phone],
        ['WhatsApp', person.details?.whatsapp],
        ['Country of residence', person.details?.country],
        ['Inquiry source', person.source || (first ? channels[first.ch] : null)],
        ['Affiliate partner', person.details?.affiliate],
        ['Last contact', sharedActivity?.lastContact ? stamp(sharedActivity.lastContact) : null],
        ['Last activity', sharedActivity?.lastActivity ? stamp(sharedActivity.lastActivity) : null],
        ['Contact activity', sharedActivity?.contactActivity],
    ]

    function followRecordScroll(event) {
        const element = event.currentTarget
        if (event.target !== element) return

        const state = scroll.current
        const position = Math.max(0, Math.min(element.scrollTop, element.scrollHeight - element.clientHeight))
        const change = position - state.previous
        state.previous = position

        if (position <= 12) {
            state.travel = 0
            setTabsHidden(false)
            return
        }
        if (!change) return

        // Ignore tiny direction changes from touch and trackpad scrolling.
        state.travel = Math.sign(change) === Math.sign(state.travel) ? state.travel + change : change
        if (state.travel >= 18 || state.travel <= -8) {
            setTabsHidden(state.travel > 0)
            state.travel = 0
        }
    }

    return <section className="contact-record" aria-labelledby="record-title" ref={recordScroller} onScroll={followRecordScroll}>
        <div className="record-top">
            <button onClick={onBack}><ArrowLeft size={16}/> {backLabel}</button>
            <ChevronRight size={14} aria-hidden="true"/><b>{person.name}</b>
        </div>
        <div className="record-columns">
            <section className="record-identity">
                <div className="record-block">
                    <Avatar name={person.name} src={person.avatarUrl}/>
                    <h1 id="record-title">{person.name}</h1>
                    <label className="record-stage">Relationship
                        <select value={person.stage} onChange={event => {
                            person.stage = event.target.value
                            if (!connected) logActivity(person, 'update', 'Relationship updated', person.stage)
                            onSave()
                        }}>
                            {lifecycle.map(stage => <option key={stage}>{stage}</option>)}
                        </select>
                    </label>
                    <div className="record-actions" role="group" aria-label="Contact quick actions">
                        <ContactQuickAction label="Email" icon={Mail} onClick={() => openEmail()}/>
                        <ContactQuickAction label="Log a call" icon={Phone} onClick={() => setEngagement('call')}/>
                        <ContactQuickAction label="Schedule a meeting" icon={CalendarDays} onClick={() => setEngagement('meeting')}/>
                        <ContactQuickAction label="Add note" icon={NotebookPen} onClick={openNote}/>
                        <ContactQuickAction label="Open chat" icon={MessageCircle} disabled={!threads.length}
                            onClick={() => setActiveChat(threads.some(item => item.index === selectedIndex) ? selectedIndex : threads[0]?.index)}/>
                    </div>
                </div>
                <div className="record-block">
                    <div className="record-heading shared-contact-heading">
                        <h2><button type="button" className="contact-information-trigger"
                            aria-expanded={openProfileSection === 'shared'} aria-controls={sharedPanelId}
                            onClick={() => toggleProfileSection('shared')}>
                            {connected ? 'Shared contact details' : 'Basic contact info'} <ChevronDown size={15} aria-hidden="true"/>
                        </button></h2>
                        {openProfileSection === 'shared' && <button type="button" onClick={() => setEditOpen(!editOpen)}>{editOpen ? 'Cancel' : 'Edit'}</button>}
                    </div>
                    <div className="contact-accordion-content" id={sharedPanelId}
                        data-expanded={openProfileSection === 'shared'} inert={openProfileSection !== 'shared'}>
                        <div className="contact-accordion-inner">
                            {editOpen ? <form className="record-edit" onSubmit={event => {
                                event.preventDefault()
                                person.details = { ...properties, email: person.details?.email }
                                if (!connected) logActivity(person, 'update', 'Contact details updated')
                                onSave()
                                setEditOpen(false)
                            }}>
                                <label>Email<input type="email" value={person.details?.email ?? ''} readOnly/></label>
                                {[['phone', 'Phone'], ['whatsapp', 'WhatsApp'], ['country', 'Country of residence'], ['affiliate', 'Affiliate partner']].map(([key, label]) =>
                                    <label key={key}>{label}<input type={['phone', 'whatsapp'].includes(key) ? 'tel' : 'text'}
                                        value={properties[key] ?? ''} onChange={event => setProperties({ ...properties, [key]: event.target.value })}/></label>)}
                                <button className="primary">Save details</button>
                            </form> : <dl>{propertiesList.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value || '—'}</dd></div>)}</dl>}
                        </div>
                    </div>
                    {(canAccessProfile || educationFields.length > 0) && <div className="contact-information-nav" role="group" aria-label="Contact information">
                        {canAccessProfile && <>
                            <SidebarProfileSection title="Personal information" icon={IdCard} expanded={openProfileSection === 'personal'} onToggle={() => toggleProfileSection('personal')}>
                                <PersonalInformation person={person} connection={connection}
                                    onSaved={() => { setProperties({ ...person.details }); onProfileRefresh() }}/>
                            </SidebarProfileSection>
                            <SidebarProfileSection title="Assessment" icon={LockKeyhole} expanded={openProfileSection === 'assessment'} onToggle={() => toggleProfileSection('assessment')}>
                                <AssessmentWorkspace person={person} connection={connection} onSaved={onProfileRefresh}/>
                            </SidebarProfileSection>
                        </>}
                        {(isEducation || (canAccessProfile && connected)) && <SidebarProfileSection title="Education pathway" icon={GraduationCap}
                            requested={educationRequested || Boolean(educationActivityTarget)} popupOnly showTrigger={isEducation}
                            onPopupClose={() => setEducationActivityTarget(null)}>
                            <PortalContactFields fields={educationFields} person={person} workspace={workspace}
                                onSave={values => {
                                    const error = onSavePortalFields(values)
                                    if (!error) setPathwayRevision(version => version + 1)
                                    return error
                                }}/>
                            {canAccessProfile && <EducationWorkspace person={person} connection={connection}
                                pathwayRevision={pathwayRevision} activityTarget={educationActivityTarget} onSaved={onProfileRefresh}/>}
                        </SidebarProfileSection>}
                    </div>}
                </div>
                {!isEducation && <PortalContactFields key={workspaceKey} fields={portalFields} person={person}
                    workspace={workspace} onSave={onSavePortalFields}/>}
            </section>

            <section className="record-main">
                <nav aria-label="Contact record views" className="record-tabs record-view-tabs" data-scroll-hidden={tabsHidden}>
                    {tabs.filter(item => item !== 'Proposals' || showProposals).map(item => <button key={item} aria-pressed={tab === item} onClick={() => {
                        if (tab !== item) recordScroller.current.scrollTop = 0
                        setTab(item)
                    }}>
                        {item === 'Files' ? 'Documents' : item === 'Proposals' ? 'Proposals & agreements' : item}
                    </button>)}
                </nav>

                {notice && <p role="status" className="email-notice">{notice}</p>}
                {tab === 'Overview' && <>
                    <div className="record-metrics">
                        <button onClick={() => setTab('Activity')}><MessageCircle/><b>{threads.length}</b> Conversations</button>
                        <button onClick={() => setTab('Tasks')}><ClipboardList/><b>{tasks.filter(task => !task.done).length}</b> Open tasks</button>
                        <button onClick={() => setTab('Payments')}><Wallet/><b className="payment-outstanding">{connected ? (billing.result ? outstandingLabel(invoices) : '—') : money(invoices.filter(invoice => invoice.status === 'Due').reduce((sum, invoice) => sum + invoice.amount, 0))}</b> Outstanding</button>
                    </div>
                    <div className="record-block upcoming-meetings">
                        <div className="record-heading">
                            <h2>Upcoming meetings</h2>
                            <button onClick={() => setEngagement('meeting')}><Plus size={14}/> Schedule</button>
                        </div>
                        {upcomingMeetings.map((meeting, index) => <div className="meeting-overview-row"
                            key={meeting.original.at + meeting.original.title + index}>
                            <span className="meeting-overview-icon"><CalendarDays size={17}/></span>
                            <div className="meeting-overview-details">
                                <b>{meeting.current.title}</b>
                                <p><time dateTime={meeting.current.when}>{stamp(meeting.current.when)}</time> · {meeting.current.duration} min</p>
                                {meeting.current.location && <p>{meeting.current.location}</p>}
                            </div>
                            <div className="meeting-overview-actions">
                                <button onClick={() => setRescheduleTarget(meeting)}
                                    aria-label={'Reschedule ' + meeting.current.title}>Reschedule</button>
                                <button onClick={() => setCancelTarget(meeting)}
                                    aria-label={'Cancel ' + meeting.current.title}>Cancel</button>
                            </div>
                        </div>)}
                        {!upcomingMeetings.length && <p>No upcoming meetings.</p>}
                    </div>
                    <div className="record-block">
                        <div className="record-heading"><h2>Conversation preview</h2><button onClick={() => setTab('Activity')}>View activity <ChevronRight size={14}/></button></div>
                        {first && <div className="record-event"><MessageCircle/><div><b>{channels[first.ch]}</b><p>{first.messages.at(-1)?.[0] || first.snippet || 'No messages loaded.'}</p></div></div>}
                    </div>
                    <div className="record-block">
                        <div className="record-heading"><h2>Recent notes</h2><button type="button" aria-haspopup="dialog" onClick={openNote}><Plus size={14}/> Add note</button></div>
                        {activity.slice(0, 3).map((note, index) => <div key={index} className="record-event"><NotebookPen/><p>{note}</p></div>)}
                        {!activity.length && <p>No notes yet.</p>}
                    </div>
                </>}
                {tab === 'Activity' && <div className="record-block">
                    <div className="record-heading"><h2>Activity</h2><button type="button" aria-haspopup="dialog" onClick={openNote}><Plus size={14}/> Add note</button></div>
                    {connected && <div className="record-heading">
                        <p role="status">{emailLoading ? 'Loading email history…' : emailHistory.notice || 'Synced email history'}</p>
                        <button disabled={emailLoading} onClick={() => setEmailRefresh(value => value + 1)}>Refresh emails</button>
                    </div>}
                    {emailLoading && !emailHistory.emails.length && <ActivitySkeleton/>}
                    {programNote && canAccessProfile && connected && <ActivityProgramNote key={person.dbId + ':' + programNote.programId + ':' + programNote.noteId}
                        person={person} target={programNote} connection={connection} onClose={() => setProgramNote(null)}
                        onSaved={detail => {
                            setProgramNote(null)
                            setSuccessToast({title: 'Program note saved', detail})
                            onProfileRefresh()
                        }}/>}
                    <ContactActivity onProgramNote={canAccessProfile && connected ? setProgramNote : undefined} invoices={billing.result?.invoices} key={activityVersion + '-' + (activityId ?? '')} activityId={activityId} emailHistoryReady={!connected || emailHistory.ready} person={person} leadActivity={connection?.leadActivity[person.dbId]} providerEmails={emailHistory.emails} threads={threads} channels={channels}
                        onConversation={setActiveChat} onEmail={openEmail} files={files} onFilePreview={openFilePreview}
                        onEducationRecord={canAccessProfile && connected ? setEducationActivityTarget : undefined}/>
                </div>}
                {tab === 'Tasks' && <div className="record-block">
                    <div className="record-heading"><h2>Tasks</h2></div>
                    <form className="record-entry" onSubmit={addTask}>
                        <input aria-label="New task" placeholder="Add a follow-up task…" value={taskDraft} onChange={event => setTaskDraft(event.target.value)}/>
                        <button className="primary" disabled={!taskDraft.trim()}><Plus size={14}/> Add task</button>
                    </form>
                    {tasks.map((task, index) => <label className="record-task" key={index}>
                        <input type="checkbox" checked={task.done} onChange={event => { task.done = event.target.checked; logActivity(person, 'task', task.done ? 'Task completed' : 'Task reopened', task.title); onSave() }}/>
                        <span>{task.title}</span>
                    </label>)}
                </div>}
                <div className="record-block" hidden={tab !== 'Files'}>
                    <div className="record-heading"><h2>Documents</h2></div>
                    {connected && canAccessProfile ? (!fileResult ? (fileError
                        ? <div className="record-heading"><p role="alert">Files couldn’t be loaded.</p>
                            <button type="button" onClick={retryFiles}>Try again</button></div>
                        : <p role="status">Loading files…</p>)
                        : <ContactFileUpload limits={fileResult.limits} onUploaded={result => { setFileResult(result); onProfileRefresh() }}
                            upload={(files, batch, progress, signal) => connection.uploadContactFiles(person.dbId, files, batch, progress, signal)}>
                            <ContactDocuments filter={documentStatus} setFilter={onDocumentStatusChange} services={services} icons={icons} colors={colors} result={fileResult} onPreview={openFilePreview} onReview={async input => {
                                const result = await connection.reviewDocument(person.dbId, input)
                                setFileResult(result)
                                if (result.activity) {
                                    setSuccessToast({ title: result.activity.title, detail: result.activity.filename })
                                    onProfileRefresh()
                                }
                            }}>
                            {(serviceFiles, renderLinks) => <ContactFileList renderLinks={renderLinks} files={files} serviceFiles={serviceFiles} onPreview={openFilePreview} statuses={fileResult.statuses}
                                onManage={manageFile}/>}
                            </ContactDocuments>
                        </ContactFileUpload>)
                        : <ContactFileList files={files} onPreview={openFilePreview}/>}
                </div>
                {tab === 'Proposals' && <ContactProposals services={services} icons={icons} colors={colors} key={person.dbId} connection={connection} onSuccess={setSuccessToast} onReviewed={onProfileRefresh} onIssued={retryFiles}
                    person={person} files={files} onPreview={openFilePreview}/>}
                {tab === 'Payments' && connected && (!canAccessProfile ? <p>Payment access is restricted.</p>
                    : billing.result ? <ContactPayments key={person.dbId} data={billing.result} services={services} icons={icons}
                        onRecord={async (row, input) => {
                            const result = await connection.recordPayment(person.dbId, row.id, input)
                            billing.setResult(result)
                            setSuccessToast({ title: result.activity.title, detail: result.activity.recordName })
                            onProfileRefresh()
                        }}
                        colors={colors} onPreview={openFilePreview} refresh={billing.retry}/>
                    : <LoadingProfile error={billing.loadError} retry={billing.retry}/>)}
                {tab === 'Payments' && !connected && <div className="record-block">
                    <div className="record-heading"><h2>Invoices and payments</h2></div>
                    {invoices.map(invoice => <div className="record-event" key={invoice.name}><Wallet/><div><b>{invoice.name}</b><p>{money(invoice.amount)} · {invoice.status}</p></div></div>)}
                    {!invoices.length && <p>No associated invoices.</p>}
                </div>}
            </section>

            <section className="record-associations">
                <section className="record-block record-services" aria-labelledby="record-services-title">
                    <div className="record-heading">
                        <div className="record-sidebar-title">
                            <h2 id="record-services-title">Linked services</h2>
                            <FloatingHelp label="About Linked services">
                                <p>These are the services assigned to this contact. Select a service to open its portal, or use Add service to assign another one.</p>
                            </FloatingHelp>
                        </div>
                        <span>{serviceEntries.length}</span>
                    </div>
                    {serviceEntries.length > 0 ? <ul className="record-service-list">
                        {serviceEntries.map(([service, stage]) => <ServiceRow key={service}
                            icon={icons[service]} color={colors[service]} label={services[service]}
                            stage={steps[service]?.[stage]} team={service === workspaceKey ? teams[service] : null}
                            active={service === workspaceKey} onOpen={() => onPortalChange(service)}
                            required={person.requiredServices?.includes(service)} onRemove={() => setServiceToUnlink(service)}/>)}
                    </ul> : <p>No services assigned.</p>}
                    {availablePortals.length > 0 && <button type="button" className="side-add-service"
                        aria-haspopup="dialog" onClick={() => setAddPortalOpen(true)}><Plus size={14}/> Add service</button>}
                    {workspaceKey !== 'intake' && portalOptions.some(option => option.value === 'intake') &&
                        <button type="button" className="service-intake-link" onClick={() => onPortalChange('intake')}>
                            <MessageCircle size={14} aria-hidden="true"/> Open Social Intake
                        </button>}
                </section>
                <div className="record-supporting">
                    {canAccessProfile && workspaceKey === '0' && (connected
                        ? <EducationPathway person={person} stages={steps[0]} handoffStages={connection.educationHandoffStages}
                            loadPrograms={connection.educationPrograms} onSave={async changes => {
                                await connection.updateEducationPathway(person, changes)
                                setPathwayRevision(version => version + 1)
                                onProfileRefresh()
                            }} onViewActivity={() => setTab('Activity')} heading="Education program and stage"/>
                        : <EducationPathwayPreview person={person} stages={steps[0]}/>)}
                    <div className="record-block">
                        <div className="record-heading">
                            <div className="record-sidebar-title">
                                <h2>Connected channels</h2>
                                <FloatingHelp label="About Connected channels">
                                    <p>Shows the messaging channels where this contact has a linked conversation.</p>
                                </FloatingHelp>
                            </div>
                        </div>
                        {linkedChannels.map(channel => <div className="record-side-row" key={channel}><MessageCircle size={15}/>{channel}</div>)}
                    </div>
                    <div className="record-block record-related">
                        <div className="record-heading">
                            <div className="record-sidebar-title">
                                <h2>Related records</h2>
                                <FloatingHelp label="About Related records">
                                    <p>Open this contact’s documents, invoices, or tasks. The numbers show how many records there are in each section.</p>
                                </FloatingHelp>
                            </div>
                        </div>
                        <button onClick={() => setTab('Files')}><FileText size={16}/> Documents <span>{connected && canAccessProfile && !fileResult ? '–' : files.length}</span><ChevronRight size={14}/></button>
                        <button onClick={() => setTab('Payments')}><Wallet size={16}/> Invoices <span>{connected && !billing.result ? '—' : invoices.length}</span><ChevronRight size={14}/></button>
                        <button onClick={() => setTab('Tasks')}><CheckCircle2 size={16}/> Tasks <span>{tasks.length}</span><ChevronRight size={14}/></button>
                    </div>
                </div>
            </section>
        </div>
        {chat && <QuickReply key={chat.index} thread={chat.thread} Avatar={Avatar}
            channel={channels[chat.thread.ch]} readOnly={connected} contacts={[{ id, name: person.name, avatarUrl: person.avatarUrl }]}
            onClose={() => setActiveChat(null)}
            onReply={text => {
                logChatReply(chat.thread, text)
                onSave()
            }}
            openInInbox={() => onConversation(chat.index)} inboxLabel="Open full inbox"/>}
        {rescheduleTarget && <ContactEngagement kind="meeting" person={person} existing={rescheduleTarget.current}
            onSave={rescheduleMeeting} onClose={() => setRescheduleTarget(null)}/>}
        {cancelTarget && <CancelMeeting meeting={cancelTarget.current} whenLabel={stamp(cancelTarget.current.when)}
            onConfirm={cancelMeeting} onClose={() => setCancelTarget(null)}/>}
        {engagement && <ContactEngagement kind={engagement} person={person}
            onSave={saveEngagement} onClose={() => setEngagement(null)}/>}
        {addPortalOpen && <AddPortalDialog person={person} options={availablePortals}
            onClose={() => setAddPortalOpen(false)} onAdd={portal => {
                onAddPortal(portal)
                setAddPortalOpen(false)
            }}/>}
        {serviceToUnlink != null && <UnlinkServiceDialog service={services[serviceToUnlink]} person={person}
            onClose={() => setServiceToUnlink(null)} onConfirm={() => onUnlinkService(serviceToUnlink)}/>}
        {noteAnchor && <ContactNotePopover anchor={noteAnchor} draft={draft} onChange={setDraft} onSave={addNote}
            onClose={() => setNoteAnchor(null)}/>}
        {successToast && createPortal(<div className="contact-file-toast">
            <CheckCircle2 size={19} aria-hidden="true"/>
            <div className="contact-file-toast-message" role="status">
                <strong>{successToast.title}</strong>
                <span title={successToast.detail}>{successToast.detail}</span>
            </div>
            <button type="button" aria-label="Dismiss notification" onClick={() => setSuccessToast(null)}><X size={16}/></button>
        </div>, document.body)}
        {fileToPreview && <FilePreviewDialog files={fileToPreview.items.map(item => files.find(file => file.id === item.id) ?? item)}
            index={fileToPreview.index}
            onRename={connected && canAccessProfile ? (id, name) => manageFile(id, { action: 'rename', name }) : undefined}
            onNavigate={index => setFileToPreview(current => ({ ...current, index }))}
            onClose={() => setFileToPreview(null)}/>}
        {composer && <EmailComposer account={account} person={person} initial={composer} connected={connected} canSend={emailHistory.canSend} canSendGmail={emailHistory.canSendGmail} onSend={saveEmail} onClose={() => setComposer(null)}/>}
    </section>
}

function ContactQuickAction({ label, icon: Icon, onClick, disabled }) {
    return <span className="record-quick-action">
        <button type="button" aria-label={label} aria-haspopup="dialog" onClick={onClick} disabled={disabled}>
            <Icon size={16} aria-hidden="true"/>
        </button>
        <span className="record-quick-action-label" aria-hidden="true">{label}</span>
    </span>
}

function SidebarProfileSection({ title, icon: Icon, requested = false, expanded = false, onToggle, popupOnly = false, showTrigger = true, onPopupClose, children }) {
    const panelId = useId()
    const sidebarTarget = useRef(null)
    const popupTarget = useRef(null)
    const dialog = useRef(null)
    const [contentHost] = useState(() => document.createElement('div'))
    const [visited, setVisited] = useState(requested || expanded)
    const [popupOpen, setPopupOpen] = useState(requested && popupOnly)

    useEffect(() => {
        if (requested && popupOnly) setPopupOpen(true)
        if (requested || expanded) setVisited(true)
    }, [requested, expanded, popupOnly])

    useLayoutEffect(() => {
        const popup = dialog.current
        if (popupOpen) {
            popupTarget.current.appendChild(contentHost)
            popupTarget.current.scrollTop = 0
            if (!popup.open) popup.showModal()
        } else {
            if (popup.open) popup.close()
            sidebarTarget.current?.appendChild(contentHost)
        }
    }, [popupOpen, contentHost])

    function openPopup() {
        setVisited(true)
        setPopupOpen(true)
    }

    function closePopup() {
        setPopupOpen(false)
        onPopupClose?.()
    }

    const openLabel = 'Open ' + title + ' in a popup'
    return <div className={showTrigger ? 'contact-profile-accordion' : 'contact-profile-popup-only'}>
        {showTrigger && (popupOnly ? <button className="contact-information-trigger" type="button" aria-haspopup="dialog" onClick={openPopup}>
            <Icon size={16} aria-hidden="true"/> {title} <ChevronRight size={15} aria-hidden="true"/>
        </button> : <>
            <div className="contact-profile-trigger-row">
                <button className="contact-information-trigger" type="button" aria-expanded={expanded}
                    aria-controls={panelId} onClick={onToggle}>
                    <Icon size={16} aria-hidden="true"/> <span>{title}</span> <ChevronDown size={15} aria-hidden="true"/>
                </button>
                <button className="contact-profile-move" type="button" aria-label={openLabel} title={openLabel}
                    aria-haspopup="dialog" onClick={openPopup}>
                    <Maximize2 size={14} aria-hidden="true"/>
                </button>
            </div>
            <div className="contact-accordion-content" id={panelId} data-expanded={expanded} inert={!expanded}>
                <div className="contact-accordion-inner">
                    <div className="contact-profile-panel" ref={sidebarTarget}/>
                </div>
            </div>
        </>)}
        <dialog ref={dialog} className="contact-profile-dialog" aria-labelledby={panelId + '-title'} onCancel={event => {
            event.preventDefault()
            closePopup()
        }}>
            <header className="contact-profile-dialog-header">
                <h2 id={panelId + '-title'}>{title}</h2>
                <button type="button" autoFocus aria-label="Close popup" onClick={closePopup}>
                    <X size={18} aria-hidden="true"/>
                </button>
            </header>
            <div className="contact-profile-dialog-body" ref={popupTarget}/>
        </dialog>
        {visited && createPortal(children, contentHost)}
    </div>
}

function ContactFileList({ renderLinks, files, serviceFiles = files, onPreview, statuses, onManage }) {
    const [query, setQuery] = useState('')
    const [status, setStatus] = useState('')
    const [order, setOrder] = useState('newest')
    const availableStatuses = [...new Set(files.map(file => file.status).filter(Boolean))].sort()
    const search = query.trim().toLocaleLowerCase()
    const visible = serviceFiles.filter(file => (!status || file.status === status) &&
        file.name.toLocaleLowerCase().includes(search))
    if (order === 'name-asc' || order === 'name-desc') {
        const direction = order === 'name-asc' ? 1 : -1
        visible.sort((left, right) => direction * left.name.localeCompare(right.name, undefined, { numeric: true }))
    } else if (order === 'oldest') {
        // The contact files endpoint already returns newest records first.
        visible.reverse()
    }

    return <>
        <div className="contact-file-toolbar" role="group" aria-label="File list controls">
            <FloatingFileControl icon={Search} label="Search files" active={Boolean(search)}>
                <label className="contact-file-search">
                    <Search size={15} aria-hidden="true"/>
                    <input type="search" aria-label="Search files" placeholder="Search files…" value={query}
                        onChange={event => setQuery(event.target.value)}/>
                </label>
            </FloatingFileControl>
            <FloatingFileControl icon={ListFilter} label="Filter files by status" active={Boolean(status)}>
                <label>Status
                    <select aria-label="Filter files by status" value={status} onChange={event => setStatus(event.target.value)}>
                        <option value="">All statuses</option>
                        {availableStatuses.map(option => <option key={option}>{option}</option>)}
                    </select>
                </label>
            </FloatingFileControl>
            <FloatingFileControl icon={ArrowDownUp} label="Sort files" active={order !== 'newest'}>
                <label>Sort by
                    <select aria-label="Sort files" value={order} onChange={event => setOrder(event.target.value)}>
                        <option value="newest">Newest first</option>
                        <option value="oldest">Oldest first</option>
                        <option value="name-asc">Name A–Z</option>
                        <option value="name-desc">Name Z–A</option>
                    </select>
                </label>
            </FloatingFileControl>
        </div>
        {visible.length === 0 && <p role="status">{files.length ? 'No files match your search or filter.' : 'No associated files.'}</p>}
        {visible.map(file => <ContactFileRow renderLinks={renderLinks} key={file.id ?? file.name} file={file}
            statuses={statuses} onPreview={item => onPreview(item, visible)} onManage={file.manageable === false ? undefined : onManage}/>)}
    </>
}

function FloatingFileControl({ icon: Icon, label, active, children }) {
    const popover = useRef(null)
    const control = useRef(null)
    const [open, setOpen] = useState(false)

    function toggle(event) {
        const element = popover.current
        if (element.matches(':popover-open')) {
            element.hidePopover()
            return
        }
        const trigger = event.currentTarget
        trigger.focus({ preventScroll: true })
        const anchor = trigger.getBoundingClientRect()
        element.showPopover({ source: trigger })
        const left = Math.min(anchor.left, window.innerWidth - element.offsetWidth - 8)
        const below = anchor.bottom + 5
        const top = below + element.offsetHeight <= window.innerHeight - 8
            ? below : anchor.top - element.offsetHeight - 5
        element.style.left = Math.max(8, left) + 'px'
        element.style.top = Math.max(8, top) + 'px'
        element.querySelector('input, select').focus({ preventScroll: true })
    }

    return <>
        <button ref={control} type="button" className="contact-file-control" title={label} aria-label={label}
            aria-haspopup="dialog" aria-expanded={open} data-active={active || undefined} onClick={toggle}>
            <Icon size={16} aria-hidden="true"/>
        </button>
        <div ref={popover} popover="auto" role="dialog" aria-label={label} className="contact-file-control-popover"
            onToggle={event => setOpen(event.currentTarget.matches(':popover-open'))}
            onKeyDown={event => {
                if (event.key !== 'Escape') return
                event.preventDefault()
                popover.current.hidePopover()
                control.current.focus({ preventScroll: true })
            }}>
            {children}
        </div>
    </>
}

function ContactNotePopover({ anchor, draft, onChange, onSave, onClose }) {
    const popover = useRef(null)
    const input = useRef(null)

    useLayoutEffect(() => {
        const element = popover.current

        function position() {
            const edge = 8
            const rect = anchor.getBoundingClientRect()
            const bounds = element.getBoundingClientRect()
            const left = Math.max(edge, Math.min(rect.right - bounds.width, window.innerWidth - bounds.width - edge))
            const below = rect.bottom + edge
            const above = rect.top - edge - bounds.height
            const top = below + bounds.height <= window.innerHeight - edge ? below : Math.max(edge, above)
            element.style.left = left + 'px'
            element.style.top = top + 'px'
        }

        element.showPopover()
        position()
        input.current.focus({ preventScroll: true })
        window.addEventListener('resize', position)
        window.addEventListener('scroll', position, true)
        return () => {
            window.removeEventListener('resize', position)
            window.removeEventListener('scroll', position, true)
            if (element.matches(':popover-open')) element.hidePopover()
        }
    }, [anchor])

    function cancel() {
        popover.current.hidePopover()
    }

    return <div className="contact-note-popover" popover="auto" role="dialog" aria-label="Add internal note" ref={popover}
        onToggle={event => {
            if (event.newState === 'closed') onClose()
        }}>
        <form className="record-entry" onSubmit={onSave}>
            <div className="contact-note-heading"><NotebookPen size={16} aria-hidden="true"/><b>Internal note</b></div>
            <textarea ref={input} aria-label="Internal note" placeholder="Write an internal note…" value={draft}
                onChange={event => onChange(event.target.value)}/>
            <div className="contact-note-actions">
                <button type="button" onClick={cancel}>Cancel</button>
                <button type="submit" className="primary" disabled={!draft.trim()}>Save note</button>
            </div>
        </form>
    </div>
}

function ServiceRow({ icon: Icon, color, label, stage, team, active, required, onOpen, onRemove }) {
    const details = <>
        <Icon size={17} aria-hidden="true"/>
        <span className="record-service-copy">
            <b>{label}</b>
            {stage && <span>{stage}</span>}
            {team && <span>{team}</span>}
            {required && <span title="Required by the current workflow">Required by workflow</span>}
        </span>
    </>

    return <li className="record-service-row" style={{ '--service-color': color }}>
        {active
            ? <div className="record-association" aria-current="page">
                {details}<span className="record-service-current">Current</span>
            </div>
            : <button type="button" className="record-association" aria-label={'Open ' + label} onClick={onOpen}>
                {details}<ChevronRight className="record-service-chevron" size={14} aria-hidden="true"/>
            </button>}
        {!required && <button type="button" className="record-service-unlink"
            aria-label={'Remove ' + label} title={'Remove ' + label} aria-haspopup="dialog" onClick={onRemove}>
            <Unlink size={15} aria-hidden="true"/>
        </button>}
    </li>
}

function UnlinkServiceDialog({ service, person, onConfirm, onClose }) {
    const dialog = useRef(null)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState('')

    useEffect(() => {
        const element = dialog.current
        element.showModal()
        return () => { if (element.open) element.close() }
    }, [])

    async function confirm(event) {
        event.preventDefault()
        if (busy) return
        setBusy(true)
        setError('')
        try {
            await onConfirm()
            onClose()
        } catch (failure) {
            setError(failure.message)
            setBusy(false)
        }
    }

    return <dialog ref={dialog} className="saved-view-dialog unlink-service-dialog" aria-labelledby="unlink-service-title"
        aria-describedby="unlink-service-description" onCancel={event => { event.preventDefault(); if (!busy) onClose() }}>
        <form onSubmit={confirm}>
            <h2 id="unlink-service-title">Remove {service}?</h2>
            <p id="unlink-service-description">This will unlink {service} from {person.name}. Their contact, service details, and conversation history will be kept.</p>
            {error && <p className="engagement-error" role="alert">{error}</p>}
            <div className="saved-view-dialog-actions">
                <button type="button" autoFocus onClick={onClose} disabled={busy}>Cancel</button>
                <button type="submit" className="danger" disabled={busy}>{busy ? 'Removing…' : 'Remove service'}</button>
            </div>
        </form>
    </dialog>
}

function AddPortalDialog({ person, options, onAdd, onClose }) {
    const dialog = useRef(null)
    const [value, setValue] = useState('')
    const selected = options.find(option => option.value === value)

    useEffect(() => { dialog.current.showModal() }, [])

    return <dialog className="email-composer portal-assign-dialog" ref={dialog} aria-labelledby="add-portal-title"
        onCancel={event => { event.preventDefault(); onClose() }}>
        <div className="email-composer-header">
            <Plus size={17}/><h2 id="add-portal-title">Add service</h2>
            <button type="button" aria-label="Close add service" onClick={onClose}><X size={17}/></button>
        </div>
        <form className="email-composer-form" onSubmit={event => {
            event.preventDefault()
            if (selected) onAdd(selected.value)
        }}>
            <p>Add <b>{person.name}</b> to another service.</p>
            <label>Service<select autoFocus required value={value} onChange={event => setValue(event.target.value)}>
                <option value="">Choose a service</option>
                {options.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}
            </select></label>
            {selected && <p>Starting stage <b>{selected.stage}</b></p>}
            <div className="email-composer-footer">
                <button className="primary" disabled={!selected}>Add and open</button>
                <button type="button" onClick={onClose}>Cancel</button>
            </div>
        </form>
    </dialog>
}
