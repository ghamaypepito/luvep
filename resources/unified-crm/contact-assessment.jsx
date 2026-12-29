import React, { useEffect, useState } from 'react'
import { HeartPulse, IdCard, LockKeyhole, ShieldCheck, Users } from 'lucide-react'

const samplePassport = 'DEMO1234'

function AssessmentSection({ title, icon: Icon, fields }) {
    return <section className="record-block assessment-section" aria-label={title}>
        <div className="record-heading"><Icon size={17} aria-hidden="true"/><h3>{title}</h3></div>
        <dl>{fields.map(([name, value]) => <div key={name}><dt>{name}</dt><dd>{value}</dd></div>)}</dl>
    </section>
}

function SampleAssessment({ name }) {
    const [showNumber, setShowNumber] = useState(false)

    return <section className="contact-assessment" aria-labelledby="contact-assessment-title">
        <header className="record-block assessment-header">
            <div>
                <h2 id="contact-assessment-title" tabIndex={-1}>Assessment</h2>
                <p>Linked to {name}</p>
            </div>
            <span className="assessment-sample"><LockKeyhole size={13} aria-hidden="true"/> Sample data</span>
        </header>
        <div className="assessment-sections">
            <AssessmentSection title="Passport & identification" icon={IdCard} fields={[
                ['Passport number', <div className="assessment-number">
                    <span>{showNumber ? samplePassport : '•••• 1234'}</span>
                    <button type="button" aria-pressed={showNumber} onClick={() => setShowNumber(value => !value)}>
                        {showNumber ? 'Hide sample number' : 'Show sample number'}
                    </button>
                </div>],
                ['Issuing country', 'Philippines'],
                ['Expiry', 'August 2030'],
                ['Document check', 'Awaiting review'],
            ]}/>
            <AssessmentSection title="Family & dependants" icon={Users} fields={[
                ['Partner included', 'Yes'],
                ['Dependent children', '1'],
                ['Family plans', 'Partner and child may join later'],
            ]}/>
            <AssessmentSection title="Health" icon={HeartPulse} fields={[
                ['Health declaration', 'Awaiting response'],
                ['Supporting documents', 'Not collected'],
            ]}/>
            <AssessmentSection title="Character & visa history" icon={ShieldCheck} fields={[
                ['Character declaration', 'No matters declared'],
                ['Previous visa refusal', 'Not answered'],
                ['Police certificate', 'Awaiting review'],
            ]}/>
        </div>
        <p className="assessment-note">Read-only mockup. These details are fictional and aren’t saved to the contact.</p>
    </section>
}

const assessmentSections = [
    ['Passport & identification', IdCard, [
        ['has_passport', 'Has passport', 'choice'],
        ['passport_number', 'Passport number'],
        ['passport_issuing_country', 'Issuing country'],
        ['passport_issue_date', 'Issue date', 'date'],
        ['passport_expiry', 'Expiry date', 'date'],
    ]],
    ['Family & dependants', Users, [
        ['has_children', 'Has children', 'choice'],
        ['number_of_children', 'Number of children', 'number'],
        ['dependent_children_notes', 'Children and dependants notes', 'textarea'],
        ['has_dependent_partner', 'Has a dependent partner', 'choice'],
        ['partner_in_nz', 'Partner currently in New Zealand', 'choice'],
        ['intends_to_bring_family', 'Intends to bring family', 'choice'],
    ]],
    ['Health', HeartPulse, [
        ['has_health_disclosure', 'Health disclosure', 'yes-no'],
        ['health_disclosure_notes', 'Health disclosure notes', 'textarea'],
    ]],
    ['Character & visa history', ShieldCheck, [
        ['has_character_disclosure', 'Character disclosure', 'yes-no'],
        ['character_disclosure_notes', 'Character disclosure notes', 'textarea'],
        ['has_been_declined_visa', 'Previous visa refusal', 'yes-no'],
        ['declined_visa_details', 'Visa refusal details', 'textarea'],
        ['has_criminal_record', 'Criminal record', 'yes-no'],
        ['criminal_record_details', 'Criminal record details', 'textarea'],
        ['meets_184_day_rule_two_years', 'Meets 184-day NZ presence rule (two years)', 'choice'],
    ]],
]

export function formatValue(value) {
    if (typeof value === 'boolean') return value ? 'Yes' : 'No'
    return value == null || value === '' ? '—' : value
}

export function ProfileInput({ field, label, type, options, required, value, error, onChange, min, max, step }) {
    const errorId = 'assessment-error-' + field
    const props = { id: 'profile-' + field, value: value ?? '', required, 'aria-invalid': Boolean(error),
        'aria-describedby': error ? errorId : undefined }
    return <label className="assessment-field" htmlFor={props.id}>
        {label}
        {options ? <select {...props} onChange={event => onChange(event.target.value || null)}>
            <option value="">Not recorded</option>
            {value && !options.includes(value) && <option value={value}>{value}</option>}
            {options.map(option => <option key={option}>{option}</option>)}
        </select> : ['choice', 'yes-no'].includes(type) ? <select {...props} value={value == null ? '' : String(value)}
            onChange={event => onChange(event.target.value === '' ? null : event.target.value === 'true')}>
            {type === 'choice' && <option value="">Not recorded</option>}
            <option value="true">Yes</option><option value="false">No</option>
        </select> : type === 'textarea' ? <textarea {...props} rows={3}
            onChange={event => onChange(event.target.value || null)}/> : <input {...props} type={type ?? 'text'}
            autoComplete="off" min={min} max={max} step={step}
            onChange={event => onChange(event.target.value === '' ? null : type === 'number' ? event.target.valueAsNumber : event.target.value)}/>}
        {error && <span id={errorId} className="assessment-field-error">{error}</span>}
    </label>
}

export function useProfileRecord(load) {
    const [attempt, setAttempt] = useState(0)
    const [result, setResult] = useState(null)
    const [loadError, setLoadError] = useState('')
    useEffect(() => {
        if (!load) return
        let active = true
        setLoadError('')
        setResult(null)
        load().then(value => {
            if (active) setResult(value)
        }).catch(() => {
            if (active) setLoadError('This contact information could not be loaded.')
        })
        return () => { active = false }
    }, [load, attempt])
    const retry = React.useCallback(() => setAttempt(attempt => attempt + 1), [])
    return { result, setResult, loadError, retry }
}

export function LoadingProfile({ error, retry }) {
    if (error) return <div className="record-block">
        <p role="alert">{error}</p><button type="button" onClick={retry}>Try again</button>
    </div>
    return <p className="assessment-note" role="status">Loading contact information…</p>
}

export function ContactAssessment({ person, connection, onSaved }) {
    return connection
        ? <ConnectedAssessment key={person.dbId} person={person} connection={connection} onSaved={onSaved}/>
        : <SampleAssessment name={person.name}/>
}

function ConnectedAssessment({ person, connection, onSaved }) {
    const load = React.useCallback(() => connection.assessment(person.dbId), [connection, person.dbId])
    const { result, setResult, loadError, retry } = useProfileRecord(load)
    const [original, setOriginal] = useState(null)
    const [draft, setDraft] = useState(null)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState(null)
    const [notice, setNotice] = useState('')

    async function edit() {
        setBusy(true)
        setError(null)
        setNotice('')
        try {
            const record = await connection.assessment(person.dbId, true)
            setOriginal(record)
            setDraft(record.fields)
        } catch (failure) {
            setError(failure)
        } finally {
            setBusy(false)
        }
    }

    function cancel() {
        setDraft(null)
        setOriginal(null)
        setError(null)
    }

    async function save(event) {
        event.preventDefault()
        const fields = Object.fromEntries(Object.entries(draft).filter(([key, value]) => value !== original.fields[key]))
        if (!Object.keys(fields).length) {
            cancel()
            return
        }
        setError(null)
        setBusy(true)
        try {
            const saved = await connection.saveAssessment(person, { version: original.version, fields })
            setResult(saved)
            cancel()
            setNotice('Assessment saved.')
            onSaved()
        } catch (failure) {
            setError(failure)
        } finally {
            setBusy(false)
        }
    }

    return <section className="contact-assessment" aria-labelledby="contact-assessment-title">
        <header className="record-block assessment-header">
            <div><h2 id="contact-assessment-title" tabIndex={-1}>Assessment</h2><p>Linked to {person.name}</p></div>
            {!draft && result && <button className="assessment-action" type="button" onClick={edit} disabled={busy}>
                {busy ? 'Opening…' : 'Edit assessment'}
            </button>}
        </header>
        {notice && <p role="status" className="email-notice">{notice}</p>}
        {error && <p role="alert" className="assessment-note assessment-field-error">{error.fields ? 'Check the highlighted fields.' : error.message}</p>}
        {error?.httpStatus === 409 && <button type="button" className="assessment-action" onClick={() => { cancel(); retry() }}>Reload assessment</button>}
        {!result ? <LoadingProfile error={loadError} retry={retry}/> : draft ?
            <form className="profile-edit-form" onSubmit={save} autoComplete="off">
                <fieldset className="assessment-sections assessment-edit" disabled={busy}>
                    <legend className="sr-only">Edit assessment fields</legend>
                    {assessmentSections.map(([title, Icon, fields]) => <section key={title} className="record-block assessment-section">
                        <div className="record-heading"><Icon size={17} aria-hidden="true"/><h3>{title}</h3></div>
                        {fields.map(([field, label, type]) => <ProfileInput key={field} {...{ field, label, type }}
                            value={draft[field]} error={error?.fields?.['fields.' + field]?.[0]}
                            min={field === 'number_of_children' ? 0 : undefined} max={field === 'number_of_children' ? 20 : undefined}
                            onChange={value => setDraft(previous => ({ ...previous, [field]: value }))}/>)}
                    </section>)}
                </fieldset>
                <div className="assessment-actions">
                    <button type="submit" className="primary" disabled={busy || error?.httpStatus === 409}>{busy ? 'Saving…' : 'Save assessment'}</button>
                    <button type="button" onClick={cancel} disabled={busy}>Cancel</button>
                </div>
            </form> : <div className="assessment-sections">
                {assessmentSections.map(([title, icon, fields]) => <AssessmentSection key={title} {...{ title, icon }}
                    fields={fields.map(([key, label]) => [label, formatValue(result.fields[key])])}/>)}
            </div>}
    </section>
}

const personalSections = [
    ['Identity', IdCard, [
        ['first_name', 'First name'],
        ['middle_name', 'Middle name'],
        ['last_name', 'Surname'],
        ['suffix', 'Suffix'],
        ['preferred_name', 'Preferred name'],
        ['other_names', 'Other names'],
        ['dob', 'Date of birth', 'date'],
        ['gender', 'Gender'],
        ['marital_status', 'Marital status'],
        ['citizenship', 'Citizenship'],
        ['country_of_birth', 'Country of birth'],
        ['place_of_birth', 'Place of birth'],
    ]],
    ['Residence', Users, [
        ['residence_address_line_1', 'Address line 1'],
        ['residence_address_line_2', 'Address line 2'],
        ['residence_city', 'City'],
        ['residence_state', 'State or province'],
        ['residence_address_postcode', 'Postcode'],
        ['residence_country', 'Country of residence'],
    ]],
]

const maritalStatuses = ['Single', 'Married', 'De Facto', 'Civil Union', 'Divorced', 'Widowed', 'Separated']

export function PersonalInformation({ person, connection, onSaved }) {
    const load = React.useCallback(() => connection?.personalInformation(person.dbId), [connection, person.dbId])
    const { result, setResult, loadError, retry } = useProfileRecord(connection ? load : null)
    const [draft, setDraft] = useState(null)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState(null)
    const [notice, setNotice] = useState('')
    const fields = result?.fields ?? { first_name: person.name, residence_country: person.details?.country }

    function cancel() {
        setDraft(null)
        setError(null)
    }

    async function save(event) {
        event.preventDefault()
        const changes = Object.fromEntries(Object.entries(draft).filter(([key, value]) => value !== fields[key]))
        if (!Object.keys(changes).length) {
            cancel()
            return
        }
        setBusy(true)
        setError(null)
        try {
            const saved = await connection.savePersonalInformation(person, { version: result.version, fields: changes })
            setResult(saved)
            cancel()
            setNotice('Personal information saved.')
            onSaved()
        } catch (failure) {
            setError(failure)
        } finally {
            setBusy(false)
        }
    }

    return <section className="contact-assessment" aria-labelledby="contact-personal-title">
        <header className="record-block assessment-header">
            <div><h2 id="contact-personal-title" tabIndex={-1}>Personal information</h2><p>{person.name}</p></div>
            {connection && result && !draft && <button type="button" className="assessment-action" onClick={() => {
                setDraft(fields)
                setNotice('')
            }}>Edit</button>}
        </header>
        {notice && <p role="status" className="email-notice">{notice}</p>}
        {error && <p role="alert" className="assessment-note assessment-field-error">{error.fields ? 'Check the highlighted fields.' : error.message}</p>}
        {error?.httpStatus === 409 && <button type="button" className="assessment-action" onClick={() => { cancel(); retry() }}>Reload personal information</button>}
        {connection && !result ? <LoadingProfile error={loadError} retry={retry}/> : draft ?
            <form className="profile-edit-form" onSubmit={save} autoComplete="off">
                <fieldset className="assessment-sections assessment-edit" disabled={busy}>
                    <legend className="sr-only">Edit personal information</legend>
                    {personalSections.map(([title, Icon, group]) => <section className="record-block assessment-section" key={title}>
                        <div className="record-heading"><Icon size={17} aria-hidden="true"/><h3>{title}</h3></div>
                        {group.map(([field, label, type]) => <ProfileInput key={field} {...{ field, label, type }}
                            options={field === 'marital_status' ? maritalStatuses : undefined} required={field === 'first_name'}
                            value={draft[field]} error={error?.fields?.['fields.' + field]?.[0]}
                            onChange={value => setDraft(previous => ({ ...previous, [field]: value }))}/>)}
                    </section>)}
                </fieldset>
                <div className="assessment-actions">
                    <button className="primary" disabled={busy || error?.httpStatus === 409}>{busy ? 'Saving…' : 'Save personal information'}</button>
                    <button type="button" onClick={cancel} disabled={busy}>Cancel</button>
                </div>
            </form> : <div className="assessment-sections">
                {personalSections.map(([title, icon, group]) => <AssessmentSection key={title} {...{ title, icon }}
                    fields={group.map(([key, label]) => [label, formatValue(fields[key] || null)])}/>)}
            </div>}
    </section>
}
