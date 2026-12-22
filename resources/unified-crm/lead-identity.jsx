import React, { useEffect, useRef, useState } from 'react'
import { Search, UserPlus, X } from 'lucide-react'

export const normalizeEmail = value => (value ?? '').trim().toLowerCase()

function phoneKey(value) {
    return (value ?? '').replace(/\D/g, '').replace(/^00/, '')
}

function compareNumbers(left, right) {
    const a = phoneKey(left)
    const b = phoneKey(right)
    if (Math.min(a.length, b.length) < 8) return null
    if (a === b) return 'exact'
    const localA = a.replace(/^0/, '')
    const localB = b.replace(/^0/, '')
    if (Math.min(localA.length, localB.length) >= 8 &&
        (localA.endsWith(localB) || localB.endsWith(localA))) return 'possible'
    return null
}

export function findContactMatches(details, contacts) {
    const email = normalizeEmail(details.email)
    return contacts.flatMap(contact => {
        const reasons = []
        let exact = false
        const stored = contact.details ?? {}
        if (email && email === normalizeEmail(stored.email)) {
            exact = true
            reasons.push('Email matches')
        }
        for (const [key, label] of [['phone', 'Phone'], ['whatsapp', 'WhatsApp']]) {
            const comparisons = [stored.phone, stored.whatsapp].map(number => compareNumbers(details[key], number))
            if (comparisons.includes('exact')) {
                exact = true
                reasons.push(label + ' number matches')
            } else if (comparisons.includes('possible')) {
                reasons.push(label + ' may match with a different country code')
            }
        }
        return reasons.length ? [{ contact, reasons, exact }] : []
    }).sort((a, b) => Number(b.exact) - Number(a.exact))
}

export function LeadIdentityDialog({ name, initialDetails = {}, contacts, onCreate, onLink, onClose }) {
    const dialog = useRef(null)
    const [details, setDetails] = useState({ email: initialDetails.email ?? '', phone: initialDetails.phone ?? '', whatsapp: initialDetails.whatsapp ?? '' })
    const [checked, setChecked] = useState(false)
    const [error, setError] = useState('')
    const [saving, setSaving] = useState(false)
    const matches = checked ? findContactMatches(details, contacts) : []
    const hasExactMatch = matches.some(match => match.exact)

    useEffect(() => { dialog.current.showModal() }, [])

    function change(event) {
        setDetails({ ...details, [event.target.name]: event.target.value })
        setChecked(false)
        setError('')
    }

    async function submit(event) {
        event.preventDefault()
        if ([details.phone, details.whatsapp].some(value => value.trim() && (!/^[+0-9(). -]+$/.test(value) || !/^\d{8,15}$/.test(phoneKey(value))))) {
            setError('Enter a valid phone or WhatsApp number with 8 to 15 digits.')
            return
        }
        if (!checked) {
            setChecked(true)
            return
        }
        if (hasExactMatch) return
        if (saving) return
        setSaving(true)
        try {
            setError(await onCreate(details) || '')
        } finally {
            setSaving(false)
        }
    }

    return <dialog className="email-composer lead-identity" aria-labelledby="lead-identity-title" ref={dialog}
        onCancel={event => { event.preventDefault(); onClose() }}>
        <div className="email-composer-header">
            <UserPlus size={17}/><h2 id="lead-identity-title">Create lead</h2>
            <button type="button" aria-label="Close lead form" onClick={onClose}><X size={17}/></button>
        </div>
        <form className="email-composer-form lead-identity-form" onSubmit={submit}>
            <p>Enter the contact details for <b>{name}</b>, then check for an existing record.</p>
            <label>Email<input name="email" type="email" required autoFocus placeholder="name@example.com"
                value={details.email} onChange={change}/></label>
            <label>Phone<input name="phone" type="tel" placeholder="Optional, include country code"
                value={details.phone} onChange={change}/></label>
            <label>WhatsApp number<input name="whatsapp" type="tel" placeholder="Optional, include country code"
                value={details.whatsapp} onChange={change}/></label>
            {error && <p role="alert" className="engagement-error">{error}</p>}
            {checked && <div className="identity-results" aria-live="polite">
                {matches.length ? <>
                    <b>{hasExactMatch ? 'Existing contact found' : 'Possible match found'}</b>
                    <p>{hasExactMatch ? 'Choose the matching record to link this conversation.' :
                        'Review the possible match before creating a separate contact.'}</p>
                    {matches.map(({ contact, reasons }) => <div className="identity-match" key={contact.id}>
                        <div><b>{contact.name}</b><p>{contact.details?.email || 'No email on file'}</p><p>{reasons.join(' · ')}</p></div>
                        <button type="button" aria-label={'Link ' + contact.name} onClick={() => onLink(contact.id)}>Link contact</button>
                    </div>)}
                </> : <p>No matching contacts found.</p>}
            </div>}
            {!hasExactMatch && <div className="email-composer-footer">
                <button className="primary" disabled={saving}><Search size={15}/>{!checked ? 'Check for matches' : matches.length ? 'Create separate lead' : 'Create lead'}</button>
            </div>}
        </form>
    </dialog>
}

const leadSources = [
    ['manual', 'Manually added'], ['registration', 'Website registration'], ['referral', 'Referral'],
    ['phone-inquiry', 'Phone inquiry'], ['walk-in', 'Walk-in'], ['other', 'Other'],
]

export function ManualLeadDialog({ contacts, onCreate, onOpenContact, onClose }) {
    const dialog = useRef(null)
    const [details, setDetails] = useState({ firstName: '', lastName: '', email: '', phone: '', whatsapp: '', source: 'manual' })
    const [checked, setChecked] = useState(false)
    const [error, setError] = useState('')
    const [saving, setSaving] = useState(false)
    const matches = checked ? findContactMatches(details, contacts) : []
    const hasExactMatch = matches.some(match => match.exact)

    useEffect(() => { dialog.current.showModal() }, [])

    function change(event) {
        setDetails({ ...details, [event.target.name]: event.target.value })
        setChecked(false)
        setError('')
    }

    async function submit(event) {
        event.preventDefault()
        if (saving || hasExactMatch) return
        const cleaned = Object.fromEntries(Object.entries(details).map(([key, value]) => [key, value.trim()]))
        if (!cleaned.firstName) return setError('Enter the lead’s first name.')
        if (!cleaned.email && !cleaned.phone && !cleaned.whatsapp) return setError('Enter at least one email address or phone number.')
        if ([cleaned.phone, cleaned.whatsapp].some(value => value && (!/^[+0-9(). -]+$/.test(value) || !/^\d{8,15}$/.test(phoneKey(value))))) {
            return setError('Enter a valid phone or WhatsApp number with 8 to 15 digits.')
        }
        if (!checked) {
            setChecked(true)
            return
        }
        setSaving(true)
        try {
            setError(await onCreate(cleaned) || '')
        } catch (failure) {
            setError(failure.message)
        } finally {
            setSaving(false)
        }
    }

    return <dialog className="email-composer lead-identity manual-lead-dialog" aria-labelledby="manual-lead-title" ref={dialog}
        onCancel={event => { event.preventDefault(); if (!saving) onClose() }}>
        <div className="email-composer-header">
            <UserPlus size={17}/><h2 id="manual-lead-title">Add lead</h2>
            <button type="button" aria-label="Close add lead form" onClick={onClose} disabled={saving}><X size={17}/></button>
        </div>
        <form className="email-composer-form lead-identity-form" onSubmit={submit}>
            <p>Add an existing registration or inquiry to the queue. A service can be assigned from the contact page.</p>
            <label>First name<input name="firstName" autoFocus required maxLength={100} value={details.firstName} onChange={change} disabled={saving}/></label>
            <label>Last name<input name="lastName" maxLength={100} value={details.lastName} onChange={change} disabled={saving}/></label>
            <label>Source<select name="source" value={details.source} onChange={change} disabled={saving}>
                {leadSources.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </select></label>
            <label>Email<input name="email" type="email" maxLength={255} value={details.email} onChange={change} disabled={saving}/></label>
            <label>Phone<input name="phone" type="tel" maxLength={40} value={details.phone} onChange={change} disabled={saving}/></label>
            <label>WhatsApp<input name="whatsapp" type="tel" maxLength={40} value={details.whatsapp} onChange={change} disabled={saving}/></label>
            {error && <p className="engagement-error" role="alert">{error}</p>}
            {checked && <div className="identity-results" aria-live="polite">
                {matches.length ? <>
                    <b>{hasExactMatch ? 'Existing contact found' : 'Possible match found'}</b>
                    {matches.map(({ contact, reasons }) => <div className="identity-match" key={contact.id}>
                        <div><b>{contact.name}</b><p>{reasons.join(' · ')}</p></div>
                        <button type="button" onClick={() => onOpenContact(contact.id)}>Open contact</button>
                    </div>)}
                </> : <p>No matching contacts found.</p>}
            </div>}
            <div className="email-composer-footer">
                <button type="submit" className="primary" disabled={saving || hasExactMatch}>
                    {saving ? 'Adding…' : checked ? 'Create lead' : 'Check for matches'}
                </button>
                <button type="button" disabled={saving} onClick={onClose}>Cancel</button>
            </div>
        </form>
    </dialog>
}
