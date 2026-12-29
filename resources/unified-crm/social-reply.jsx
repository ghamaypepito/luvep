import React, { useRef, useState } from 'react'
import { Link2, Send, X } from 'lucide-react'

export function SocialReplySetup({ onLink, onDismiss, busy, error }) {
    return <section className="social-reply-setup" aria-label="HighLevel reply setup">
        <button type="button" className="social-reply-dismiss" aria-label="Dismiss HighLevel setup" onClick={onDismiss}><X size={14}/></button>
        <b>Link GoHighLevel to reply</b>
        <p>Use the same email as your Luvep login. If you need access, ask your administrator to add you to the Luvep location.</p>
        <button type="button" className="social-reply-action" disabled={busy} onClick={onLink}>
            <Link2 size={14}/>{busy ? 'Linking…' : 'Link GoHighLevel account'}
        </button>
        {error && <p role="alert">{error}</p>}
    </section>
}

const replyStatus = {
    checking: 'Checking GoHighLevel reply access…',
    not_linked: 'Link your GoHighLevel account to reply.',
    no_access: 'Your HighLevel account no longer has access to this location. Ask your administrator for access.',
    conversations_disabled: 'Ask your administrator to enable Conversations for your HighLevel account.',
    unverified: 'Could not verify your HighLevel access.',
    unavailable: 'The HighLevel inbox connection is unavailable.',
}

export function SocialReplyComposer({ status, onLink, onCheck, onSend, busy, linkError }) {
    const [draft, setDraft] = useState('')
    const [sending, setSending] = useState(false)
    const [notice, setNotice] = useState('')
    const inFlight = useRef(false)
    const requestId = useRef(null)
    const canReply = status === 'verified'
    const canCheck = ['no_access', 'conversations_disabled', 'unverified', 'unavailable'].includes(status)

    async function send(event) {
        event.preventDefault()
        if (!canReply || !draft.trim() || inFlight.current) return
        inFlight.current = true
        setSending(true)
        setNotice('')
        requestId.current ??= crypto.randomUUID()
        try {
            await onSend(draft.trim(), requestId.current)
            setDraft('')
            requestId.current = null
        } catch (error) {
            if (error.httpStatus && error.httpStatus < 500 && error.httpStatus !== 409) requestId.current = null
            setNotice(error.message)
        } finally {
            inFlight.current = false
            setSending(false)
        }
    }

    return <div className="social-reply-composer">
        {canReply ? <form onSubmit={send}>
            <input aria-label="Reply through GoHighLevel" placeholder="Write a reply…" maxLength={2000}
                value={draft} readOnly={sending} onChange={event => {
                    setDraft(event.target.value)
                    setNotice('')
                    requestId.current = null
                }}/>
            <button type="submit" className="primary" aria-label="Send reply through GoHighLevel" disabled={sending || !draft.trim()}>
                {sending ? 'Sending…' : <Send size={16}/>}
            </button>
        </form> : <div className="social-reply-unavailable">
            <p role="status">{replyStatus[status]}</p>
            {status === 'not_linked' && <button type="button" className="social-reply-action" disabled={busy} onClick={onLink}>
                <Link2 size={14}/>{busy ? 'Linking…' : 'Link GoHighLevel account'}
            </button>}
            {canCheck && <button type="button" className="social-reply-action" onClick={onCheck}>Check access again</button>}
        </div>}
        {(notice || linkError) && <p className="social-reply-error" role="alert">{notice || linkError}</p>}
    </div>
}
