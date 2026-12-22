import React, { useEffect, useRef, useState } from 'react'
import { CalendarDays, Phone, X } from 'lucide-react'

const outcomes = ['Connected', 'Left voicemail', 'No answer', 'Wrong number']
const durations = [5, 10, 15, 20, 30, 45, 60, 90, 120]

function initialDate(meeting, existing) {
    const time = existing ? new Date(existing) : new Date()
    time.setSeconds(0, 0)
    if (meeting && !existing) time.setMinutes(time.getMinutes() + (30 - time.getMinutes() % 30))
    const local = new Date(time.getTime() - time.getTimezoneOffset() * 60000)
    return local.toISOString().slice(0, 16)
}

export function ContactEngagement({ kind, person, existing, onSave, onClose }) {
    const dialog = useRef(null)
    const meeting = kind === 'meeting'
    const title = existing ? 'Reschedule meeting' : meeting ? 'Schedule a meeting' : 'Log a call'
    const Icon = meeting ? CalendarDays : Phone
    const [error, setError] = useState('')

    useEffect(() => {
        dialog.current.showModal()
    }, [])

    function submit(event) {
        event.preventDefault()
        const form = new FormData(event.currentTarget)
        const name = String(form.get('subject') ?? '').trim()
        const start = new Date(String(form.get('when') ?? ''))
        const time = start.getTime()
        if (!Number.isFinite(time) || (meeting ? time <= Date.now() : time > Date.now())) {
            setError(meeting ? 'Choose a meeting time in the future.' : 'Choose a call time that has already passed.')
            return
        }
        if (meeting && !name) {
            setError('Enter a meeting title.')
            return
        }
        onSave({
            kind,
            title: meeting ? name : 'Call logged',
            text: String(form.get('notes') ?? '').trim(),
            at: (meeting ? new Date() : start).toISOString(),
            when: start.toISOString(),
            duration: Number(form.get('duration')),
            ...(meeting
                ? { location: String(form.get('location') ?? '').trim() }
                : { outcome: form.get('outcome'), direction: form.get('direction') }),
        })
    }

    return <dialog className="email-composer engagement-composer" ref={dialog} aria-labelledby="engagement-title"
        onCancel={event => { event.preventDefault(); onClose() }}>
        <div className="email-composer-header">
            <Icon size={17}/><h2 id="engagement-title">{title}</h2>
            <button type="button" aria-label="Close activity form" onClick={onClose}><X size={17}/></button>
        </div>
        <form className="email-composer-form engagement-form" onSubmit={submit} onChange={() => setError('')}>
            <p className="engagement-contact">Contact <b>{person.name}</b></p>
            {meeting && <label>Meeting title<input name="subject" defaultValue={existing?.title} required autoFocus={!existing} maxLength={120} placeholder="e.g. Study pathway consultation"/></label>}
            <label>{meeting ? 'Starts' : 'Call time'}<input name="when" type="datetime-local" required
                defaultValue={initialDate(meeting, existing?.when)} autoFocus={!meeting || !!existing}/></label>
            <label>Duration<select name="duration" defaultValue={existing?.duration ?? (meeting ? '30' : '15')}>
                {durations.map(minutes => <option key={minutes} value={minutes}>{minutes} min</option>)}
            </select></label>
            {meeting ? <label>Location or meeting link<input name="location" defaultValue={existing?.location} maxLength={240} placeholder="Optional"/></label> : <>
                <label>Direction<select name="direction" defaultValue="Outbound">
                    <option>Outbound</option><option>Inbound</option>
                </select></label>
                <label>Outcome<select name="outcome" defaultValue="Connected">
                    {outcomes.map(outcome => <option key={outcome}>{outcome}</option>)}
                </select></label>
            </>}
            <label className="email-body">Notes<textarea name="notes" defaultValue={existing?.text} rows={4} maxLength={2000} placeholder="Optional"/></label>
            {error && <p role="alert" className="engagement-error">{error}</p>}
            <div className="email-composer-footer">
                <button className="primary"><Icon size={15}/>{existing ? 'Save changes' : meeting ? 'Schedule meeting' : 'Save call'}</button>
                <span>{meeting ? 'Local demo · No invite is sent' : 'Saved to the contact timeline'}</span>
            </div>
        </form>
    </dialog>
}

export function CancelMeeting({ meeting, whenLabel, onConfirm, onClose }) {
    const dialog = useRef(null)

    useEffect(() => {
        dialog.current.showModal()
    }, [])

    return <dialog className="email-composer engagement-composer" ref={dialog} aria-labelledby="cancel-meeting-title"
        onCancel={event => { event.preventDefault(); onClose() }}>
        <div className="email-composer-header">
            <CalendarDays size={17}/><h2 id="cancel-meeting-title">Cancel meeting?</h2>
            <button type="button" aria-label="Close cancellation" onClick={onClose}><X size={17}/></button>
        </div>
        <div className="meeting-confirmation">
            <b>{meeting.title}</b>
            <p>{whenLabel}</p>
            <p>The cancellation will be recorded in Activity.</p>
            <div className="email-composer-footer">
                <button autoFocus onClick={onClose}>Keep meeting</button>
                <button className="meeting-danger" onClick={onConfirm}>Cancel meeting</button>
            </div>
        </div>
    </dialog>
}
