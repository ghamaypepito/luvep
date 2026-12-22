import { ServiceFilter, serviceIconFor } from './contact-documents'
import { ServiceChoices, ServiceLabels } from './agreement-services'
import React, { useCallback, useEffect, useRef, useState } from 'react'
import { ChevronRight, Eye, Plus, FileSignature, GraduationCap, X } from 'lucide-react'
import { LoadingProfile, useProfileRecord } from './contact-assessment'
import { VerificationForm } from './verification-form'
import { stamp } from './contact-activity'

function label(status) {
    if (status === 'pending') return 'For verification'
    return status.replaceAll('_', ' ').replace(/^./, first => first.toUpperCase())
}

function date(value) {
    return value && Number.isFinite(Date.parse(value)) ? stamp(value) : ''
}

function summary(record) {
    if (!record.programs) return record.filename || record.variant
    const chosen = record.programs.find(program => program.chosen)
    if (chosen) return 'Chosen · ' + chosen.title
    return record.programs.map(program => program.title).join(' · ')
}

export function ContactProposals({ services, icons, colors, connection, person, files, onPreview, onSuccess, onIssued, onReviewed }) {
    const load = useCallback(() => connection.contactProposals(person.dbId), [connection, person.dbId])
    const { result, setResult, loadError, retry } = useProfileRecord(load)
    const [selected, setSelected] = useState(null)
    const [creating, setCreating] = useState(null)
    const [filter, setFilter] = useState('')
    if (!result) return <LoadingProfile error={loadError} retry={retry}/>
    const icon = serviceIconFor(services, icons, colors)
    const all = [...result.proposals, ...result.agreements]
    const scopes = ['', 'Education', 'Immigration', 'English', 'Accommodation', 'Shared']
    const matches = key => row => !key || row.services.includes(key)
    const groups = [
        ['Study proposals', result.proposals.filter(matches(filter)), GraduationCap, 'No study proposals yet.'],
        ['Agreements', result.agreements.filter(matches(filter)), FileSignature, 'No agreements yet.'],
    ]
    return <>
        <div className="verification-tools">
            <div className="crm-docs">
                <ServiceFilter label="Filter proposals and agreements by service" value={filter} onChange={setFilter}
                    options={scopes.map(key => ({ key, label: key || 'All services', icon: icon(key, 16),
                        count: all.filter(matches(key)).length }))}/>
            </div>
            {['proposal', 'agreement'].map(kind => <button type="button" key={kind} className="assessment-action"
                aria-haspopup="dialog" onClick={() => setCreating(kind)}>
                <Plus size={15}/>New {kind}
            </button>)}
        </div>
        {creating && <VerificationForm icon={icon} kind={creating} person={person} connection={connection} records={result}
            close={() => setCreating(null)} saved={updated => {
                setResult(updated)
                onSuccess({
                    title: (creating === 'proposal' ? 'Proposal' : 'Agreement') + ' submitted for verification',
                    detail: 'No email sent · ' + person.name,
                })
                setCreating(null)
            }}/>}
        {groups.map(([title, rows, Icon, empty]) => <section key={title} className="record-block proposal-list">
            <div className="record-heading"><h2><Icon size={17}/>{title}</h2><span>{rows.length}</span></div>
            {!rows.length && <p>{filter ? 'No matches for ' + filter + '.' : empty}</p>}
            {rows.map((row, index) => <button key={index} type="button" onClick={() => setSelected(row)} aria-haspopup="dialog">
                <span><b>{row.title}</b><small>{summary(row)}</small><small>{date(row.createdAt)}</small><ServiceLabels values={row.services} icon={icon}/></span>
                {row.reviewKind && <b className="review-link">Review</b>}
                <ReviewBadge status={row.signatureStatus || row.status}/><ChevronRight size={16}/>
            </button>)}
        </section>)}
        {selected && <ProposalDetails record={selected} icon={icon} options={result.serviceOptions}
            saveServices={async values => {
                const updated = await connection.saveAgreementServices(person.dbId, {
                    revision: result.revision, key: selected.serviceKey, previous: selected.services, services: values,
                })
                setResult(updated)
                setSelected(updated.agreements.find(row => row.serviceKey === selected.serviceKey))
                onReviewed()
                onSuccess({ title: 'Agreement services saved', detail: values.join(' · ') })
            }} name={person.name} close={() => setSelected(null)}
            refresh={() => { setSelected(null); retry() }}
            review={async (action, message) => {
                const kind = selected.reviewKind
                const updated = await connection.reviewSubmission(person.dbId, kind, {
                    revision: result.revision, action, message, confirmed: action === 'approve',
                })
                setResult(updated)
                setSelected(null)
                if (kind === 'agreement' && action === 'approve') onIssued()
                onReviewed()
                const subject = kind === 'proposal' ? 'Proposal' : 'Agreement'
                onSuccess({
                    title: action === 'changes' ? 'Changes requested' : subject + (action === 'approve' ? ' approved' : ' verified'),
                    detail: 'No email sent · ' + person.name,
                })
            }}
            file={files.find(file => file.id === selected.documentId)} onPreview={onPreview}/>}
    </>
}

function ReviewBadge({ status }) {
    return <span className="proposal-badge" data-status={status}>{label(status)}</span>
}

function ProposalDetails({ icon, options, saveServices, record, name, close, file, onPreview, review, refresh }) {
    const [busy, setBusy] = useState(false)
    const [editing, setEditing] = useState(null)
    const [error, setError] = useState('')
    async function saveLinks() {
        setBusy(true)
        setError('')
        try {
            await saveServices(editing)
            setEditing(null)
        } catch (e) {
            setError(e.message)
        } finally {
            setBusy(false)
        }
    }
    const dialog = useRef(null)
    useEffect(() => {
        const panel = dialog.current
        panel.showModal()
        return () => panel.close()
    }, [])
    const preview = record.previewUrl ? {
        id: record.previewUrl, previewUrl: record.previewUrl, mime: 'application/pdf',
        name: record.title + (record.hasSignedPdf ? ' — Signed' : record.draftPreview ? ' — Draft' : '') + '.pdf',
    } : file
    const fields = [
        ['Created by', record.creator], ['Created', date(record.createdAt)], ['Verified', date(record.verifiedAt)], ['Approved', date(record.approvedAt)],
        ['Program chosen', date(record.chosenAt)], ['Agreement type', record.variant], ['Applicant', record.mode],
        ['Total fees', record.total != null && record.currency + ' ' + Number(record.total).toLocaleString()],
        ['Sent', date(record.sentAt)], ['Viewed', date(record.viewedAt)], ['Signed', date(record.signedAt)],
        ['Signed by', record.signer], ['File', record.filename],
    ]
    return <dialog ref={dialog} className="proposal-details" aria-labelledby="proposal-title"
        onCancel={event => { event.preventDefault(); if (!busy) close() }}>
        <header>
            <div><h2 id="proposal-title">{record.title}</h2><small>{name}</small></div>
            <ReviewBadge status={record.signatureStatus || record.status}/>
            <button type="button" aria-label="Close details" disabled={busy} onClick={close}><X size={18}/></button>
        </header>
        <div className="proposal-body">
            {editing ? <div className="agreement-edit">
                <ServiceChoices icon={icon} options={[...new Set([...options, ...record.services])]} values={editing}
                    disabled={busy} change={setEditing}/>
                {error && <p role="alert">{error}</p>}
                <button className="primary" type="button" disabled={busy} onClick={saveLinks}>Save services</button>
                <button type="button" disabled={busy} onClick={() => { setEditing(null); setError('') }}>Cancel</button>
            </div> : <div className="agreement-summary">
                <ServiceLabels values={record.services} icon={icon}/>
                {record.serviceKey && <button type="button" className="assessment-action" disabled={busy}
                    onClick={() => setEditing(record.services)}>Edit services</button>}
            </div>}
            <dl>{fields.map(([key, value]) => value && <div key={key}><dt>{key}</dt><dd>{value}</dd></div>)}</dl>
            {record.changeRequest && <p className="review-warning"><b>Changes requested</b> · {record.changeRequest}</p>}
            {record.fees?.length > 0 && <section>
                <h3>Fee review</h3>
                <dl>{record.fees.map((item, index) => <div key={index}>
                    <dt>{item.label}</dt><dd>{item.currency} {item.amount == null ? '—' : Number(item.amount).toLocaleString()} · {label(item.status)}</dd>
                </div>)}</dl>
            </section>}
            {record.programs?.map((program, index) => <section key={index}>
                {program.chosen && <ReviewBadge status="chosen"/>}
                <h3>{program.title}</h3>
                <p>{[program.school, program.level && 'Level ' + program.level, program.status ? label(program.status) : record.reviewKind && 'Needs check'].filter(Boolean).join(' · ')}</p>
                {program.intake && <p>Intake · {program.intake}</p>}
                {program.fee != null && program.fee !== '' && <p>Fee · {Number(program.fee).toLocaleString()}{program.fee_confirmed && ' (confirmed)'}</p>}
                {record.reviewKind && program.fee == null && <p>Tuition not recorded</p>}
                {program.reason && <p>{program.reason}</p>}
            </section>)}
            {record.signatureStatus === 'awaiting_signature' && record.status === 'approved' &&
                <small>Approved for signing. No email was sent at approval.</small>}
            {record.draftPreview && record.status !== 'signed' && <small>{record.programs
                ? 'Draft from this shortlist and the current program catalog.'
                : 'Draft from the agreement details. No signed PDF is attached.'}</small>}
            {record.status === 'signed' && !record.hasSignedPdf
                ? <small>Signed PDF unavailable.</small>
                : preview?.previewUrl
                ? <button className="primary" type="button" disabled={busy} aria-haspopup="dialog" onClick={() => onPreview(preview, [preview])}>
                    <Eye size={16} aria-hidden="true"/> {record.hasSignedPdf ? 'View signed PDF' : 'Preview PDF'}
                </button>
                : <small>No PDF is available for this record.</small>}
        </div>
        {record.reviewKind && !editing && <ReviewActions record={record} review={review} refresh={refresh} busy={busy} setBusy={setBusy}/>}
    </dialog>
}

function ReviewActions({ record, review, refresh, busy, setBusy }) {
    const [action, setAction] = useState('')
    const [message, setMessage] = useState('')
    const [error, setError] = useState(null)
    const proposal = record.reviewKind === 'proposal'
    const changes = action === 'changes'
    const pending = record.status === 'pending'

    async function save(decision) {
        if (busy) return
        setBusy(true)
        setError(null)
        try {
            await review(decision, message.trim())
        } catch (e) {
            setError(e)
            setBusy(false)
        }
    }

    return <div className="verification-footer review-actions">
        {changes && <label>What should the submitter change?
            <textarea autoFocus rows={3} maxLength={2000} value={message} disabled={busy}
                onChange={e => setMessage(e.target.value)}/>
        </label>}
        {action === 'approve' && <p role="status"><b>Approve this {record.reviewKind}?</b> {proposal
            ? 'This publishes the shortlist on the client tracker. It does not confirm individual tuition fees.'
            : 'This confirms the fees, generates the final PDF and makes it available on the client tracker.'}</p>}
        <small>{!action && pending && 'Verify to record your review without publishing. '}No email will be sent.</small>
        {error && <p role="alert">{error.httpStatus >= 500 ? 'Unable to complete the review. Refresh and check the status.' : error.message}</p>}
        <div className="assessment-actions">
            {error?.httpStatus === 409 || error?.httpStatus >= 500
                ? <button type="button" onClick={refresh}>Refresh list</button>
                : action ? <>
                    <button type="button" disabled={busy} onClick={() => { setAction(''); setError(null) }}>Back</button>
                    <button type="button" className="primary" disabled={busy || (changes && !message.trim())}
                        onClick={() => save(action)}>{busy ? 'Saving…' : changes ? 'Save change request' : 'Confirm approval'}</button>
                </> : <>
                    <button type="button" disabled={busy} onClick={() => setAction('changes')}>Request changes</button>
                    {pending && <button type="button" disabled={busy} onClick={() => save('verify')}>{busy ? 'Verifying…' : 'Verify'}</button>}
                    <button type="button" className="primary" disabled={busy} onClick={() => setAction('approve')}>Approve</button>
                </>}
        </div>
    </div>
}
