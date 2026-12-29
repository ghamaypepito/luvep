import { SocialReplyComposer } from './social-reply'
import {logActivity, logChatReply} from './timeline'
import React, { useEffect, useRef, useState } from 'react'
import { ArrowUpRight, CalendarClock, Clock, MessageCircle, MoveRight, Send, X } from 'lucide-react'

const lanes = ['Chat now', 'In 1 day', 'In 2 days', 'In 3 days', 'In 4 days', 'Later']
const sampleSchedule = [0, 1, 3, 0, 2, 4, 3, 4]

export function calendarDay() {
    const now = new Date()
    return Math.floor(Date.UTC(now.getFullYear(), now.getMonth(), now.getDate()) / 86400000)
}

export function followUpDay(thread, index, scope) {
    return scope === 'intake' ? thread.followUpDay :
        thread.portalFollowUps?.[scope] ?? thread.followUpDay
}

function laneFor(thread, index, today, scope, readOnly) {
    const day = followUpDay(thread, index, scope)
    if (day == null) return readOnly ? 0 : sampleSchedule[index] ?? 0
    return Math.min(lanes.length - 1, Math.max(0, day - today))
}

export function InquiryBoard({ threads, channelNames, Avatar, onSave, openInInbox, openContact, onThreadOpen, inboxStatus, readOnly, setupPrompt, socialReplyFor, includesThread, workspace, workspaceTitle, availablePortals, onRoute, contacts, onCreateLead, onLinkContact }) {
    const [scope, setScope] = useState('all')
    const [selected, setSelected] = useState(null)
    const [dropLane, setDropLane] = useState(null)
    const [dragging, setDragging] = useState(null)
    const [announcement, announce] = useState('')
    const [routingNotice, setRoutingNotice] = useState('')
    const today = calendarDay()
    const photos = new Map(contacts.map(contact => [contact.id, contact.avatarUrl]))
    const entries = threads.map((thread, index) => ({ thread, index }))
        .filter(({ thread }) => includesThread(thread) && (scope === 'all' || thread.id == null))

    function move(index, lane) {
        const thread = threads[index]
        if (!thread || laneFor(thread, index, today, workspace, readOnly) === lane) return
        if (workspace === 'intake') thread.followUpDay = today + lane
        else thread.portalFollowUps = { ...thread.portalFollowUps, [workspace]: today + lane }
        logActivity(thread, 'update', 'Follow-up rescheduled', workspaceTitle + ' · ' + lanes[lane])
        onSave()
        announce(thread.name + ' moved to ' + lanes[lane])
    }

    function reply(text) {
        logChatReply(threads[selected], text)
        onSave()
    }

    return <section className="inquiry-board">
        <div className="board-heading">
            <div>
                <div className="board-kicker"><CalendarClock size={15}/> {workspaceTitle}</div>
                <h1>Inquiry follow-ups</h1>
                <p>Schedule the next chat for conversations in this inbox.</p>
            </div>
            <div className="board-filters" aria-label="Filter conversations">
                <button aria-pressed={scope === 'all'} onClick={() => setScope('all')}>All chats</button>
                <button aria-pressed={scope === 'new'} onClick={() => setScope('new')}>Unlinked</button>
            </div>
        </div>
        <div className="board-strip"><span><Clock size={15}/> Next follow-up</span><span>Drag a card or use its move menu</span></div>
        {routingNotice && <div className="routing-notice" role="status">{routingNotice}<button aria-label="Dismiss routing confirmation" onClick={() => setRoutingNotice('')}><X size={14}/></button></div>}
        {setupPrompt}
        {inboxStatus && <p className="crm-inbox-status" role="status">{inboxStatus}</p>}
        <div className="board-columns">
            {lanes.map((label, lane) => {
                const cards = entries.filter(({ thread, index }) => laneFor(thread, index, today, workspace, readOnly) === lane)
                return <section className={'board-lane' + (dropLane === lane ? ' over' : '')} key={label}
                    aria-label={label}
                    onDragOver={event => {
                        if (dragging == null) return
                        event.preventDefault()
                        event.dataTransfer.dropEffect = 'move'
                        setDropLane(lane)
                    }}
                    onDragLeave={event => {
                        if (!event.currentTarget.contains(event.relatedTarget)) setDropLane(null)
                    }}
                    onDrop={event => {
                        event.preventDefault()
                        if (dragging != null) move(dragging, lane)
                        setDropLane(null)
                        setDragging(null)
                    }}>
                    <h2><span className={'lane-dot lane-' + lane}/>{label}<small>{cards.length}</small></h2>
                    {cards.map(({ thread, index }) => <div className="inquiry-card" key={index}
                        draggable
                        onDragStart={event => {
                            event.dataTransfer.effectAllowed = 'move'
                            event.dataTransfer.setData('text/plain', String(index))
                            setDragging(index)
                        }}
                        onDragEnd={() => { setDragging(null); setDropLane(null) }}>
                        <button className="card-open" aria-haspopup="dialog" onClick={() => { setSelected(index); onThreadOpen?.(index) }}>
                            <Avatar name={thread.name} src={photos.get(thread.id)} ch={thread.ch}/>
                            <div><b>{thread.name}</b><p>{channelNames[thread.ch]}</p></div>
                            <MessageCircle className="card-chat-icon" size={16}/>
                        </button>
                        <p className="inquiry-preview">{thread.messages.at(-1)?.[0] || thread.snippet || 'Open conversation'}</p>
                        <div className="inquiry-footer">
                            <span className={thread.id == null ? 'unlinked' : ''}>{thread.id == null ? 'No CRM contact' : 'Linked contact'}</span>
                            <label title="Move follow-up"><MoveRight size={15}/>
                                <select aria-label={'Move ' + thread.name} value={lane}
                                    onChange={event => move(index, Number(event.target.value))}>
                                    {lanes.map((value, target) => <option key={value} value={target}>{value}</option>)}
                                </select>
                            </label>
                        </div>
                    </div>)}
                    {!cards.length && <div className="lane-empty">No chats scheduled</div>}
                </section>
            })}
        </div>
        <span className="sr-only" role="status">{announcement}</span>
        {selected !== null && <QuickReply key={selected} thread={threads[selected]} Avatar={Avatar}
            channel={channelNames[threads[selected].ch]} onClose={() => setSelected(null)}
            onReply={reply} socialReply={socialReplyFor?.(threads[selected])} readOnly={readOnly} openInInbox={() => openInInbox(selected)} openContact={() => openContact(selected)}
            portals={availablePortals(threads[selected])}
            contacts={contacts} onCreateLead={() => onCreateLead(selected)}
            onLinkContact={contactId => onLinkContact(contactId, selected)}
            onRoute={portal => {
                const name = threads[selected].name
                onRoute(selected, portal)
                setSelected(null)
                setRoutingNotice(name + ' routed to ' + portal.title + '.')
            }}/>}
    </section>
}

export function QuickReply({
    thread, Avatar, channel, onClose, onReply, socialReply, readOnly = false, openInInbox, openContact, inboxLabel = 'Open in CRM',
    portals = [], onRoute, contacts = [], onCreateLead, onLinkContact,
}) {
    const dialog = useRef(null)
    const history = useRef(null)
    const input = useRef(null)
    const [draft, setDraft] = useState('')
    const [routing, setRouting] = useState(false)
    const [portalId, setPortalId] = useState('')
    const [linking, setLinking] = useState(false)
    const [contactId, setContactId] = useState('')
    const linkedContact = contacts.find(contact => contact.id === thread.id)

    useEffect(() => {
        dialog.current.showModal()
        input.current?.focus()
    }, [])

    useEffect(() => {
        history.current.scrollTop = history.current.scrollHeight
    }, [thread.messages.length])

    return <dialog className="quick-reply" ref={dialog} aria-labelledby="quick-reply-title"
        onCancel={event => { event.preventDefault(); onClose() }} onClick={event => {
            if (event.target === event.currentTarget) onClose()
        }}>
        <div className="quick-body">
            <header>
                <Avatar name={thread.name} src={linkedContact?.avatarUrl} ch={thread.ch}/>
                <div><h2 id="quick-reply-title">{thread.name}</h2><p>{channel} · {readOnly ? "Conversation history" : "Quick reply"}</p></div>
                <button aria-label="Close quick reply" onClick={onClose}><X/></button>
            </header>
            <div className="quick-context">
                <span>{linkedContact ? 'Linked to ' + linkedContact.name : 'No CRM contact'}</span>
                {portals.length > 0 && <button aria-expanded={routing}
                    onClick={() => { setRouting(open => !open); setLinking(false) }}><MoveRight size={15}/>Route to portal</button>}
                {thread.id != null && openContact
                    ? <button onClick={openContact}>Open contact record<ArrowUpRight size={15}/></button>
                    : thread.id != null && openInInbox && <button onClick={openInInbox}>{inboxLabel}<ArrowUpRight size={15}/></button>}
            </div>
            {thread.id == null && <div className="quick-lead-actions">
                <button onClick={onCreateLead}>Create lead</button>
                <button aria-expanded={linking} onClick={() => { setLinking(open => !open); setRouting(false) }}>
                    Link existing contact
                </button>
            </div>}
            {thread.id == null && linking && <form className="quick-routing" onSubmit={event => {
                event.preventDefault()
                if (contactId === '') return
                onLinkContact(Number(contactId))
                setLinking(false)
                setContactId('')
            }}>
                <select aria-label="Existing CRM contact" autoFocus required value={contactId}
                    onChange={event => setContactId(event.target.value)}>
                    <option value="">{contacts.length ? 'Choose a contact' : 'No contacts available'}</option>
                    {contacts.map(contact => <option key={contact.id} value={contact.id}>{contact.name}</option>)}
                </select>
                <button className="primary" disabled={contactId === ''}>Link contact</button>
            </form>}
            {routing && <form className="quick-routing" onSubmit={event => {
                event.preventDefault()
                const portal = portals.find(item => item.id === portalId)
                if (portal) onRoute(portal)
            }}>
                <select aria-label="Destination portal" autoFocus required value={portalId}
                    onChange={event => setPortalId(event.target.value)}>
                    <option value="">Choose a portal</option>
                    {portals.map(portal => <option key={portal.id} value={portal.id}>{portal.title}</option>)}
                </select>
                <button className="primary" disabled={!portalId}>Route inquiry</button>
            </form>}
            <div className="quick-history" ref={history} role="log" aria-label="Conversation messages">
                {thread.messages.map(([text, outgoing], index) =>
                    <div key={index} className={'bubble' + (outgoing ? ' out' : '')}>{text}</div>)}
            </div>
            {socialReply ? <SocialReplyComposer {...socialReply}/> : readOnly ? <p className="quick-caption">Read-only HighLevel preview · Replies are disabled</p> : <>
            <form onSubmit={event => {
                event.preventDefault()
                if (!draft.trim()) return
                onReply(draft.trim())
                setDraft('')
                input.current.focus()
            }}>
                <input ref={input} aria-label="Quick reply" placeholder="Write a reply…" value={draft}
                    onChange={event => setDraft(event.target.value)}/>
                <button className="primary" aria-label="Send quick reply" disabled={!draft.trim()}><Send/></button>
            </form>
            <p className="quick-caption">Demo reply · Saved in this browser</p>
            </>}
        </div>
    </dialog>
}
