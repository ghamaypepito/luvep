import { ServiceChoices } from './agreement-services'
import React, { useEffect, useRef, useState } from 'react'
import { Plus, X } from 'lucide-react'

export function VerificationForm({ icon, kind, person, records, connection, close, saved }) {
    const dialog = useRef(null)
    const [picked, setPicked] = useState([])
    const [replace, setReplace] = useState(false)
    const [agreement, setAgreement] = useState(null)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState('')
    const proposal = kind === 'proposal'
    const blocked = !proposal && records.agreementInReview
    const ready = proposal ? picked.length > 0 && (!records.hasShortlist || replace) : !!agreement

    useEffect(() => {
        const panel = dialog.current
        panel.showModal()
        return () => panel.close()
    }, [])

    async function submit(event) {
        event.preventDefault()
        if (!ready || busy || blocked) return
        setBusy(true)
        setError('')
        const details = proposal ? {
            program_ids: picked.map(item => item.id),
            reasons: Object.fromEntries(picked.map(item => [item.id, item.reason.trim()])),
            replace,
        } : agreement
        try {
            saved(await connection.submitForVerification(person.dbId, { kind, revision: records.revision, ...details }))
        } catch (e) {
            setError(e.message)
            setBusy(false)
        }
    }

    return <dialog className="proposal-details verification-form" ref={dialog} aria-labelledby="verification-title"
        onCancel={e => { e.preventDefault(); if (!busy) close() }}>
        <header>
            <div><h2 id="verification-title">New {kind}</h2><small>For {person.name}</small></div>
            <button type="button" aria-label="Close form" onClick={close} disabled={busy}><X size={18}/></button>
        </header>
        {blocked ? <p className="verification-blocked">An agreement is already in verification. Open it from Agreements to check its progress before creating another.</p> :
            <form onSubmit={submit}>
                <fieldset disabled={busy}>
                    {proposal ? <>
                        <Shortlist connection={connection} picked={picked} setPicked={setPicked}/>
                        {records.hasShortlist && <label className="replace-shortlist">
                            <input type="checkbox" checked={replace} onChange={e => setReplace(e.target.checked)}/>
                            Archive the current shortlist and reset the client’s selection. The new shortlist stays hidden until approved.
                        </label>}
                    </> : <AgreementFields icon={icon} options={records.serviceOptions} templates={records.templates} value={agreement} change={setAgreement}/>}
                </fieldset>
                <div className="verification-footer">
                    {error && <p role="alert">{error}</p>}
                    <small>Submitting starts an internal review. No email will be sent.</small>
                    <div className="assessment-actions">
                        <button type="button" onClick={close} disabled={busy}>Cancel</button>
                        <button type="submit" className="primary" disabled={!ready || busy}>{busy ? 'Submitting…' : 'Submit for verification'}</button>
                    </div>
                </div>
            </form>}
    </dialog>
}

function Shortlist({ connection, picked, setPicked }) {
    const [query, setQuery] = useState('')
    const [catalog, setCatalog] = useState(null)
    useEffect(() => {
        let active = true
        setCatalog(null)
        const timer = setTimeout(() => connection.educationPrograms(query)
            .then(data => { if (active) setCatalog(data) })
            .catch(() => { if (active) setCatalog({ error: true }) }), 200)
        return () => { active = false; clearTimeout(timer) }
    }, [query, connection])
    const available = catalog?.programs?.filter(option => !picked.some(item => item.id === option.id))
    return <>
        <label>Find a program · {picked.length} of 5 selected
            <input type="search" maxLength={100} placeholder="Search programs or schools" value={query}
                onKeyDown={e => { if (e.key === 'Enter') e.preventDefault() }}
                onChange={e => setQuery(e.target.value)}/>
        </label>
        {picked.length < 5 && <div className="verification-catalog">
            {!catalog && <small>Loading programs…</small>}
            {catalog?.error && <small role="alert">Unable to load programs. Try another search.</small>}
            {available?.length === 0 && <small>No more matches. Try another search.</small>}
            {available?.map(item => <button type="button" key={item.id} onClick={() => setPicked([...picked, { ...item, reason: '' }])}>
                <span>{item.title}{item.school && <small>{item.school}</small>}</span><Plus size={15}/>
            </button>)}
            {catalog?.hasMore && <small>Refine your search to see more results.</small>}
        </div>}
        {picked.map(item => <div className="verification-choice" key={item.id}>
            <div><b>{item.title}</b><button type="button" aria-label={'Remove ' + item.title}
                onClick={() => setPicked(picked.filter(other => item.id !== other.id))}><X size={16}/></button></div>
            <label>Why this program? (optional)
                <textarea rows={2} maxLength={1000} value={item.reason}
                    onChange={e => setPicked(picked.map(other => other.id === item.id ? { ...other, reason: e.target.value } : other))}/>
            </label>
        </div>)}
    </>
}

function AgreementFields({ icon, options, templates, value, change }) {
    const [category, setCategory] = useState('Philippines')
    const template = templates[value?.template]
    function select(key) {
        change(key ? { template: key, mode: 'single', services: templates[key].services,
            fees: Object.fromEntries(templates[key].items.map(item => [item.key, item.amount])) } : null)
    }
    return <>
        <label>Category
            <select value={category} onChange={e => { setCategory(e.target.value); change(null) }}>
                {[...new Set(Object.values(templates).map(item => item.category))].map(name => <option key={name}>{name}</option>)}
            </select>
        </label>
        <label>Agreement template
            <select value={value?.template || ''} onChange={e => select(e.target.value)}>
                <option value="">Select a template</option>
                {Object.entries(templates).filter(([, item]) => item.category === category)
                    .map(([key, item]) => <option key={key} value={key}>{item.label}</option>)}
            </select>
        </label>
        {template && <>
            <ServiceChoices options={options} values={value.services} icon={icon} change={services => change({ ...value, services })}/>
            {template.modes.length > 1 && <label>Applicant
                <select value={value.mode} onChange={e => change({ ...value, mode: e.target.value })}>
                    <option value="single">Single</option><option value="couple">Couple</option>
                </select>
            </label>}
            {template.items.map(item => <label key={item.key}>{item.label} ({item.key === 'pte_exam' ? 'USD · paid separately' : template.currency.toUpperCase()})
                <input type="number" required min={item.amount ? 1 : 0} max={99999999} readOnly={!item.amount}
                    value={value.fees[item.key]} onChange={e => change({ ...value, fees: { ...value.fees, [item.key]: e.target.value } })}/>
            </label>)}
            <small>{template.items.length ? 'Uses the template’s default payment details.' : 'No fee applies.'} The final PDF is generated on approval.</small>
        </>}
    </>
}
