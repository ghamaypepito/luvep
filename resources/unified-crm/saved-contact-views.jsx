import React, { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'

const relationships = ['New lead', 'Follow up', 'Qualified', 'Client', 'Not a fit']
const blankView = { name: '', description: '', relationship: '', channel: '', service: '', stage: '', sort: 'name-asc', hidden: [] }
export function newContactView(name, { icon, color, description = '' }) {
    return { ...blankView, id: crypto.randomUUID(), name, icon, color, description }
}

const templates = [
    { ...blankView, id: 'new', name: 'New leads', relationship: 'New lead' },
    { ...blankView, id: 'follow', name: 'Needs follow-up', relationship: 'Follow up' },
]

export function contactViewsFor(model, route) {
    const views = model?.views ?? templates
    if (!['0', '1', '2', '3'].includes(route)) return views
    return views.map(view => {
        if (view.id !== 'new' || view.relationship !== 'New lead' || view.stage || view.channel || view.service) {
            return view
        }
        // Departmental intake uses the first portal stage, including contacts already marked Client.
        return { ...view, relationship: '', stage: '0' }
    })
}

export function viewNameError(name, id, views) {
    if (!name) return 'Enter a view name.'
    const normalized = name.toLowerCase()
    if (normalized === 'all contacts' || views.some(view => view.id !== id && view.name.toLowerCase() === normalized)) {
        return 'A view with that name already exists.'
    }
    return ''
}

export function suggestedCopyName(source, views) {
    const copyName = number => {
        const suffix = number === 1 ? ' copy' : ' copy ' + number
        return source.name.slice(0, 60 - suffix.length).trimEnd() + suffix
    }
    let number = 1
    while (viewNameError(copyName(number), null, views)) number++
    return copyName(number)
}

export function ViewSourceSelect({ sources, value, onChange, children }) {
    return <div className="saved-view-source">
        <label>Start from
            <select value={value} onChange={event => onChange(event.target.value)}>
                {sources.map(source => <option key={source.id} value={source.id}>{source.name}</option>)}
            </select>
        </label>
        <small>{children}</small>
    </div>
}

export function SavedContactViews({ source, sources, model, creating, onSave, onClose, people, entries, channelsByContact, Table, tableProps, editRequested, onEditHandled }) {
    const views = contactViewsFor(model)
    const active = views.find(view => view.id === model?.selected)
    const [draft, setDraft] = useState(creating ? { ...blankView } : null)
    const dialogRef = useRef(null)
    const [error, setError] = useState('')
    const current = active ?? blankView
    const editing = !!draft && !creating

    useEffect(() => {
        if (editRequested && active) {
            setDraft({ name: active.name, description: active.description ?? '', sourceId: source?.id })
            setError('')
            onEditHandled()
        }
    }, [editRequested, active, source, onEditHandled])

    useEffect(() => {
        if (!editing) return
        const dialog = dialogRef.current
        const trigger = document.querySelector('.sidebar-saved-view[aria-current="page"]')
        dialog.showModal()
        return () => {
            dialog.close()
            trigger?.focus()
        }
    }, [editing])

    function cancelEdit() {
        if (creating) onClose()
        else {
            setDraft(null)
            setError('')
        }
    }

    const filtered = entries.filter(entry => {
        const person = people[entry.id]
        return (!current.relationship || person.stage === current.relationship) &&
            (!current.channel || channelsByContact.get(entry.id)?.has(current.channel)) &&
            (!current.service || person.work[current.service] != null) &&
            (!current.stage || String(person.work[tableProps.route]) === current.stage)
    }).sort((a, b) => {
        const first = people[a.id]
        const second = people[b.id]
        if (current.sort === 'relationship') {
            const difference = relationships.indexOf(first.stage) - relationships.indexOf(second.stage)
            if (difference) return difference
        }
        if (current.sort === 'stage') {
            const difference = (first.work[tableProps.route] ?? Infinity) - (second.work[tableProps.route] ?? Infinity)
            if (difference) return difference
        }
        const byName = first.name.localeCompare(second.name)
        return current.sort === 'name-desc' ? -byName : byName
    })

    function update(field, value) {
        setDraft(previous => ({ ...previous, [field]: value }))
        setError('')
    }

    function saveView(event) {
        event.preventDefault()
        const name = draft.name.trim()
        const message = viewNameError(name, active?.id, views)
        if (message) {
            setError(message)
            return
        }
        const saved = {
            ...(active ?? newContactView(name, {})),
            name,
            description: draft.description.trim(),
            ...(source && { sourceId: draft.sourceId }),
        }
        const next = active ? views.map(view => view.id === saved.id ? saved : view) : [...views, saved]
        onSave({ views: next, selected: saved.id })
        setDraft(null)
    }

    const editor = draft && <form className="saved-view-editor" onSubmit={saveView}>
        <div className="saved-view-fields saved-view-details">
            <label>Name<input autoFocus required maxLength={60} value={draft.name}
                onChange={event => update('name', event.target.value)}/></label>
            {source && <ViewSourceSelect sources={sources} value={draft.sourceId} onChange={id => update('sourceId', id)}>
                Changing the contact list keeps your filters, fields and column order.
            </ViewSourceSelect>}
            <label>Description<textarea rows={4} maxLength={500} value={draft.description}
                placeholder="What is this view used for?" onChange={event => update('description', event.target.value)}/></label>
        </div>
        {error && <p role="alert" className="engagement-error">{error}</p>}
        <div className="saved-view-footer">
            <button className="primary">Save view</button>
            <button type="button" onClick={cancelEdit}>Cancel</button>
        </div>
    </form>

    return <>
        <Table key={active?.id ?? 'preview'} {...tableProps} grid={active?.grid}
            onGridChange={active && active.access !== 'locked' ? grid => onSave({
                selected: active.id,
                views: views.map(view => view.id === active.id ? { ...view, grid } : view),
            }) : undefined} title={creating ? 'New contact view' : active?.name ?? 'Contact view'} entries={filtered}
            contactChannels={channelsByContact} description={[source && 'Based on ' + source.name, current.description].filter(Boolean).join(' · ')} emptyMessage="No contacts match this view." hiddenColumns={current.hidden}
            tools={creating ? <div className="saved-views">{editor}</div> : active?.access && <div className="view-access-summary">
                <b>{{ personal: 'Personal', shared: 'Shared', locked: 'Locked' }[active.access]}</b>
                <span>{active.access === 'locked' ? 'Layout locked. Duplicate to customize.' : active.access === 'shared' ? 'Layout changes apply to everyone.' : 'Only you can see this view.'}</span>
                <span>Owner · {active.ownerName}</span>
            </div>}/>
        {editing && createPortal(<dialog ref={dialogRef} className="saved-view-dialog saved-view-edit-dialog"
            aria-labelledby="saved-view-edit-title" onCancel={event => { event.preventDefault(); cancelEdit() }}>
            <h2 id="saved-view-edit-title">Edit view</h2>
            {editor}
        </dialog>, document.body)}
    </>
}
