import React from 'react'
import { ArrowDown, ArrowUp, ChevronDown, Eye, EyeOff, GripVertical, LockKeyhole, Pencil, Plus, Search, Trash2, X } from 'lucide-react'
import { CustomFieldForm } from './custom-fields'

import { emptyOperators } from './contact-filter-rules.js'
export { activeConditions, matchesFilters } from './contact-filter-rules.js'

const textOperators = ['contains', 'does not contain', 'is', 'is not', ...emptyOperators]
const choiceOperators = ['is', 'is not', ...emptyOperators]
export const relationshipStages = ['New lead', 'Follow up', 'Qualified', 'Client', 'Not a fit']

export function filterFields(channels, services, stages, extra = []) {
    return [
        { key: 'name', label: 'Contact name' },
        { key: 'email', label: 'Email' },
        { key: 'relationship', label: 'Relationship', choices: relationshipStages },
        { key: 'channel', label: 'Channel', choices: channels },
        { key: 'services', label: 'Linked service', choices: services },
        ...(stages ? [{ key: 'stage', label: 'Portal stage', choices: stages }] : []),
        ...extra,
    ]
}

export function newCondition(field) {
    return { id: crypto.randomUUID(), field: field.key, operator: field.choices || ['number', 'date'].includes(field.type) ? 'is' : 'contains', value: '' }
}

const compareText = new Intl.Collator(undefined, { sensitivity: 'base', numeric: true })

export function compareContacts(first, second, sorts, fields) {
    for (const { field, direction } of sorts) {
        const a = (first[field] ?? []).filter(value => value || value === 0)
        const b = (second[field] ?? []).filter(value => value || value === 0)
        if (a.length !== b.length && (!a.length || !b.length)) return a.length ? -1 : 1
        const definition = fields.find(option => option.key === field)
        const choices = ['relationship', 'stage'].includes(field) && definition?.choices
        const result = choices && a.length && b.length
            ? choices.indexOf(a[0]) - choices.indexOf(b[0])
            : (definition?.type === 'number' || typeof a[0] === 'number' && typeof b[0] === 'number') && a.length && b.length
                ? Number(a[0]) - Number(b[0])
                : compareText.compare([...a].sort().join(', '), [...b].sort().join(', '))
        if (result) return direction === 'desc' ? -result : result
    }
    return 0
}

function FieldOptions({ fields }) {
    const groups = new Map()
    for (const field of fields) {
        const group = field.group ?? 'Shared contact'
        if (!groups.has(group)) groups.set(group, [])
        groups.get(group).push(field)
    }
    return [...groups].map(([label, items]) => <optgroup key={label} label={label}>
        {items.map(field => <option key={field.key} value={field.key}>{field.label}</option>)}
    </optgroup>)
}

export function ContactFilters({ fields, grid, update, onClose }) {
    const rules = grid.conditions ?? []
    function amend(index, patch) {
        update({ conditions: rules.map((rule, i) => i === index ? { ...rule, ...patch } : rule) })
    }
    return <div className="contact-filters" role="dialog" aria-label="Filter conditions">
        <div className="contact-filter-heading"><b>Filter</b>
            <label>Match <select aria-label="Match conditions" value={grid.logic ?? 'all'} onChange={event => update({ logic: event.target.value })}>
                <option value="all">All conditions</option><option value="any">Any condition</option>
            </select></label>
            <button aria-label="Close filters" onClick={onClose}><X size={15}/></button>
        </div>
        {rules.map((rule, index) => {
            const field = fields.find(item => item.key === rule.field) ?? fields[0]
            const operators = field.type === 'number' ? ['is', 'is not', 'greater than', 'less than', ...emptyOperators]
                : field.type === 'date' ? ['is', 'is not', 'is before', 'is after', ...emptyOperators]
                : field.choices ? choiceOperators : textOperators
            return <div className="contact-filter-rule" key={rule.id}>
                <span>{index === 0 ? 'Where' : grid.logic === 'any' ? 'Or' : 'And'}</span>
                <select aria-label={'Filter field ' + (index + 1)} value={field.key} onChange={event => {
                    const next = fields.find(item => item.key === event.target.value)
                    amend(index, { ...newCondition(next), id: rule.id })
                }}><FieldOptions fields={fields}/></select>
                <select aria-label={'Filter operator ' + (index + 1)} value={rule.operator}
                    onChange={event => amend(index, { operator: event.target.value })}>
                    {operators.map(operator => <option key={operator}>{operator}</option>)}
                </select>
                {emptyOperators.includes(rule.operator) ? <span/> : field.choices ?
                    <select aria-label={'Filter value ' + (index + 1)} value={rule.value ?? ''} onChange={event => amend(index, { value: event.target.value })}>
                        <option value="">Choose a value</option>
                        {field.choices.map(value => <option key={value}>{value}</option>)}
                    </select> :
                    <input aria-label={'Filter value ' + (index + 1)} placeholder="Enter a value" type={['number','date'].includes(field.type) ? field.type : 'text'} step={field.type === 'number' ? 'any' : undefined} value={rule.value ?? ''}
                        onChange={event => amend(index, { value: event.target.value })}/>}
                <button aria-label={'Remove filter ' + (index + 1)}
                    onClick={() => update({ conditions: rules.filter((_, i) => i !== index) })}><X size={15}/></button>
            </div>
        })}
        <div className="contact-filter-actions">
            <button onClick={() => update({ conditions: [...rules, newCondition(fields[0])] })}>
                <Plus size={14}/>Add condition
            </button>
            {!!rules.length && <button onClick={() => update({ conditions: [] })}>Clear filters</button>}
        </div>
    </div>
}

export function ContactSort({ fields, sorts, update, onClose }) {
    function amend(index, patch) {
        update(sorts.map((rule, i) => i === index ? { ...rule, ...patch } : rule))
    }

    function move(index, offset) {
        const shifted = sorts.slice()
        const target = index + offset
        ;[shifted[index], shifted[target]] = [shifted[target], shifted[index]]
        update(shifted)
    }

    const unused = fields.find(field => !sorts.some(rule => rule.field === field.key))

    return <div className="contact-filters contact-sort-panel" role="dialog" aria-label="Sort contacts">
        <div className="contact-filter-heading"><b>Sort</b><button aria-label="Close sort" onClick={onClose}><X size={15}/></button></div>
        {sorts.map((rule, index) => <div className="contact-sort-rule" key={rule.field}>
            <span className="sort-priority">{index + 1}</span>
            <select aria-label={'Sort field ' + (index + 1)} value={rule.field}
                onChange={event => {
                    const next = fields.find(field => field.key === event.target.value)
                    amend(index, { field: next.key, direction: next.sortLabels ? 'desc' : rule.direction })
                }}>
                <FieldOptions fields={fields.filter(field => field.key === rule.field || !sorts.some(other => other.field === field.key))}/>
            </select>
            <select aria-label={'Sort direction ' + (index + 1)} value={rule.direction}
                onChange={event => amend(index, { direction: event.target.value })}>
                <option value="asc">{fields.find(field => field.key === rule.field)?.sortLabels?.asc ?? 'Ascending'}</option>
                <option value="desc">{fields.find(field => field.key === rule.field)?.sortLabels?.desc ?? 'Descending'}</option>
            </select>
            <button aria-label={'Move sort ' + (index + 1) + ' up'} disabled={index === 0} onClick={() => move(index, -1)}><ArrowUp size={13}/></button>
            <button aria-label={'Move sort ' + (index + 1) + ' down'} disabled={index === sorts.length - 1} onClick={() => move(index, 1)}><ArrowDown size={13}/></button>
            <button aria-label={'Remove sort ' + (index + 1)} onClick={() => update(sorts.filter((_, i) => i !== index))}><X size={13}/></button>
        </div>)}
        <div className="contact-filter-actions">
            {unused && <button onClick={() => update([...sorts, { field: unused.key, direction: unused.sortLabels ? 'desc' : 'asc' }])}><Plus size={14}/>Add sort</button>}
            {!!sorts.length && <button onClick={() => update([])}>Clear sort</button>}
        </div>
    </div>
}

function FieldSearch({ query, setQuery }) {
    return (
        <div className="field-search-box"><Search size={15} aria-hidden="true"/>
            <input type="search" className="field-search" aria-label="Find fields" placeholder="Find a field" value={query}
                onChange={event => setQuery(event.target.value)}/>
        </div>
    )
}

function matchesField([, label, , group = 'Shared contact'], query) {
    const search = query.trim().toLowerCase()
    return label.toLowerCase().includes(search) || group.toLowerCase().includes(search)
}

function OrganizeFields({ accountScroll, scrollKey, columns, hiddenColumns, moveColumn, required, toggle, setVisible }) {
    const [query, setQuery] = React.useState('')
    const searching = Boolean(query.trim())
    const position = React.useRef(accountScroll?.top)
    const timer = React.useRef(null)
    const save = accountScroll?.save
    const flush = React.useCallback(() => {
        if (timer.current === null) return
        clearTimeout(timer.current)
        timer.current = null
        save(position.current)
    }, [save])
    React.useEffect(() => {
        window.addEventListener('pagehide', flush)
        return () => {
            window.removeEventListener('pagehide', flush)
            flush()
        }
    }, [flush])
    // Search results start at the top without overwriting the full list position.
    const restored = React.useRef(0)
    const restoreScroll = React.useCallback(list => {
        if (!list || searching) return
        if (position.current == null) {
            try {
                position.current = Number(localStorage.getItem(scrollKey) ?? sessionStorage.getItem(scrollKey)) || 0
            } catch {
                position.current = 0
            }
        }
        list.scrollTop = position.current
        // A different screen size can clamp the saved offset. Don't sync that as a user scroll.
        restored.current = list.scrollTop
    }, [scrollKey, searching])
    function rememberScroll(event) {
        const top = event.currentTarget.scrollTop
        if (top === restored.current) return
        restored.current = position.current = top
        if (save) {
            clearTimeout(timer.current)
            timer.current = setTimeout(flush, 400)
        } else {
            try { localStorage.setItem(scrollKey, String(top)) } catch { /* Demo storage is optional. */ }
        }
    }
    const visibleMatches = columns.filter(column => matchesField(column, query))
    const hiddenMatches = hiddenColumns.filter(column => matchesField(column, query))
    const showable = hiddenMatches.map(([key]) => key)
    const hideable = visibleMatches.map(([key]) => key).filter(key => !required.has(key))
    function visibility(key, label, shown) {
        const locked = required.has(key)
        const action = locked ? label + ' is always visible' : (shown ? 'Hide ' : 'Show ') + label
        const Icon = shown ? Eye : EyeOff
        return <button type="button" className="field-visibility" disabled={locked}
            title={action} aria-label={action} onClick={() => toggle(key)}>
            <Icon size={15} aria-hidden="true"/>
        </button>
    }
    const [dragged, setDragged] = React.useState(null)
    const [drop, setDrop] = React.useState(null)
    const finish = () => { setDragged(null); setDrop(null) }
    return <>
        <p className="organize-help">Drag to reorder. Use the eye to hide or show a field.</p>
        <FieldSearch query={query} setQuery={setQuery}/>
        <div className="organize-bulk" role="group" aria-label="Field visibility">
            <span>{searching ? 'Matching fields' : 'All fields'} ({visibleMatches.length + hiddenMatches.length})</span>
            <button type="button" disabled={!showable.length} onClick={() => setVisible(showable, true)}>Show all</button>
            <button type="button" disabled={!hideable.length} onClick={() => setVisible(hideable, false)}>Hide all</button>
        </div>
        {!visibleMatches.length && !hiddenMatches.length && <p role="status">No matching fields.</p>}
        <ol ref={restoreScroll} key={query} onScroll={searching ? undefined : rememberScroll}
            className="manage-field-items organize-list" aria-label="Column order and visibility">
            {searching && visibleMatches.length > 0 && <li className="hidden-fields-heading">Visible fields ({visibleMatches.length})</li>}
            {visibleMatches.map(([key, label], index) => key === 'contact'
                ? <li key={key}><LockKeyhole size={14}/>{label}<small>Fixed first</small>{visibility(key, label, true)}</li>
                : searching ? <li key={key}><span>{label}</span>{visibility(key, label, true)}</li>
                : <li key={key} draggable
                    data-drop={drop?.key === key ? drop.edge : undefined}
                    onDragStart={event => {
                        event.dataTransfer.effectAllowed = 'move'
                        event.dataTransfer.setData('text/plain', key)
                        setDragged(key)
                    }}
                    onDragOver={event => {
                        if (!dragged || dragged === key) return
                        event.preventDefault()
                        const rect = event.currentTarget.getBoundingClientRect()
                        setDrop({ key, edge: event.clientY > rect.top + rect.height / 2 ? 'after' : 'before' })
                    }}
                    onDragEnd={finish}
                    onDrop={event => {
                        event.preventDefault()
                        if (dragged && drop?.key === key) moveColumn(dragged, key, drop.edge === 'after')
                        finish()
                    }}>
                    <GripVertical size={15}/><span>{label}</span>
                    <button type="button" aria-label={'Move ' + label + ' up'} disabled={index <= 1}
                        onClick={() => moveColumn(key, columns[index-1][0], false)}><ArrowUp size={14}/></button>
                    <button type="button" aria-label={'Move ' + label + ' down'} disabled={index === columns.length - 1}
                        onClick={() => moveColumn(key, columns[index+1][0], true)}><ArrowDown size={14}/></button>
                    {visibility(key, label, true)}
                </li>)}
            {hiddenMatches.length > 0 && <li className="hidden-fields-heading">Hidden fields ({hiddenMatches.length})</li>}
            {hiddenMatches.map(([key, label]) => <li key={key} className="hidden-field">
                <span>{label}</span>{visibility(key, label, false)}
            </li>)}
        </ol>
    </>
}

function FieldCategory({ group, items, total, visible, hidden, required, setVisible, filtered, expanded, onToggle, children }) {
    const panelId = React.useId()
    const keys = items.map(([key]) => key).filter(key => !required.has(key))
    const shown = keys.filter(key => !hidden.includes(key)).length
    const allShown = shown === keys.length
    const Icon = shown ? Eye : EyeOff
    const action = (allShown ? 'Hide' : 'Show') + (filtered ? ' matching' : ' all') + ' fields in ' + group
    return <fieldset aria-label={group}>
        <legend><span className="field-category-heading">
            <button type="button" className="field-category-toggle" aria-expanded={expanded}
                aria-controls={panelId} onClick={onToggle}>
                <ChevronDown size={14} aria-hidden="true"/>{group}
                <span className="field-category-count" aria-label={visible + ' of ' + total + ' visible'}>{visible}/{total}</span>
            </button>
            {keys.length > 0 && <button type="button" aria-label={action} title={action}
                aria-pressed={allShown ? true : shown ? 'mixed' : false}
                onClick={() => setVisible(keys, !allShown)}>
                <Icon size={15} aria-hidden="true"/>
            </button>}
        </span></legend>
        <div id={panelId} className="contact-accordion-content" data-expanded={expanded} inert={!expanded}>
            <div className="contact-accordion-inner">{children}</div>
        </div>
    </fieldset>
}

export function ManageContactFields({ organizeScroll, organizeScrollKey, organizeFields, onModeChange, openGroup, onGroupChange, moveColumn, personal, columns, hidden, update, onClose, workspace, onCreateField, onEditField, onPreviewType, onDeleteField, initialEdit, required, fieldAccess, onFieldAccessChange }) {
    const [query, setQuery] = React.useState('')
    const [searchGroup, setSearchGroup] = React.useState(undefined)
    const [adding, setAdding] = React.useState(false)
    const [editing, setEditing] = React.useState(initialEdit ?? null)
    const [deleting, setDeleting] = React.useState(null)
    const [deleteError, setDeleteError] = React.useState('')
    const organizing = organizeFields === true && !editing && !adding && !deleting
    function resetForm() {
        setAdding(false)
        setEditing(null)
        setDeleting(null)
        setDeleteError('')
    }
    const visible = columns.filter(([key]) => !hidden.includes(key))
    function setVisible(keys, shown) {
        const next = new Set(hidden)
        for (const key of keys) {
            if (shown) next.delete(key)
            else if (!required.has(key)) next.add(key)
        }
        update([...next])
    }
    const toggle = key => setVisible([key], hidden.includes(key))
    const editingField = columns.find(([key]) => key === editing)?.[4]
    const deletingField = columns.find(([key]) => key === deleting)?.[4]
    const groups = new Map()
    for (const column of columns) {
        const group = column[3] ?? 'Shared contact'
        if (!groups.has(group)) groups.set(group, [])
        groups.get(group).push(column)
    }
    const categories = [...groups].map(([group, all]) => ({
        group, items: all.filter(column => matchesField(column, query)),
        total: all.length, visible: all.filter(([key]) => !hidden.includes(key)).length,
    })).filter(category => category.items.length)
    const filtered = Boolean(query.trim())
    const expandedGroup = filtered ? (searchGroup === undefined ? categories[0]?.group : searchGroup) : openGroup
    const selectGroup = filtered ? setSearchGroup : onGroupChange
    return <div className="contact-filters manage-fields-panel portal-fields-panel" role="dialog" aria-label="Manage fields">
        <div className="contact-filter-heading"><b>Manage fields</b><span className="field-count">{visible.length} visible</span>
            {!adding && !editing && !deleting && <button type="button" className="organize-toggle" aria-pressed={organizing}
                onClick={() => onModeChange(!organizing)}><GripVertical size={14}/>{organizing ? 'Done' : 'Organize'}</button>}
            <button aria-label="Close manage fields" onClick={onClose}><X size={15}/></button></div>
        {personal && <small className="field-save-hint">Saved for you in this view</small>}
        {organizing ? <OrganizeFields key={organizeScrollKey} accountScroll={organizeScroll} scrollKey={organizeScrollKey} columns={visible} moveColumn={moveColumn} required={required}
            hiddenColumns={columns.filter(([key]) => hidden.includes(key))} toggle={toggle} setVisible={setVisible}/> : <>
        <label className="field-access-preview">Preview as
            <select aria-label="Field access preview" value={fieldAccess}
                onChange={event => { onFieldAccessChange(event.target.value); resetForm() }}>
                <option value="admin">Portal admin</option><option value="staff">Staff</option>
            </select>
        </label>
        <FieldSearch query={query} setQuery={value => { setQuery(value); setSearchGroup(undefined) }}/>
        <div className="manage-field-items">
            {categories.map(({group, items, total, visible}) => <FieldCategory key={group}
                group={group} items={items} total={total} visible={visible} hidden={hidden} required={required}
                setVisible={setVisible} filtered={filtered} expanded={expandedGroup === group}
                onToggle={() => selectGroup(expandedGroup === group ? null : group)}>
                {items.map(([key, label, , , field]) => <div key={key} className="manage-field-row">
                    <label>
                        <input type="checkbox" checked={!hidden.includes(key)} disabled={required.has(key)}
                            onChange={() => toggle(key)}/>
                        <span>{label}{field?.custom && <small className="field-creator">Created by {field.createdBy ?? 'unrecorded creator'}</small>}</span>
                        {required.has(key) ? <small>Permanent</small> : field?.custom && <small className="field-provenance">Custom</small>}
                    </label>
                    {field?.custom && onEditField && <button className="field-definition-action" aria-label={'Edit ' + label}
                        title="Edit field" onClick={() => { resetForm(); setEditing(key) }}><Pencil size={12}/></button>}
                    {field?.custom && onDeleteField && <button className="field-definition-action field-remove-action"
                        aria-label={'Delete ' + label} aria-haspopup="dialog" title="Delete field"
                        onClick={() => { resetForm(); setDeleting(key) }}><Trash2 size={12}/></button>}
                </div>)}
            </FieldCategory>)}
            {!categories.length && <p>No matching fields.</p>}
        </div>
        {deletingField && onDeleteField ? <div className="field-delete-confirmation" role="alertdialog"
            aria-labelledby="delete-field-title" aria-describedby="delete-field-description">
            <b id="delete-field-title">Delete {deletingField.label}?</b>
            <p id="delete-field-description">This removes the field, its saved values, and its settings in this portal’s views.</p>
            {deleteError && <p role="alert" className="engagement-error">{deleteError}</p>}
            <div className="contact-filter-actions">
                <button autoFocus onClick={resetForm}>Keep field</button>
                <button className="field-delete-confirm" onClick={() => {
                    const error = onDeleteField(deletingField.key)
                    if (error) setDeleteError(error)
                    else resetForm()
                }}>Delete field</button>
            </div>
        </div> : (adding || editingField) && onCreateField ? <CustomFieldForm key={editing ?? 'new'} portal={workspace}
            knownFields={columns.map(([key, label]) => ({ key, label }))} existing={editingField}
            onPreview={editingField ? onPreviewType : undefined}
            onSubmit={(field, reviewed) => {
                const error = editingField ? onEditField(field, reviewed) : onCreateField(field)
                if (error) return error
                resetForm()
                setQuery('')
            }}
            onCancel={resetForm}/> : <div className="contact-filter-actions">
            {onCreateField && <button onClick={() => { resetForm(); setAdding(true) }}><Plus size={14}/>Add custom field</button>}
            {!!hidden.length && <button onClick={() => update([])}>Show all fields</button>}
            {!onCreateField && <p>Only portal admins can manage field definitions.</p>}
        </div>}
        </>}
    </div>
}

export function ContactGroup({ fields, rules, groupCount, onChange, onCollapse, onClose }) {
    const unused = fields.find(field => !rules.some(rule => rule.field === field.key))

    function changeRule(index, patch) {
        onChange(rules.map((rule, i) => i === index ? { ...rule, ...patch } : rule))
    }

    function move(index, offset) {
        const next = rules.slice()
        const [rule] = next.splice(index, 1)
        next.splice(index + offset, 0, rule)
        onChange(next)
    }

    return <div className="contact-filters contact-group-panel" role="dialog" aria-label="Group contacts">
        <div className="contact-filter-heading"><b>Group</b><button aria-label="Close grouping" onClick={onClose}><X size={15}/></button></div>
        {rules.map((rule, index) => <div className="contact-sort-rule" key={rule.field}>
            <span className="sort-priority">{index + 1}</span>
            <select aria-label={'Group field ' + (index + 1)} value={rule.field}
                onChange={event => changeRule(index, { field: event.target.value })}>
                <FieldOptions fields={fields.filter(field => field.key === rule.field || !rules.some(other => other.field === field.key))}/>
            </select>
            <select aria-label={'Group order ' + (index + 1)} value={rule.direction}
                onChange={event => changeRule(index, { direction: event.target.value })}>
                <option value="asc">Ascending</option><option value="desc">Descending</option>
            </select>
            <button aria-label={'Move grouping ' + (index + 1) + ' up'} disabled={index === 0} onClick={() => move(index, -1)}><ArrowUp size={13}/></button>
            <button aria-label={'Move grouping ' + (index + 1) + ' down'} disabled={index === rules.length - 1} onClick={() => move(index, 1)}><ArrowDown size={13}/></button>
            <button aria-label={'Remove grouping ' + (index + 1)} onClick={() => onChange(rules.filter((_, i) => i !== index))}><X size={13}/></button>
        </div>)}
        <div className="contact-filter-actions">
            {unused && <button onClick={() => onChange([...rules, { field: unused.key, direction: 'asc' }])}><Plus size={14}/>Add group</button>}
            {rules.length > 0 && groupCount > 0 && <>
                <button onClick={() => onCollapse(true)}>Collapse all</button>
                <button onClick={() => onCollapse(false)}>Expand all</button>
            </>}
            {rules.length > 0 && <button onClick={() => onChange([])}>Clear grouping</button>}
        </div>
    </div>
}
