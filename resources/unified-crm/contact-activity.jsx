import { previewInvoice } from './contact-payments'
import { contactTimelineEvents, conversationTimelineEvents, emailActivityId, findActivityTarget } from './timeline'
import { resolveFileActivity, filesByRequirement } from './file-activity'
import { activityFieldValue, timeAgo } from './shared-activity'
import { EmailSignature, signatureLines } from './email-signature'
import React, { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { CalendarClock, CalendarDays, ClipboardList, FileText, Mail, MessageCircle, NotebookPen, Phone, Send, X, Reply, Forward } from 'lucide-react'

const filters = [
    ['All', null], ['Emails', 'email'], ['Chats', 'chat'],
    ['Notes', 'note'], ['Calls', 'call'], ['Meetings', 'meeting'], ['Updates', 'update'],
]
const icons = { email: Mail, chat: MessageCircle, note: NotebookPen, update: CalendarClock, task: ClipboardList, call: Phone, meeting: CalendarDays, 'meeting-change': CalendarDays }
const eventLabels = { task: 'Task', update: 'Contact update', call: 'Call', meeting: 'Meeting scheduled', 'meeting-change': 'Meeting update', note: 'Note' }

export function stamp(value) {
    return value ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : ''
}

export function ContactActivity({ invoices = [], person, threads, channels, onConversation, onEmail, activityId, emailHistoryReady, providerEmails = [], leadActivity = [], canForward = true, files = [], onFilePreview, onEducationRecord, onProgramNote }) {
    const [filter, select] = useState(null)
    const [now, setNow] = useState(Date.now)
    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 60000)
        return () => window.clearInterval(timer)
    }, [])
    const activeEntry = useRef(null)
    const filesByBatch = new Map()
    const requirementFiles = filesByRequirement(files.filter(file => file.previewUrl || file.downloadUrl))
    for (const file of files) {
        if (!file.uploadBatch) continue
        const batch = filesByBatch.get(file.uploadBatch) ?? []
        batch.push(file)
        filesByBatch.set(file.uploadBatch, batch)
    }
    const notesLogged = new Set(person.timeline?.filter(event => event.kind === 'note').map(event => event.text))
    const events = [
        ...leadActivity,
        ...contactTimelineEvents(person.timeline),
        ...person.notes.filter(note => !notesLogged.has(note)).map(note => ({ kind: 'note', title: 'Internal note', text: note })),
        ...[...(person.emails ?? []), ...providerEmails].map(email => ({ id: emailActivityId(email), kind: 'email', title: email.subject, at: email.at, email })),
        ...threads.flatMap(({ thread, index }) => conversationTimelineEvents(thread, index, channels[thread.ch])),
    ].sort((a, b) => (Date.parse(b.at) || 0) - (Date.parse(a.at) || 0))
    const fileLinks = onFilePreview ? resolveFileActivity(events, files) : new Map()
    const target = findActivityTarget(events, activityId)
    const matchedId = target?.id
    useLayoutEffect(() => {
        if (!matchedId || !activeEntry.current) return
        activeEntry.current.focus({ preventScroll: true })
        activeEntry.current.scrollIntoView({ block: 'nearest' })
    }, [matchedId])
    const visible = events.filter(event => !filter || event.kind === filter || (filter === 'update' && event.kind === 'task') || (filter === 'meeting' && event.kind === 'meeting-change'))

    return <>
        <div className="activity-filters" aria-label="Activity type">
            {filters.map(([label, value]) => <button key={label} aria-pressed={filter === value} onClick={() => select(value)}>{label}</button>)}
        </div>
        {emailHistoryReady && activityId?.startsWith('email-') && !target && <p role="status">This email couldn’t be found in the loaded history.</p>}
        <ol className="contact-timeline">
            {visible.map((event, index) => {
                const Icon = event.filename ? FileText : icons[event.kind]
                const email = event.email
                const invoice = event.invoiceId && onFilePreview && invoices.find(row => row.id === event.invoiceId)
                const pdfUrl = event.signedPdfUrl || event.approvalPdfUrl
                const recordPdf = pdfUrl && onFilePreview && {
                    id: pdfUrl, previewUrl: pdfUrl, mime: 'application/pdf',
                    name: event.approvalFilename || (/\.pdf$/i.test(event.recordName) ? event.recordName : event.recordName + ' — Signed.pdf'),
                }
                const changedFile = fileLinks.get(event.id)
                const linked = requirementFiles.get(event.checklistKey)
                const attachedFiles = filesByBatch.get(event.uploadBatch) ?? []
                const highlighted = target === event
                const occurred = Date.parse(event.at)
                const exactTime = Number.isFinite(occurred) ? stamp(event.at) : null
                const showNew = email?.incoming && occurred <= now && now - occurred < 86400000
                return <li className={'timeline-entry timeline-' + event.kind} key={event.id ?? email?.id ?? index}
                    ref={highlighted ? activeEntry : undefined} tabIndex={highlighted ? -1 : undefined} data-highlighted={highlighted || undefined}>
                    <span className="timeline-icon"><Icon size={16}/></span>
                    <div>
                        <div className="timeline-meta">
                            <span>{email ? (email.incoming ? 'Email received' : email.source ? 'Email sent' : 'Demo email sent')
                                : event.channel ?? (event.filename ? 'File activity' : eventLabels[event.kind])}</span>
                            {exactTime && <span className="timeline-timing">
                                {showNew && <span className="timeline-new" title="Received within the last 24 hours">New</span>}
                                <time dateTime={event.at} title={exactTime}>{timeAgo(occurred, now)}</time>
                            </span>}
                        </div>
                        {email ? <details className="timeline-email" open={highlighted || undefined}>
                            <summary>{event.title}</summary>
                            <p>{email.incoming ? 'From ' + email.from : 'To ' + email.to}</p>
                            {!!email.cc?.length && <p>CC {Array.isArray(email.cc) ? email.cc.join(', ') : email.cc}</p>}
                            {email.source && <p>{email.incoming ? 'Received via ' + email.source :
                                email.actor ? 'Sent by ' + email.actor + ' · ' + email.source :
                                'Sent via HighLevel · ' + (email.from || 'Staff identity unavailable')}</p>}
                            <div className="timeline-message">{email.body}</div>
                            <div className="mail-actions">
                                <button onClick={() => onEmail('reply', email)}><Reply size={15}/> Reply</button>
                                {canForward && email.senderKey !== 'gmail' && <button onClick={() => onEmail('forward', email)}><Forward size={15}/> Forward</button>}
                            </div>
                        </details> : <>
                            <b>{event.title}</b>
                            {changedFile ? <button className="timeline-file-link" type="button" aria-haspopup="dialog"
                                onClick={() => onFilePreview(changedFile)}>
                                <FileText size={14} aria-hidden="true"/>{event.filename}
                            </button> : event.filename && <p className="timeline-filename">{event.filename}</p>}
                            {invoice ? <div className="timeline-message payment-activity">
                                <button type="button" className="timeline-file-link" aria-haspopup="dialog"
                                    title="Preview current invoice" onClick={() => previewInvoice(invoice, onFilePreview)}>
                                    <FileText size={14} aria-hidden="true"/>{invoice.number}
                                </button>
                                <span>{event.recordName.startsWith(invoice.number + ' · ')
                                    ? event.recordName.slice(invoice.number.length + 3) : event.recordName}</span>
                            </div> : recordPdf ? <button className="timeline-file-link" type="button" aria-haspopup="dialog"
                                title={event.signedPdfUrl ? 'View signed PDF' : 'View approved PDF'} onClick={() => onFilePreview(recordPdf, [recordPdf])}>
                                <FileText size={14} aria-hidden="true"/>{event.recordName}
                            </button> : event.programNote && onProgramNote ? <button className="timeline-file-link" type="button"
                                aria-haspopup="dialog" title="Open current program note" onClick={() => onProgramNote(event.programNote)}>
                                <NotebookPen size={14} aria-hidden="true"/>{event.recordName}
                            </button> : event.educationRecord && onEducationRecord ? <button className="timeline-file-link" type="button"
                                aria-haspopup="dialog" onClick={() => onEducationRecord({
                                    ...event.educationRecord,
                                    changedFields: event.changes?.map(change => change.field ?? change.label) ?? [],
                                })}>
                                {event.recordName}
                            </button> : event.recordName && <p className="timeline-message">{event.recordName}</p>}
                            {event.noEmail && <small>No email sent</small>}
                            {event.signedAt ? <p>Signed by {event.actor} · <time dateTime={event.signedAt}>{stamp(event.signedAt)}</time></p>
                                : event.actor && <p>{event.recordDeleted ? 'Deleted by' : event.recordAdded ? 'Added by' : 'Changed by'} {event.actor}</p>}
                            {event.kind === 'note' && event.changes?.length ? <dl className="timeline-field-changes">
                                <div><dt>Previous note</dt><dd>{event.recordAdded ? 'No previous note' : event.changes[0].old}</dd></div>
                                <div><dt>New note</dt><dd>{event.changes[0].new}</dd></div>
                            </dl> : event.changes && <dl className="timeline-field-changes">
                                {event.changes.map(({ label, old, new: value, privateValues }, index) => <div key={index}>
                                    <dt>{linked && onFilePreview
                                        ? <button type="button" className="timeline-file-link" aria-haspopup="dialog"
                                            title={linked.length === 1 ? linked[0].name : 'Preview ' + linked.length + ' linked files'}
                                            onClick={() => onFilePreview(linked[0], linked)}>
                                            <FileText size={14} aria-hidden="true"/>{label}
                                        </button>
                                        : label}</dt>
                                    <dd>{privateValues ? 'Updated' : <>
                                        {!event.recordAdded && <><span className="sr-only">Previous value </span>{activityFieldValue(old)} <span aria-hidden="true">→</span><span className="sr-only"> New value </span> </>}
                                        <strong>{activityFieldValue(value)}</strong>
                                    </>}</dd>
                                </div>)}
                            </dl>}
                            {event.kind === 'call' && <p>{event.direction} · {event.outcome} · {event.duration} min</p>}
                            {event.kind === 'meeting' && <p>
                                <time dateTime={event.when}>{stamp(event.when)}</time> · {event.duration} min
                                {event.location && <> · {event.location}</>}
                            </p>}
                            {attachedFiles.length && onFilePreview ? <ul className="timeline-upload-files">
                                {attachedFiles.map(file => <li key={file.id}>
                                    <button type="button" aria-haspopup="dialog" onClick={() => onFilePreview(file)}>
                                        <FileText size={14} aria-hidden="true"/>{file.name}
                                    </button>
                                </li>)}
                            </ul> : event.text && <p className="timeline-message">{event.text}</p>}
                            {event.channel && <button onClick={() => onConversation(event.index)} aria-haspopup="dialog">Open chat <MessageCircle size={13}/></button>}
                        </>}
                    </div>
                </li>
            })}
        </ol>
        {!visible.length && <p>No activity of this type yet.</p>}
    </>
}

export function EmailComposer({ account, initial, person, connected = false, canSend = false, canSendGmail = false, canCopy = true, onSend, onClose }) {
    const dialog = useRef(null)
    const [recipient, setRecipient] = useState(initial.to ?? person.details?.email ?? '')
    const [subject, setSubject] = useState(initial.subject ?? '')
    const forwarding = initial.mode === 'forward'
    const [selectedSender, setSelectedSender] = useState(null)
    const originalSender = initial.original ? initial.original.senderKey ?? 'shared' : null
    const senderKey = originalSender ?? selectedSender ?? (canSendGmail && !canSend ? 'gmail' : 'shared')
    const senderAvailable = senderKey === 'gmail'
        ? canSendGmail && (!initial.original || initial.original.mailbox === account?.gmailAddress)
        : canSend
    const [cc, setCc] = useState(null)
    const [bcc, setBcc] = useState(null)
    const [body, setBody] = useState('')
    const [includeSignature, setIncludeSignature] = useState(initial.mode === 'new' ? account?.newMail : account?.replies)
    const hasSignature = signatureLines(account).length > 0 || !!account?.logoUrl
    const addresses = value => value ? value.split(',').map(item => item.trim()).filter(Boolean) : []
    const [saveAddress, setSaveAddress] = useState(false)
    const [error, setError] = useState('')
    const [sending, setSending] = useState(false)
    const [requestId] = useState(() => crypto.randomUUID())
    const addressChanged = recipient.trim() !== (person.details?.email ?? '')

    useEffect(() => {
        dialog.current.showModal()
    }, [])

    return <dialog className="email-composer" ref={dialog} aria-labelledby="email-composer-title"
        onCancel={event => { event.preventDefault(); onClose() }}>
        <div className="email-composer-header">
            <Mail size={17}/><h2 id="email-composer-title">{forwarding ? 'Forward email' : initial.mode === 'reply' ? 'Reply to ' + person.name : 'Email ' + person.name}</h2>
            <button type="button" aria-label="Close email composer" onClick={onClose}><X size={17}/></button>
        </div>
        <form className="email-composer-form" onSubmit={async event => {
            event.preventDefault()
            if (!subject.trim() || !body.trim() || sending || (connected && !senderAvailable)) return
            const recipients = [recipient.trim(), ...addresses(cc), ...addresses(bcc)].map(item => item.toLowerCase())
            if (new Set(recipients).size !== recipients.length) return setError('Use each address only once across To, CC and BCC.')
            setError('')
            setSending(true)
            const failure = await onSend({ requestId, senderKey, mode: initial.mode, originalId: initial.original?.id,
                includeSignature: !!includeSignature && hasSignature, cc: addresses(cc), bcc: addresses(bcc), to: recipient.trim(), subject: subject.trim(), body: body.trim() + (!connected && forwarding ? '\n\n---------- Forwarded message ----------\n' + initial.original.body : ''), at: new Date().toISOString() },
                addressChanged && saveAddress)
            if (failure) setError(failure)
            setSending(false)
        }}>
            {connected && <label>From
                <select value={senderKey} onChange={event => setSelectedSender(event.target.value)} disabled={!!originalSender || sending}>
                    <option value="shared">{account?.staffSender ? 'Business' : 'Shared'} · {account?.sender || 'Unavailable'}</option>
                    {(account?.gmailAddress || originalSender === 'gmail') && <option value="gmail">
                        Gmail · {originalSender === 'gmail' ? initial.original.mailbox : account.gmailAddress}
                    </option>}
                </select>
            </label>}
            <div className="mail-recipients">
            <label>To<input required readOnly={connected && !forwarding} type="email" value={recipient} autoFocus={!recipient}
                placeholder="name@example.com" onChange={event => setRecipient(event.target.value)}/></label>
            {canCopy && cc === null && <button type="button" onClick={() => setCc('')}>CC</button>}
            {canCopy && bcc === null && <button type="button" onClick={() => setBcc('')}>BCC</button>}
            </div>
            {[[cc, setCc, 'CC'], [bcc, setBcc, 'BCC']].map(([value, update, name]) => value !== null &&
                <div className="mail-recipients" key={name}>
                    <label>{name}<input type="email" multiple autoFocus value={value} placeholder="Separate addresses with commas"
                        onChange={event => update(event.target.value)}/></label>
                    <button type="button" aria-label={'Remove ' + name} onClick={() => update(null)}><X size={14}/></button>
                </div>)}
            {!connected && !forwarding && addressChanged && <label className="save-address">
                <input type="checkbox" checked={saveAddress} onChange={event => setSaveAddress(event.target.checked)}/>
                Save this email address to the contact
            </label>}
            <label>Subject<input required value={subject} autoFocus={!!recipient && !subject} onChange={event => setSubject(event.target.value)}/></label>
            <label className="email-body">Message<textarea required rows={7} value={body} autoFocus={!!recipient && !!subject}
                onChange={event => setBody(event.target.value)}/></label>
            {hasSignature && <div className="composer-signature">
                <label><input type="checkbox" checked={!!includeSignature} onChange={e => setIncludeSignature(e.target.checked)}/>Include signature</label>
                {includeSignature && <div className="signature-preview"><EmailSignature account={account}/></div>}
            </div>}
            {initial.original && <details className="mail-original">
                <summary>{forwarding ? 'Forwarding this email only' : 'Replying in this thread'} · {initial.original.subject}</summary>
                <div className="timeline-message">{initial.original.body}</div>
            </details>}
            {error && <p role="alert" className="engagement-error">{error}</p>}
            <div className="email-composer-footer">
                <button className="primary" disabled={sending || (connected && !senderAvailable) || !recipient.trim() || !subject.trim() || !body.trim()}><Send size={15}/> {connected ? "Send email" : "Send demo email"}</button>
                <span>{connected ? (senderAvailable ? "Only authorized recipients can receive email" : "Sending from this address is unavailable") : "Saved to this contact’s activity"}</span>
            </div>
        </form>
    </dialog>
}
