import { FloatingHelp } from './floating-help'
import React, { useEffect, useId, useRef, useState } from 'react'
import { ArrowRight, GraduationCap, X } from 'lucide-react'

const samplePrograms = [
    { id: 'it', title: 'Graduate Diploma in IT', school: 'Auckland Institute', intake: 'February 2027' },
    { id: 'business', title: 'Bachelor of Applied Management', school: 'Harbour College', intake: 'July 2027' },
    { id: 'hospitality', title: 'Diploma in Hospitality Management', school: 'Southern Polytechnic', intake: 'October 2027' },
]

const stageDescriptions = {
    'New Lead': 'A new Education enquiry is ready for an initial review.',
    'Pre-Screening Done': 'The initial review is complete and the team can decide how to proceed.',
    'For Proposal': 'The Education team is preparing a proposal for the contact.',
    'Proposal Sent': 'The proposal has been sent. The team can follow up on the contact’s decision.',
    'Engagement Sent': 'The engagement documents have been sent to the contact.',
    'Goal Setting Done': 'The team has discussed and recorded the contact’s study goals.',
    'School Enrolment': 'The team is working on enrolment with the school.',
    'Conditional Offer': 'The school made an offer with requirements the student still needs to meet.',
    'Unconditional Offer': 'The school made an offer with no outstanding admission conditions.',
    'Endorsed to Immigration': 'The Education team has referred the contact for Immigration follow-up.',
    'Visa Lodged': 'The visa application has been submitted and is awaiting a decision.',
    'Approved Visa': 'The visa has been approved and the team can coordinate the next steps.',
    'Started Course': 'The student has begun the course.',
    'Course Ongoing': 'The student is currently attending the course.',
    'Completed': 'The student has completed the course.',
    'For Relodgement': 'The visa case needs to be prepared for submission again.',
    'Declined Visa': 'A visa refusal has been recorded.',
    'On Hold': 'Work on the Education pathway is paused.',
    'Qualified but No Funds': 'The contact qualifies to proceed but funding is currently unavailable.',
    'Archive': 'The Education pathway has been archived.',
}

function EducationStageHelp({ stage, handoff, selectId }) {
    const description = stageDescriptions[stage] ?? 'Choose the step that reflects the contact’s current Education progress.'

    return <div className="pathway-stage-label">
        {selectId ? <label htmlFor={selectId}>Education stage</label> : <span>Education stage</span>}
        <FloatingHelp label="About the Education stage">
            {stage && <b>{stage}</b>}
            <p>{description}</p>
            {stage && <p><strong>Immigration handoff</strong> {handoff ? 'Yes. This stage includes the contact in the Immigration workflow.' : 'No handoff is triggered at this stage.'}</p>}
        </FloatingHelp>
    </div>
}

export function EducationPathwayPreview({ person, stages }) {
    const sampleStage = stages.includes('Proposal Sent') ? 'Proposal Sent' : stages[0]
    const [showSample, setShowSample] = useState(false)
    const [current, setCurrent] = useState({ program: 'it', stage: sampleStage })
    const [draft, setDraft] = useState(current)
    const [lastChange, setLastChange] = useState('')
    const details = person.portalData?.[0]
    const educationStage = stages[person.work?.[0]]
    const actual = details?.course || details?.school || details?.intake || educationStage
    const program = samplePrograms.find(item => item.id === current.program)
    const pending = samplePrograms.find(item => item.id === draft.program)
    const changed = current.program !== draft.program || current.stage !== draft.stage

    function previewChange(event) {
        event.preventDefault()
        if (!changed) return
        const changes = []
        if (current.program !== draft.program) changes.push(program.title + ' → ' + pending.title)
        if (current.stage !== draft.stage) changes.push(current.stage + ' → ' + draft.stage)
        setCurrent(draft)
        setLastChange(changes.join(' · '))
    }

    return <section className="record-block education-pathway" aria-labelledby="education-pathway-title">
        <div className="record-heading">
            <GraduationCap size={17} aria-hidden="true"/>
            <h2 id="education-pathway-title">Education pathway</h2>
        </div>
        {actual ? <div className="pathway-current">
            <b>{details?.course || 'Program to be selected'}</b>
            {details?.school && <p>{details.school}</p>}
            {details?.intake && <p>Intake {details.intake}</p>}
            {educationStage && <span className="pathway-stage">{educationStage}</span>}
        </div> : <p>No Education pathway assigned.</p>}
        {showSample ? <div className="pathway-sample">
            <div className="pathway-sample-heading">
                <span className="pathway-sample-label">Sample workflow</span>
                <button type="button" onClick={() => setShowSample(false)}>Close sample</button>
            </div>
            <div className="pathway-current">
                <b>{program.title}</b>
                <p>{program.school} · {program.intake}</p>
                <span className="pathway-stage">{current.stage}</span>
            </div>
            <form className="pathway-form" onSubmit={previewChange}>
                <label>Program<select value={draft.program} onChange={event => setDraft({ ...draft, program: event.target.value })}>
                    {samplePrograms.map(item => <option key={item.id} value={item.id}>{item.title}</option>)}
                </select></label>
                {draft.program !== current.program && <p className="pathway-option-details">{pending.school} · {pending.intake}</p>}
                <label>Education stage<select value={draft.stage} onChange={event => setDraft({ ...draft, stage: event.target.value })}>
                    {stages.map(stage => <option key={stage}>{stage}</option>)}
                </select></label>
                <button type="submit" className="primary" disabled={!changed}>Apply to sample <ArrowRight size={13}/></button>
            </form>
            {lastChange && <p className="pathway-change" role="status"><b>Sample update</b>{lastChange}</p>}
            <p className="pathway-note">Sample changes stay in this preview.</p>
        </div> : <button className="pathway-preview-button" type="button" onClick={() => setShowSample(true)}>
            Try a program change <ArrowRight size={14}/>
        </button>}
    </section>
}

export function EducationPathway({ person, stages, handoffStages = [], loadPrograms, onSave, onViewActivity, heading = 'Education pathway' }) {
    const stageSelectId = useId()
    const dialogTitleId = useId()
    const dialogRef = useRef(null)
    const details = person.portalData?.[0]
    const currentProgram = person.educationProgram
    const currentStage = stages[person.work?.[0]] ?? ''
    const [editing, setEditing] = useState(false)
    const [program, selectProgram] = useState(null)
    const [stage, selectStage] = useState('')
    const [query, setQuery] = useState('')
    const [catalog, setCatalog] = useState({ programs: [], hasMore: false })
    const [loading, setLoading] = useState(false)
    const [saving, setSaving] = useState(false)
    const [catalogError, setCatalogError] = useState('')
    const [error, setError] = useState('')
    const [notice, setNotice] = useState('')
    const [reload, retry] = useState(0)
    const hasChange = (program?.id ?? null) !== (currentProgram?.id ?? null) || stage !== currentStage
    const willHandOff = handoffStages.includes(stage)
    const currentHandoff = handoffStages.includes(currentStage)
    const options = program && !catalog.programs.some(option => option.id === program.id)
        ? [program, ...catalog.programs] : catalog.programs

    useEffect(() => {
        if (!editing) return
        const dialog = dialogRef.current
        dialog.showModal()
        return () => {
            if (dialog.open) dialog.close()
        }
    }, [editing])

    useEffect(() => {
        if (!editing) return
        let current = true
        setLoading(true)
        setCatalogError('')
        const timer = window.setTimeout(() => {
            loadPrograms(query.trim()).then(response => {
                if (current) setCatalog(response)
            }).catch(() => {
                if (current) {
                    setCatalog({ programs: [], hasMore: false })
                    setCatalogError('The program catalog could not be loaded.')
                }
            }).finally(() => {
                if (current) setLoading(false)
            })
        }, query ? 220 : 0)
        return () => { current = false; window.clearTimeout(timer) }
    }, [editing, loadPrograms, query, reload])

    function open() {
        selectProgram(currentProgram)
        selectStage(currentStage)
        setQuery('')
        setNotice('')
        setError('')
        setEditing(true)
    }

    function closeEditor() {
        dialogRef.current?.close()
        setEditing(false)
    }

    async function submit(event) {
        event.preventDefault()
        if (saving || !hasChange) return
        setSaving(true)
        setError('')
        const patch = {}
        if (program?.id && program.id !== currentProgram?.id) patch.programId = program.id
        if (stage && stage !== currentStage) patch.stage = stage
        try {
            await onSave(patch)
            closeEditor()
            setNotice('Pathway saved.')
        } catch (failure) {
            setError(failure.message)
        } finally {
            setSaving(false)
        }
    }

    const displayTitle = currentProgram?.title || details?.course
    const displaySchool = currentProgram?.school || details?.school

    return <section className="record-block education-pathway" aria-labelledby="education-pathway-title">
        <div className="record-heading">
            <GraduationCap size={17} aria-hidden="true"/>
            <h2 id="education-pathway-title">{heading}</h2>
        </div>
        <div className="pathway-overview">
            <div className="pathway-current">
                <span className="pathway-overview-label">Program</span>
                <b>{displayTitle || 'No program selected'}</b>
                {displaySchool && <p>{displaySchool}</p>}
                {details?.intake && <p>Intake {details.intake}</p>}
            </div>
            <div className="pathway-current-stage">
                <EducationStageHelp stage={currentStage} handoff={currentHandoff}/>
                <span className="pathway-stage">{currentStage || 'No stage selected'}</span>
                {currentHandoff && <span className="pathway-handoff">Immigration handoff</span>}
            </div>
        </div>
        <button className="pathway-preview-button" type="button" aria-haspopup="dialog" onClick={open}>
            {displayTitle || currentStage ? 'Edit program or stage' : 'Set program or stage'} <ArrowRight size={14}/>
        </button>
        {notice && <p className="pathway-change" role="status">{notice} <button type="button" onClick={onViewActivity}>View Activity</button></p>}
        {editing && <dialog ref={dialogRef} className="education-details-dialog pathway-edit-dialog" aria-labelledby={dialogTitleId}
            onCancel={event => {
                event.preventDefault()
                if (!saving) closeEditor()
            }}>
            <header className="contact-profile-dialog-header">
                <h2 id={dialogTitleId}>Edit program or stage</h2>
                <button type="button" aria-label="Close editor" disabled={saving} onClick={closeEditor}>
                    <X size={18} aria-hidden="true"/>
                </button>
            </header>
            <form className="pathway-form" onSubmit={submit} aria-label="Edit Education pathway">
                <label>Find a program<input type="search" placeholder="Search programs or schools" value={query} maxLength={100}
                    onChange={event => setQuery(event.target.value)} disabled={saving}/></label>
                <label>Program<select value={program?.id ?? ''} onChange={event => selectProgram(options.find(option => option.id === Number(event.target.value)))}
                    disabled={saving || loading || !!catalogError}>
                    <option value="" disabled>{displayTitle && !currentProgram ? 'Choose a catalog program' : 'Select a program'}</option>
                    {options.map(option => <option key={option.id} value={option.id}>{option.title}{option.school ? ' · ' + option.school : ''}</option>)}
                </select></label>
                {loading && <p className="pathway-option-details" role="status">Loading programs…</p>}
                {catalogError && <><p role="alert">{catalogError}</p><button type="button" onClick={() => retry(v => v + 1)}>Retry</button></>}
                {!loading && !catalogError && !catalog.programs.length && <p role="status">No published programs match.</p>}
                {!loading && catalog.hasMore && <p className="pathway-option-details">Search by name or school to see more programs.</p>}
                <div className="pathway-stage-editor">
                    <EducationStageHelp stage={stage} handoff={willHandOff} selectId={stageSelectId}/>
                    <select id={stageSelectId} value={stage} onChange={event => selectStage(event.target.value)} disabled={saving}>
                        <option value="" disabled>Select a stage</option>
                        {stages.map(option => <option key={option}>{option}</option>)}
                    </select>
                    {stage && stage !== currentStage && <p className="pathway-option-details">
                        {currentStage || 'No stage selected'} <span aria-hidden="true">→</span> <b>{stage}</b>
                    </p>}
                    {stage !== currentStage && willHandOff && !currentHandoff &&
                        <p className="pathway-handoff" role="status">Saving this stage adds an Immigration handoff.</p>}
                </div>
                {error && <p role="alert">{error}</p>}
                <div className="pathway-edit-actions">
                    <button type="submit" className="primary" disabled={!hasChange || saving}>{saving ? 'Saving…' : 'Save pathway'}</button>
                    <button type="button" disabled={saving} onClick={closeEditor}>Cancel</button>
                </div>
            </form>
        </dialog>}
    </section>
}
