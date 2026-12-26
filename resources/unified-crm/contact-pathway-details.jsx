import React, { useCallback, useEffect, useRef, useState } from 'react'
import { BookOpen, BriefcaseBusiness, GraduationCap, Wallet } from 'lucide-react'
import { ContactAssessment, formatValue, LoadingProfile, ProfileInput, useProfileRecord } from './contact-assessment'

const integer = (min, max) => ({ type: 'number', min, max })
const money = { type: 'number', min: 0, max: 10000000, step: 0.01 }
const choice = { type: 'choice' }
const date = { type: 'date' }

const employment = [
    ['employment_type', 'Employment status', { options: ['Employed', 'Self-employed', 'Unemployed', 'Student', 'Retired'] }],
    ['current_employer_name', 'Employer'],
    ['current_position_title', 'Position'],
    ['current_employer_country', 'Employer country'],
    ['current_employer_phone', 'Employer phone', { type: 'tel' }],
    ['current_employer_email', 'Employer email', { type: 'email' }],
    ['current_employment_start_date', 'Employment start date', date],
    ['current_salary_nzd', 'Current salary (NZD)', money],
    ['years_of_relevant_experience', 'Years of relevant experience', integer(0, 80)],
    ['has_anzsco_listed_role', 'Role is listed in ANZSCO', choice],
    ['anzsco_code', 'ANZSCO code'],
    ['has_nz_professional_registration', 'Has NZ professional registration', choice],
    ['nz_professional_registration_body', 'Registration body'],
]
const finances = [
    ['funding_source', 'Funding source', { options: ['Self', 'Sponsor', 'Scholarship', 'Loan', 'Mixed'] }],
    ['estimated_total_cost_nzd', 'Estimated total cost (NZD)', money],
    ['available_funds_nzd', 'Available funds (NZD)', money],
    ['annual_income_nzd', 'Annual income (NZD)', money],
    ['annual_income_currency', 'Income currency code'],
    ['supports_partner_or_dependents', 'Supports partner or dependants', choice],
    ['has_property_in_home_country', 'Owns property in home country', choice],
    ['bank_funds_evidence_provided', 'Evidence of funds provided', choice],
]
const preferences = [
    ['preferred_qualification_level', 'Preferred qualification level'],
    ['preferred_city_of_study', 'Preferred city'],
    ['target_institution', 'Target institution'],
]
const qualifications = [
    ['highest_qualification', 'Highest qualification', { options: ['Doctorate', 'Master', 'Postgraduate Diploma', 'Bachelor', 'Diploma', 'Certificate', 'High School', 'None'] }],
    ['highest_qualification_field', 'Field of study'],
    ['highest_qualification_country', 'Country of study'],
    ['highest_qualification_year_completed', 'Year completed', integer(1900, 2050)],
    ['has_nzqa_assessment', 'Has NZQA assessment', choice],
    ['nzqa_assessment_level', 'NZQA assessment level'],
]
const studyPlan = [
    ['preferred_course', 'Preferred course'],
    ['qualification_level', 'Qualification level'],
    ['preferred_city', 'Preferred city'],
    ['preferred_intake', 'Preferred intake'],
    ['english_test_taken', 'English test taken', { type: 'yes-no' }],
    ['english_test_type', 'English test type'],
    ['english_test_date', 'English test date', date],
    ['score_overall', 'Overall score'],
    ['score_reading', 'Reading'],
    ['score_listening', 'Listening'],
    ['score_writing', 'Writing'],
    ['score_speaking', 'Speaking'],
]
const educationHistory = [
    ['level', 'Qualification level'],
    ['institution', 'Institution'],
    ['field_of_study', 'Field of study'],
    ['start_date', 'Start date', date],
    ['end_date', 'End date', date],
    ['average_marks', 'Average marks'],
    ['gap_explanation', 'Study gap explanation', { type: 'textarea' }],
]
const educationGroups = [
    ['studyPlans', 'Study plans', 'study plan', BookOpen, studyPlan],
    ['educationHistory', 'Education history', 'education record', GraduationCap, educationHistory],
]

function FieldSummary({ fields, values, changedFields = [] }) {
    return <dl>{fields.map(([field, label]) => {
        const changed = changedFields.includes(field) || changedFields.includes(label)
        return <div key={field} className={changed ? 'education-activity-field' : undefined}>
            <dt>{label}{changed && <span className="education-activity-field-label">Changed</span>}</dt>
            <dd>{formatValue(values[field])}</dd>
        </div>
    })}</dl>
}

function DetailEditor({ title, groups, values, onSave, onClose, onReload, required = [], readonly = [] }) {
    const [draft, setDraft] = useState(values)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState(null)
    const patch = Object.fromEntries(Object.entries(draft).filter(([field, value]) => value !== values[field]))

    async function submit(event) {
        event.preventDefault()
        if (busy || !Object.keys(patch).length) return
        setBusy(true)
        setError(null)
        try {
            await onSave(patch)
        } catch (failure) {
            setError(failure)
        } finally {
            setBusy(false)
        }
    }

    return <form className="record-block profile-edit-form profile-detail-editor" onSubmit={submit} autoComplete="off" aria-label={title}>
        <h3>{title}</h3>
        {error && <p role="alert" className="assessment-field-error">{error.fields ? 'Check the highlighted fields.' : error.message}</p>}
        <fieldset className="assessment-edit" disabled={busy}>
            <legend className="sr-only">{title}</legend>
            <div className="assessment-sections">
                {groups.map(([heading, fields]) => <div key={heading}>
                    {groups.length > 1 && <h4>{heading}</h4>}
                    {fields.map(([field, label, options]) => readonly.includes(field)
                        ? <p className="locked-profile-field" key={field}><b>{label}</b><span>{formatValue(values[field])}</span><small>Program choices are managed in the Education portal.</small></p>
                        : <ProfileInput key={field} {...{ field, label }} {...options} required={required.includes(field)}
                            value={draft[field] ?? (options?.type === 'yes-no' ? false : null)}
                            error={error?.fields?.['fields.' + field]?.[0]}
                            onChange={value => setDraft(previous => ({ ...previous, [field]: value }))}/>)}
                </div>)}
            </div>
        </fieldset>
        <div className="assessment-actions">
            {error?.httpStatus === 409 ? <button type="button" onClick={onReload}>Reload details</button>
                : <button type="submit" className="primary" disabled={busy || !Object.keys(patch).length}>{busy ? 'Saving…' : 'Save changes'}</button>}
            <button type="button" onClick={onClose} disabled={busy}>Cancel</button>
        </div>
    </form>
}

export function AssessmentWorkspace({ person, connection, onSaved }) {
    const [section, setSection] = useState('Assessment details')

    return <>
        {connection && <nav className="record-tabs profile-subnav" aria-label="Assessment sections">
            {['Assessment details', 'Employment & finances'].map(label => <button type="button" key={label}
                aria-pressed={section === label} onClick={() => setSection(label)}>{label}</button>)}
        </nav>}
        {section === 'Employment & finances' && connection
            ? <EmploymentFinances person={person} connection={connection} onSaved={onSaved}/>
            : <ContactAssessment person={person} connection={connection} onSaved={onSaved}/>}
    </>
}

function EmploymentFinances({ person, connection, onSaved }) {
    const load = useCallback(() => connection.employmentFinances(person.dbId), [connection, person.dbId])
    const { result, setResult, loadError, retry } = useProfileRecord(load)
    const [editing, setEditing] = useState(false)
    const [notice, setNotice] = useState('')
    const groups = [['Employment', BriefcaseBusiness, employment], ['Finances', Wallet, finances]]

    return <section aria-labelledby="contact-assessment-title">
        <header className="record-block assessment-header">
            <div><h2 id="contact-assessment-title" tabIndex={-1}>Employment & finances</h2><p>Assessment for {person.name}</p></div>
            {result && !editing && <button type="button" className="assessment-action" onClick={() => { setEditing(true); setNotice('') }}>Edit</button>}
        </header>
        {notice && <p role="status" className="email-notice">{notice}</p>}
        {!result ? <LoadingProfile error={loadError} retry={retry}/> : editing
            ? <DetailEditor title="Edit employment & finances" groups={groups.map(([title, , fields]) => [title, fields])}
                values={result.fields} onClose={() => setEditing(false)} onReload={() => { setEditing(false); retry() }}
                onSave={async fields => {
                    setResult(await connection.saveEmploymentFinances(person, { version: result.version, fields }))
                    setEditing(false)
                    setNotice('Employment & finances saved.')
                    onSaved()
                }}/>
            : <div className="assessment-sections">{groups.map(([title, Icon, fields]) => <section className="record-block assessment-section" key={title}>
                <div className="record-heading"><Icon size={17} aria-hidden="true"/><h3>{title}</h3></div>
                <FieldSummary fields={fields} values={result.fields}/>
            </section>)}</div>}
    </section>
}

function DeleteEducationRecord({ title, recordName, onConfirm, onClose, onReload }) {
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState(null)

    async function submit(event) {
        event.preventDefault()
        if (busy) return
        setBusy(true)
        setError(null)
        try {
            await onConfirm()
        } catch (failure) {
            setError(failure)
        } finally {
            setBusy(false)
        }
    }

    return <form className="record-block profile-edit-form profile-detail-editor" onSubmit={submit}>
        <h3>{title}</h3>
        <p><b>{recordName}</b> will be permanently removed from this contact.</p>
        {error && <p role="alert" className="assessment-field-error">{error.message}</p>}
        <div className="assessment-actions">
            <button type="button" autoFocus disabled={busy} onClick={onClose}>Cancel</button>
            {error?.httpStatus === 409 ? <button type="button" onClick={onReload}>Reload details</button>
                : <button type="submit" className="danger" disabled={busy}>{busy ? 'Deleting…' : 'Delete record'}</button>}
        </div>
    </form>
}

export function EducationWorkspace({ person, connection, pathwayRevision, activityTarget, onSaved }) {
    const load = useCallback(() => connection?.educationDetails(person.dbId), [connection, person.dbId])
    const { result, setResult, loadError, retry } = useProfileRecord(connection ? load : null)
    const [editor, setEditor] = useState(null)
    const editorDialog = useRef(null)
    const editorOpen = editor !== null
    useEffect(() => {
        if (!editorOpen) return
        const dialog = editorDialog.current
        dialog.showModal()
        return () => dialog.close()
    }, [editorOpen])
    const previousActivityTarget = useRef(activityTarget)
    useEffect(() => {
        if (activityTarget && previousActivityTarget.current !== activityTarget) retry()
        previousActivityTarget.current = activityTarget
    }, [activityTarget, retry])
    const targetDetails = useRef(null)
    useEffect(() => {
        const details = targetDetails.current
        if (!activityTarget || !details) return
        details.open = true
        const firstChangedField = details.querySelector('.education-activity-field')
        if (firstChangedField) firstChangedField.scrollIntoView({ block: 'nearest' })
        else details.scrollIntoView({ block: 'nearest' })
        details.querySelector('summary').focus({ preventScroll: true })
    }, [activityTarget, result])
    const [notice, setNotice] = useState('')

    const lastPathwayRevision = useRef(pathwayRevision)
    useEffect(() => {
        if (lastPathwayRevision.current === pathwayRevision) return
        lastPathwayRevision.current = pathwayRevision
        if (!editor) retry()
    }, [pathwayRevision, editor, retry])

    function open(nextEditor) {
        setEditor(nextEditor)
        setNotice('')
    }

    function closeEditor() {
        setEditor(null)
    }

    function reloadDetails() {
        closeEditor()
        retry()
    }

    async function saveEditor(changes) {
        const { section, recordId, deleting } = editor
        const data = await connection.saveEducationDetails(person, {
            section, recordId, educationVersion: result.educationVersion, ...changes,
        })
        setResult(data)
        setEditor(null)
        setNotice(deleting ? 'Education details deleted.' : 'Education details saved.')
        onSaved()
    }

    const editorForm = editor?.deleting
        ? <DeleteEducationRecord title={editor.title} recordName={editor.recordName}
            onConfirm={() => saveEditor({ action: 'delete' })} onClose={closeEditor} onReload={reloadDetails}/>
        : editor && <DetailEditor key={editor.title} {...editor} onClose={closeEditor} onReload={reloadDetails}
            onSave={fields => saveEditor({ fields })}/>


    const missingTarget = activityTarget && result && !result[activityTarget.section]?.some(record => record.id === activityTarget.id)

    return <section aria-labelledby="contact-education-title">
        <header className="record-block assessment-header">
            <div><h2 id="contact-education-title" tabIndex={-1}>Education pathway</h2><p>Linked to {person.name}</p></div>
        </header>
        {missingTarget && <p className="assessment-note" role="status">This education record is no longer available.</p>}
        {!connection && <p className="assessment-note">Study records are available in the connected CRM.</p>}
        {notice && <p role="status" className="email-notice">{notice}</p>}
        {connection && (!result ? <LoadingProfile error={loadError} retry={retry}/> : <>
                <section className="record-block assessment-section education-details-card">
                    <header className="assessment-header"><h3>Study preferences and qualifications</h3>
                        <button type="button" className="assessment-action" aria-haspopup="dialog" onClick={() => open({
                            title: 'Edit study preferences and qualifications', section: 'summary', values: result.fields,
                            groups: [['Study preferences', preferences], ['Qualifications', qualifications]],
                        })}>Edit</button>
                    </header>
                    <div className="assessment-sections">
                        <FieldSummary fields={preferences} values={result.fields}/>
                        <FieldSummary fields={qualifications} values={result.fields}/>
                    </div>
                </section>
                {educationGroups.map(([section, title, item, Icon, fields]) => <section key={section} className="record-block assessment-section education-details-card">
                    <header className="assessment-header">
                        <div className="profile-detail-title"><Icon size={17} aria-hidden="true"/><h3>{title}</h3></div>
                        <button type="button" className="assessment-action" aria-haspopup="dialog" onClick={() => open({
                            title: 'Add ' + item, section, values: {}, groups: [[item, fields]],
                            required: section === 'studyPlans' ? ['preferred_course', 'qualification_level'] : ['level'],
                        })}>Add {item}</button>
                    </header>
                    {!result[section].length && <p>No {section === 'studyPlans' ? 'study plans' : 'education records'} yet.</p>}
                    {result[section].map(record => {
                        const recordName = section === 'studyPlans' ? record.fields.preferred_course || 'Study plan'
                            : [record.fields.level, record.fields.institution].filter(Boolean).join(' · ') || 'Education record'
                        const targeted = activityTarget?.section === section && activityTarget.id === record.id
                        return <details key={record.id} ref={targeted ? targetDetails : undefined} data-activity-target={targeted || undefined}>
                            <summary>{recordName}</summary>
                            <FieldSummary fields={fields} values={record.fields}
                                changedFields={targeted ? activityTarget.changedFields : undefined}/>
                            <div className="education-record-actions">
                                <button type="button" className="assessment-action" aria-haspopup="dialog" onClick={() => open({
                                    title: 'Edit ' + item, section, recordId: record.id, values: record.fields, groups: [[item, fields]],
                                    readonly: record.linkedPrograms ? ['preferred_course'] : [],
                                })}>Edit {item}</button>
                                <button type="button" className="assessment-action danger" aria-haspopup="dialog" onClick={() => open({
                                    title: 'Delete ' + item + '?', deleting: true, section, recordId: record.id, recordName,
                                })}>Delete {item}</button>
                            </div>
                        </details>
                    })}
                </section>)}
                {editorOpen && <dialog ref={editorDialog} className="education-details-dialog" aria-label={editor.title}
                    onCancel={event => {
                        event.preventDefault()
                        if (!event.currentTarget.querySelector('button[type="submit"]:disabled') || !editor.deleting) setEditor(null)
                    }}>
                    {editorForm}
                </dialog>}
            </>)}
    </section>
}
