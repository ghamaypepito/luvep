import React, { useEffect, useId, useLayoutEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { activityFieldValue, activityPreviewLimit, emailActivityEntry, newestActivity, timeAgo } from './shared-activity'
import { findActivityTarget } from './timeline'

export function LastActivityLink({ entry, recent, activityCount, now, contactId, loadEmails, onOpen, allActivityHref }) {
    const { label, at, time } = entry
    const [showPreview, setShowPreview] = useState(false)
    const [emails, setEmails] = useState([])
    const anchor = useRef(null)
    const preview = useRef(null)
    const previewId = useId()
    const openingFromKeyboard = useRef(false)
    const returningFocus = useRef(false)
    const openPreview = () => {
        if (!returningFocus.current) setShowPreview(true)
    }

    function closePreview(restoreFocus = false) {
        if (restoreFocus) {
            returningFocus.current = true
            anchor.current?.focus({ preventScroll: true })
            returningFocus.current = false
        }
        setShowPreview(false)
    }

    function enterPreview(event) {
        if (event.key !== 'ArrowDown' && (event.key !== 'Tab' || event.shiftKey || !showPreview)) return
        event.preventDefault()
        const first = preview.current?.querySelector('button')
        if (first) first.focus({ preventScroll: true })
        else {
            openingFromKeyboard.current = true
            setShowPreview(true)
        }
    }

    function openEntry(id) {
        closePreview()
        onOpen(id)
    }
    const emailEntries = emails.map(emailActivityEntry).filter(Boolean)
    const combined = [
        ...recent.filter(item => !item.email || !findActivityTarget(emailEntries, item.id)),
        ...emailEntries,
    ]
    const entries = newestActivity(combined)
    const hasMore = activityCount - recent.length + combined.length > activityPreviewLimit

    useEffect(() => {
        if (!showPreview || !loadEmails) return
        let active = true
        const timer = window.setTimeout(() => {
            loadEmails(contactId).then(result => {
                if (active) setEmails(result)
            }).catch(() => {})
        }, 300)
        return () => {
            active = false
            window.clearTimeout(timer)
        }
    }, [showPreview, loadEmails, contactId])

    useLayoutEffect(() => {
        if (!showPreview) return
        const popup = preview.current
        const rect = anchor.current.getBoundingClientRect()
        popup.style.maxHeight = ''
        const padding = 8
        const above = rect.top - padding
        const below = window.innerHeight - rect.bottom - padding
        const placeBelow = popup.offsetHeight <= below || below >= above
        popup.style.maxHeight = Math.max(0, placeBelow ? below : above) + 'px'
        popup.style.left = Math.max(padding, Math.min(rect.left, window.innerWidth - popup.offsetWidth - padding)) + 'px'
        popup.style.top = (placeBelow ? rect.bottom : rect.top - popup.offsetHeight) + 'px'
        if (openingFromKeyboard.current) {
            openingFromKeyboard.current = false
            popup.querySelector('button')?.focus({ preventScroll: true })
        }
    }, [showPreview, emails, recent.length])

    useEffect(() => {
        if (!showPreview) return
        const dismiss = () => setShowPreview(false)
        const escape = event => {
            if (event.key !== 'Escape') return
            if (preview.current?.contains(document.activeElement)) {
                event.preventDefault()
                returningFocus.current = true
                anchor.current?.focus({ preventScroll: true })
                returningFocus.current = false
            }
            dismiss()
        }
        const onScroll = event => {
            if (event.target !== preview.current) dismiss()
        }
        document.addEventListener('keydown', escape)
        window.addEventListener('scroll', onScroll, true)
        window.addEventListener('resize', dismiss)
        return () => {
            document.removeEventListener('keydown', escape)
            window.removeEventListener('scroll', onScroll, true)
            window.removeEventListener('resize', dismiss)
        }
    }, [showPreview])

    function leave(event) {
        const next = event.relatedTarget
        if (next instanceof Node && (anchor.current?.contains(next) || preview.current?.contains(next))) return
        if (event.type === 'mouseleave' && preview.current?.contains(document.activeElement)) return
        closePreview()
    }

    return <>
        <button ref={anchor} className="grid-last-activity" onClick={() => openEntry(entry.id)}
            aria-controls={showPreview ? previewId : undefined} aria-expanded={showPreview} aria-keyshortcuts="ArrowDown"
            onMouseEnter={openPreview} onMouseLeave={leave} onFocus={openPreview} onBlur={leave} onKeyDown={enterPreview}>
            <span>{label}</span>
            <time dateTime={at}>{timeAgo(time, now)}</time>
        </button>
        {showPreview && createPortal(<div ref={preview} id={previewId} role="dialog" aria-label="Recent activity" className="grid-activity-preview"
            onMouseLeave={leave} onBlur={leave} onKeyDown={event => {
                if (event.key !== 'Tab') return
                const controls = preview.current.querySelectorAll('button, a[href]')
                const edge = event.shiftKey ? controls[0] : controls[controls.length - 1]
                if (event.target === edge) {
                    event.preventDefault()
                    closePreview(true)
                }
            }}>
            <ol className="activity-preview-history" aria-label="Recent activity">
                {entries.map(({ id, label: title, at: occurredAt, time: timestamp, actor, changes, preview: summary }, index) =>
                    <li key={id ?? index}>
                        <button type="button" className="activity-preview-heading" onClick={() => openEntry(id)}>
                            <b>{title}</b><time dateTime={occurredAt}>{timeAgo(timestamp, now)}</time>
                        </button>
                        {actor && <p>Changed by {actor}</p>}
                        {summary?.heading && <b className="activity-preview-subject">{summary.heading}</b>}
                        {summary?.detail && <p>{summary.detail}</p>}
                        {summary?.text && <p className="activity-preview-text">{summary.text}</p>}
                        {!!changes?.length && <dl>{changes.slice(0, 3).map(({ label: field, old, new: value, privateValues }, changeIndex) => <div key={changeIndex}>
                            <dt>{field}</dt>
                            <dd>{privateValues ? 'Updated' : <>
                                <span className="sr-only">Previous value </span>{activityFieldValue(old)}
                                <span aria-hidden="true"> → </span>
                                <span className="sr-only">New value </span><b>{activityFieldValue(value)}</b>
                            </>}</dd>
                        </div>)}</dl>}
                        {changes?.length > 3 && <p>{changes.length - 3} more in Activity</p>}
                    </li>
                )}
            </ol>
            {hasMore && <a className="activity-preview-all" href={allActivityHref()} onClick={event => {
                if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return
                event.preventDefault()
                openEntry()
            }}>View all activity</a>}
        </div>, document.body)}
    </>
}
