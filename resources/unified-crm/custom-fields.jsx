import React, { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { Check, Pencil, X } from 'lucide-react'

export function CustomFieldForm({ portal, knownFields, existing, onPreview, onSubmit, onCancel }) {
    const [label, setLabel] = useState(existing?.label ?? '')
    const [type, setType] = useState(existing?.type ?? 'text')
    const [choices, setChoices] = useState(existing?.choices?.join('\n') ?? '')
    const [error, setError] = useState('')
    const [preview, setPreview] = useState(null)
    const changingType = existing && type !== existing.type

    function submit(event) {
        event.preventDefault()
        const name = label.trim()
        const options = [...new Set(choices.split(existing ? /\r?\n/ : ',').map(choice => choice.trim()).filter(Boolean))]
        if (!name || knownFields.some(field => field.key !== existing?.key && field.label.toLowerCase() === name.toLowerCase())) {
            setError('Enter a unique field name.')
            return
        }
        if ((type === 'select' || type === 'multi-select') && !options.length) {
            setError('Enter at least one option.')
            return
        }
        const definition = { key: existing?.key ?? 'custom.' + crypto.randomUUID(), label: name, type, group: portal,
            ...(type === 'select' || type === 'multi-select' ? { choices: options } : {}) }
        if (changingType) {
            const plan = onPreview(definition)
            if (plan.error) setError(plan.error)
            else {
                setError('')
                setPreview({ definition, plan })
            }
            return
        }
        const failure = onSubmit(definition)
        if (failure) setError(failure)
    }

    if (preview) return <TypeChangePreview {...preview} error={error}
        onBack={() => { setPreview(null); setError('') }}
        onApply={() => {
            const failure = onSubmit(preview.definition, preview.plan)
            if (failure) setError(failure)
        }}/>

    return <form className="custom-field-form" onSubmit={submit}>
        <b>{existing ? 'Edit ' + existing.label : 'New field in ' + portal}</b>
        <label>Field name<input required autoFocus maxLength={60} value={label}
            onChange={event => { setLabel(event.target.value); setError('') }}/></label>
        <label>Field type<select value={type} onChange={event => {
            const next = event.target.value
            if (existing && ['select', 'multi-select'].includes(next) && !choices) {
                setChoices((existing.usedOptions ?? []).join('\n'))
            }
            setType(next)
            setError('')
        }}>
            <option value="text">Text</option><option value="number">Number</option>
            <option value="date">Date</option><option value="select">Single select (dropdown)</option><option value="multi-select">Multi-select</option>
        </select></label>
        {(type === 'select' || type === 'multi-select') && (existing
            ? <label>Options, one per line<textarea required rows={4} value={choices}
                onChange={event => { setChoices(event.target.value); setError('') }}/></label>
            : <label>Options separated by commas<input required maxLength={300} value={choices}
                onChange={event => { setChoices(event.target.value); setError('') }} placeholder="e.g. Morning, Evening"/></label>)}

        {error && <p role="alert" className="engagement-error">{error}</p>}
        <div className="contact-filter-actions">
            <button className="primary">{changingType ? 'Preview type change' : existing ? 'Save field' : 'Create field'}</button>
            <button type="button" onClick={onCancel}>Cancel</button>
        </div>
    </form>
}

const typeLabels = {
    text: 'Text', number: 'Number', date: 'Date',
    select: 'Single select', 'multi-select': 'Multi-select',
}

function TypeChangePreview({ definition, plan, error, onBack, onApply }) {
    const blocked = plan.values.filter(row => row.error).length
    return <section className="custom-field-type-preview" aria-labelledby="type-preview-title">
        <b id="type-preview-title">Preview type change</b>
        <p>{definition.label} · {typeLabels[plan.from]} → {typeLabels[plan.to]}</p>
        <div className="type-preview-scroll">
            <h3>Contact values</h3>
            {plan.values.length ? <>
                <p>{plan.values.length - blocked} ready to convert{blocked ? ' · ' + blocked + ' blocked' : ''}</p>
                <ul>{plan.values.map(row => <li key={row.id}>
                    <b>{row.name}</b>
                    <span>{displayValue(row.before)} <span aria-hidden="true">→</span> {row.error ? 'Cannot convert' : displayValue(row.after)}</span>
                    {row.error && <p className="engagement-error">{row.error}</p>}
                </li>)}</ul>
            </> : <p>No saved contact values to convert.</p>}
            <h3>Filters that will reset</h3>
            {plan.views.length ? <ul>{plan.views.map(view => <li key={view.name}>
                <b>{view.name}</b>
                {view.filters.map(filter => <span key={filter.id}>{definition.label} {filter.operator}{filter.value ? ' ' + filter.value : ''}</span>)}
            </li>)}</ul> : <p>No filters on this field will reset.</p>}
        </div>
        {error && <p role="alert" className="engagement-error">{error}</p>}
        <div className="contact-filter-actions">
            <button type="button" autoFocus onClick={onBack}>Back to edit</button>
            <button className="primary" type="button" disabled={!!blocked} onClick={onApply}>Apply type change</button>
        </div>
    </section>
}

function MultiSelect({ label, options, values, onChange }) {
    const selected = Array.isArray(values) ? values : []
    return <details className="custom-cell-multi">
        <summary aria-label={label}>{selected.length ? selected.join(', ') : 'Choose options'}</summary>
        <fieldset aria-label={label}>
            {options.map(choice => <label key={choice}>
                <input type="checkbox" checked={selected.includes(choice)} onChange={event => {
                    onChange(event.target.checked ? [...selected, choice] : selected.filter(value => value !== choice))
                }}/>{choice}
            </label>)}
        </fieldset>
    </details>
}

function displayValue(value) {
    return (Array.isArray(value) ? value.join(', ') : value) || (value === 0 ? '0' : '—')
}

export function PortalFieldCell({ field, person, onChange, renderValue, floating = false }) {
    const value = field.value(person) ?? ''
    const label = field.label + ' for ' + person.name
    const multi = field.type === 'multi-select'
    const [editing, setEditing] = useState(false)
    const [draft, setDraft] = useState('')
    const [error, setError] = useState('')
    const editContainer = useRef(null)
    const trigger = useRef(null)
    const skipBlur = useRef(false)

    useEffect(() => {
        if (!editing) return
        const editor = editContainer.current
        const input = editor?.querySelector('[data-current="true"]') ??
            editor?.querySelector('input:not(:disabled), textarea, select, button')
        input?.focus()
    }, [editing])

    useLayoutEffect(() => {
        if (!editing || !floating) return

        function placeEditor() {
            const popup = editContainer.current
            const anchor = trigger.current
            if (!popup || !anchor) return
            const cell = anchor.closest('td') ?? anchor
            const rect = cell.getBoundingClientRect()
            const width = popup.offsetWidth
            const height = popup.offsetHeight
            const preferredTop = rect.bottom + 6 + height <= window.innerHeight - 8
                ? rect.bottom + 6 : rect.top - height - 6
            popup.style.left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8)) + 'px'
            popup.style.top = Math.max(8, Math.min(preferredTop, window.innerHeight - height - 8)) + 'px'
        }

        function dismissOutside(event) {
            if (!editContainer.current?.contains(event.target) && !trigger.current?.contains(event.target)) {
                setEditing(false)
            }
        }

        placeEditor()
        const observer = new ResizeObserver(placeEditor)
        if (editContainer.current) observer.observe(editContainer.current)
        window.addEventListener('resize', placeEditor)
        window.addEventListener('scroll', placeEditor, true)
        document.addEventListener('pointerdown', dismissOutside)
        return () => {
            observer.disconnect()
            window.removeEventListener('resize', placeEditor)
            window.removeEventListener('scroll', placeEditor, true)
            document.removeEventListener('pointerdown', dismissOutside)
        }
    }, [editing, floating])

    function start() {
        if (editing) return
        skipBlur.current = false
        setError('')
        setDraft(multi ? (Array.isArray(value) ? value.slice() : []) : String(value))
        setEditing(true)
    }

    function close(refocus) {
        skipBlur.current = true
        setEditing(false)
        if (refocus) requestAnimationFrame(() => trigger.current?.focus())
    }

    function save(next, refocus) {
        if (skipBlur.current) return
        const result = onChange(next)
        if (result) setError(result)
        else close(refocus)
    }

    if (!onChange) return <>{renderValue ? renderValue(value) : displayValue(value)}</>

    const displayedValue = field.options?.find(([key]) => key === value)?.[1] ?? displayValue(value)
    const cellTrigger = <button className="inline-contact-trigger portal-cell-trigger" type="button"
        aria-haspopup={floating ? 'dialog' : undefined} aria-expanded={floating ? editing : undefined}
        aria-label={'Edit ' + label} title={displayedValue + ' · Double-click to edit'} ref={trigger}
        onDoubleClick={start}
        onClick={event => {
            if (event.detail === 0 || window.matchMedia('(pointer: coarse)').matches) start()
        }}>
        {renderValue ? renderValue(value) : <span>{displayValue(value)}</span>}<Pencil size={12}/>
    </button>

    if (!editing) return cellTrigger

    function onKeyDown(event) {
        if (event.key === 'Escape') {
            event.preventDefault()
            close(true)
        }
    }

    function saveInput(input, refocus) {
        if (skipBlur.current) return
        if (!input.validity.valid) {
            setError(field.type === 'date' ? 'Enter a complete date.' : 'Enter a valid value.')
            return
        }
        save(input.value.trim(), refocus)
    }

    const inputProps = {
        className: 'custom-cell-input',
        'aria-label': label,
        value: draft,
        onBlur: event => saveInput(event.currentTarget, false),
        onChange: event => {
            setDraft(event.target.value)
            setError('')
        },
        onKeyDown: event => {
            if (event.key !== 'Enter' || event.shiftKey) return
            event.preventDefault()
            saveInput(event.currentTarget, true)
        },
    }

    const editor = <div className={'portal-grid-editor' + (floating ? ' floating-cell-editor' : '')}
        role={floating ? 'dialog' : undefined} aria-label={floating ? 'Edit ' + label : undefined}
        ref={editContainer} onKeyDown={onKeyDown}>
        {floating && <h3>{field.label}</h3>}
        {field.options ? <>
            <div className="floating-cell-options" role="group" aria-label={field.label}>
                {field.options.map(([key, text]) => <button key={key} type="button"
                    aria-pressed={key === value} data-current={key === value}
                    onClick={() => key === value ? close(true) : save(key, true)}>
                    <span>{text}</span>{key === value && <Check size={14} aria-hidden="true"/>}
                </button>)}
            </div>
            <div className="portal-grid-editor-actions">
                <button type="button" onClick={() => close(true)}>Cancel</button>
            </div>
        </> : multi ? <div className="portal-grid-multiselect">
            <fieldset aria-label={label}>
                {field.choices.map(choice => <label key={choice}>
                    <input type="checkbox" disabled={field.lockedChoices?.includes(choice)} checked={draft.includes(choice)} onChange={event => setDraft(
                        event.target.checked ? [...draft, choice] : draft.filter(value => value !== choice)
                    )}/>{choice}{field.lockedChoices?.includes(choice) && ' (required by workflow)'}
                </label>)}
            </fieldset>
            <div className="portal-grid-editor-actions">
                <button type="button" className="primary" onClick={() => save(draft, true)}>Done</button>
                <button type="button" onClick={() => close(true)}>Cancel</button>
            </div>
        </div> : field.choices ? <select className="inline-contact-select" aria-label={label} value={draft}
            onBlur={() => close(false)}
            onChange={event => {
                setDraft(event.target.value)
                save(event.target.value, true)
            }}>
            <option value="">—</option>
            {field.choices.map(choice => <option key={choice}>{choice}</option>)}
        </select> : field.type === 'text' ?
            <textarea {...inputProps} className="custom-cell-input custom-cell-textarea" rows={1} maxLength={240}/> :
            <input {...inputProps} type={field.type} step={field.type === 'number' ? 'any' : undefined}/>}
        {error && <p className="engagement-error" role="alert">{error}</p>}
    </div>
    return floating ? <>{cellTrigger}{createPortal(editor, document.body)}</> : editor
}

export function PortalContactFields({ fields, person, workspace, onSave }) {
    const dialog = useRef(null)
    const title = React.useId()
    const [draft, setDraft] = useState(null)
    const [error, setError] = useState('')
    const isEditing = draft !== null

    useEffect(() => {
        const element = dialog.current
        if (!isEditing || !element) return
        element.showModal()
        return () => { if (element.open) element.close() }
    }, [isEditing])

    function begin() {
        setDraft(Object.fromEntries(fields.map(field => [field.key, field.type === 'multi-select' ? field.value(person) ?? [] : String(field.value(person) ?? '')])))
        setError('')
    }

    function close() {
        setDraft(null)
    }

    function submit(event) {
        event.preventDefault()
        const failure = onSave(draft)
        if (failure) setError(failure)
        else close()
    }

    if (!fields.length) return null
    return <div className="record-block portal-contact-fields">
        <div className="record-heading">
            <h2>{workspace} fields</h2>
            <button type="button" onClick={begin} aria-haspopup="dialog">Edit fields</button>
        </div>
        <dl>
            {fields.map(field => <div key={field.key}>
                <dt>{field.label} {field.custom && <small className="field-provenance" title={field.createdBy ?? 'Creator not recorded'}>Custom</small>}</dt>
                <dd>{displayValue(field.value(person))}</dd>
            </div>)}
        </dl>
        {isEditing && <dialog ref={dialog} className="email-composer portal-fields-dialog" aria-labelledby={title}
            onCancel={event => { event.preventDefault(); close() }}>
            <div className="email-composer-header">
                <Pencil size={16} aria-hidden="true"/><h2 id={title}>Edit {workspace} fields</h2>
                <button type="button" aria-label="Close portal fields" onClick={close}><X size={17}/></button>
            </div>
            <form className="record-edit" onSubmit={submit}>
                {fields.map(field => {
                    const value = draft[field.key]
                    const change = event => {
                        setDraft({ ...draft, [field.key]: event.target.value })
                        setError('')
                    }
                    if (field.type === 'multi-select') return <div className="record-multi-field" key={field.key}>
                        <span>{field.label} <small>Custom</small></span>
                        <MultiSelect label={field.label} options={field.choices} values={value}
                            onChange={next => { setDraft({ ...draft, [field.key]: next }); setError('') }}/>
                    </div>
                    return <label key={field.key}>{field.label}
                        {field.choices ? <select aria-label={field.label} value={value} onChange={change} required={field.isStage}>
                            <option value="">—</option>
                            {field.choices.map(choice => <option key={choice}>{choice}</option>)}
                        </select> : <input aria-label={field.label} value={value} onChange={change} type={field.type}
                            maxLength={field.type === 'text' ? 240 : undefined}
                            step={field.type === 'number' ? 'any' : undefined}/>}
                    </label>
                })}
                {error && <p role="alert" className="engagement-error">{error}</p>}
                <div className="email-composer-footer">
                    <button className="primary">Save portal fields</button>
                    <button type="button" onClick={close}>Cancel</button>
                </div>
            </form>
        </dialog>}
    </div>
}
