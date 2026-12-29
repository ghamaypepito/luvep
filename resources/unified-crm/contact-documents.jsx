import { filesByRequirement, filesByService } from './file-activity'
import React, { useRef, useState } from 'react'
import { FloatingHelp } from './floating-help'
import { createPortal } from 'react-dom'
import { Check, ChevronDown, FolderOpen, Files, FileSignature, FileText, Link2, Unlink, X } from 'lucide-react'

const serviceScopes = ['Education', 'Immigration', 'English', 'Shared']
const groupIcons = { '': FolderOpen, Unlinked: Unlink, 'Without files': Unlink, Agreements: FileSignature }

const groupHelp = {
    Shared: 'Start here. Link a file once and staff can use it across this contact’s services. Check All files before uploading another copy.',
    Education: 'Education is linked. Check school offers, transcripts and qualifications here. An English test result can also support English without a second upload.',
    English: 'English is linked. Record the test result here. When Education is also linked, the same result appears under Education.',
    Immigration: 'Immigration is linked. Check which forms and financial, sponsor or family evidence apply to this case. A pending item may not be needed.',
    Agreements: 'Review the agreements for the linked services. A document shared by two services needs only one review. Acceptance here does not sign an agreement.',
}

export function serviceIconFor(services, icons, colors) {
    return (name, size) => {
        const index = services.indexOf(name)
        const Icon = icons[index] ?? groupIcons[name] ?? Files
        return <Icon key={name} size={size} style={{ color: colors[index] ?? '#536c93' }} aria-hidden="true"/>
    }
}

export function ContactDocuments({ filter = '', setFilter, services, icons, colors, result, onReview, onPreview, children }) {
    const [mode, setMode] = useState('checklist')
    const [serviceFilter, setServiceFilter] = useState({ scope: '', tab: null })
    const service = serviceFilter.tab === 'checklist' ? '' : serviceFilter.scope
    const checklistService = serviceFilter.tab === 'files' ? '' : serviceFilter.scope

    function selectService(scope) {
        setServiceFilter({ scope, tab: !scope || serviceScopes.includes(scope) ? null : mode })
    }
    const [target, setTarget] = useState(null)
    const { files, sections, itemStatuses, sectionStatuses } = result
    const attachments = filesByRequirement(files)
    const items = sections.flatMap(section => section.items.map(item => ({ ...item, group: section.group })))
    const byKey = new Map(items.map(item => [item.id, item]))
    function scopesForKey(key) {
        const item = byKey.get(key)
        if (!item) return result.inactiveServices?.[key] ?? []
        return item.services.length ? item.services : [item.group]
    }
    const groupedFiles = filesByService(files, scopesForKey)
    const filters = [...serviceScopes, 'Unlinked']
    for (const scope of groupedFiles.keys()) {
        if (!filters.includes(scope)) filters.push(scope)
    }
    if (service && !filters.includes(service)) filters.push(service)
    const requirementName = key => byKey.get(key)?.name ?? result.requirementNames?.[key] ?? 'Unavailable requirement'
    const unlink = (file, item) => setTarget({ kind: 'unlink', item, file, last: attachments.get(item.id)?.length === 1 })
    const status = item => item.status || (attachments.has(item.id) ? 'submitted' : 'pending')
    const labels = { pending: 'Pending', submitted: 'Submitted', ...itemStatuses }
    const scopeIcon = serviceIconFor(services, icons, colors)

    function reviewButton(item, file) {
        const value = status(item)
        const label = labels[value] ?? value
        return <button type="button" className="docs-status" data-status={value} aria-haspopup="dialog"
            aria-label={item.name + ' status: ' + label + (file ? ' for ' + file.name : '')}
            onClick={() => setTarget({ kind: 'item', item, file })}>{label} <ChevronDown size={13}/></button>
    }

    function inScope(item, scope) {
        if (!scope) return true
        if (scope === 'Without files') return !attachments.has(item.id)
        if (scope === 'Agreements') return byKey.get(item.id).group === scope
        return scopesForKey(item.id).includes(scope)
    }

    const scopedSections = sections.map(section => ({
        ...section,
        group: serviceScopes.includes(checklistService) && section.group !== 'Agreements' ? checklistService : section.group,
        items: section.items.filter(item => inScope(item, checklistService)),
    }))
    const groups = Object.keys(groupHelp).map(name => ({
        name, sections: scopedSections.filter(section => section.group === name),
    }))
    const scopedItems = scopedSections.flatMap(section => section.items)
    const accepted = scopedItems.filter(item => status(item) === 'accepted').length
    const received = scopedItems.filter(item => attachments.has(item.id)).length
    const matches = item => !filter || filter === status(item)
    const linkable = files.filter(file => file.linkable)
    const unlinked = linkable.filter(file => !file.checklistKeys?.length).length
    const available = key => linkable.filter(file => !attachments.get(key)?.includes(file))

    return <div className="crm-docs">
        <div className="docs-controls">
            <button aria-pressed={mode === 'checklist'} onClick={() => setMode('checklist')}>Checklist</button>
            <button aria-pressed={mode === 'files'} onClick={() => setMode('files')}>All files ({files.length})</button>
            {mode === 'checklist' && <ServiceFilter label="Filter requirements by service"
                value={checklistService} onChange={selectService}
                options={['', ...serviceScopes, 'Agreements', 'Without files'].map(key => ({
                    key, label: key || 'All services', icon: scopeIcon(key, 16),
                    count: items.filter(item => inScope(item, key)).length,
                }))}/>}
            {mode === 'files' && <ServiceFilter label="Filter files by service" value={service} onChange={selectService}
                options={['', ...filters].map(key => ({
                    key, label: key || 'All services', icon: scopeIcon(key, 16),
                    count: key ? groupedFiles.get(key)?.length ?? 0 : files.length,
                }))}/>}
            {mode === 'checklist' && <select aria-label="Filter requirements" value={filter} onChange={e => setFilter(e.target.value)}>
                <option value="">All statuses</option>
                {Object.entries(labels).map(([key, label]) => <option key={key} value={key}>{label} ({scopedItems.filter(item => status(item) === key).length})</option>)}
            </select>}
        </div>
        <div hidden={mode !== 'files'}>{children(service ? groupedFiles.get(service) ?? [] : files, file => {
            const keys = file.checklistKeys ?? []
            return <div className="file-requirements">
                {!keys.length && <span>Not linked</span>}
                {keys.map(key => {
                    const item = byKey.get(key)
                    const name = requirementName(key)
                    const inactive = result.inactiveReviews?.[key]
                    const scopes = scopesForKey(key)
                    const description = scopes.join(' and ')
                    return <span className="file-requirement" key={key}>
                        <span className="requirement-label">
                            {scopes.length > 0 && <span className="requirement-icons" role="img" aria-label={description} title={description}>
                                {scopes.map(scope => scopeIcon(scope, 14))}
                            </span>}
                            {name}
                        </span>
                        {item ? reviewButton(item, file) : <small>
                            {inactive && (labels[inactive] ?? inactive) + ' · '}Outside current checklist
                        </small>}
                        {item && file.manageable && <button type="button" aria-haspopup="dialog"
                            aria-label={'Unlink ' + file.name + ' from ' + name} title={'Unlink from ' + name}
                            onClick={() => unlink(file, item)}><Unlink size={13}/></button>}
                    </span>
                })}
                {file.linkable && items.some(item => !keys.includes(item.id)) &&
                    <button type="button" aria-haspopup="dialog" aria-label={'Link requirement to ' + file.name}
                        onClick={() => setTarget({ kind: 'link', file })}><Link2 size={13}/> Link requirement</button>}
            </div>
        })}</div>
        {mode === 'checklist' && <>
            <div className="docs-progress">
                <b>{accepted} of {scopedItems.length} accepted</b>
                <span>{received} with files · {scopedItems.length - received} without files</span>
                <progress aria-label="Accepted requirements" max={scopedItems.length || 1} value={accepted}/>
            </div>
            {linkable.length > 0 && <p>{unlinked} unlinked · Use the link icon to reuse a file. Each requirement has its own review.</p>}
            {!scopedItems.some(matches) && <p role="status">No matching requirements.</p>}
            {!result.linkedServices.length && <p>Only shared documents are shown. Use Add service to see the next requirements.</p>}
            {result.linkedServices.includes('Accommodation') && <p>Accommodation uses shared ID. Tenancy agreements and inspection reports are in the tenant record.</p>}
            {groups.map(({ name, sections: folders }) => {
                const visible = folders.filter(folder => folder.items.some(matches))
                if (!visible.length) return null
                return <section className="docs-scope" key={name} aria-label={name + ' requirements'}>
                    <div className="docs-scope-heading">
                        {scopeIcon(name, 17)}
                        <h3>{name}</h3>
                        <FloatingHelp label={'About ' + name + ' requirements'}>
                            <b>{name} documents</b><p>{groupHelp[name]}</p>
                            <p>Link a file, then choose its review status. The section status is managed separately.</p>
                        </FloatingHelp>
                    </div>
                    {visible.map(section => {
                        const shown = section.items.filter(matches)
                        return <DocumentGroup key={section.key + filter + checklistService} section={section}
                            initialOpen={Boolean(filter || checklistService) || name === 'Shared' && section.key === 'personal'} label={sectionStatuses[section.status]}
                            review={() => setTarget({ kind: 'section', item: section })}>
                                {shown.map(item => {
                                    const linked = attachments.get(item.id) ?? []
                                    return <div key={item.id} className="docs-item">
                                        <div>
                                            <strong>{item.name}</strong>
                                            {(item.services.length > 1 || item.services.length === 1 && item.services[0] !== name) &&
                                                <small>For {item.services.join(' and ')}</small>}
                                            {linked.map(file => {
                                                const others = file.checklistKeys?.filter(key => key !== item.id) ?? []
                                                return <React.Fragment key={file.id}>
                                                    <div className="docs-attachment">
                                                        <button className="docs-preview" onClick={() => onPreview(file, linked)}>
                                                            <FileText size={14}/>{file.name}
                                                            {file.reviewer && <small> · File reviewed by {file.reviewer}</small>}
                                                        </button>
                                                        {file.manageable && <button type="button" className="docs-unlink"
                                                            aria-label={'Unlink ' + file.name + ' from ' + item.name}
                                                            aria-haspopup="dialog" title="Unlink from this requirement"
                                                            onClick={() => unlink(file, item)}>
                                                            <Unlink size={14}/> Unlink
                                                        </button>}
                                                    </div>
                                                    {others.length > 0 && <small>Also linked to {others.map(requirementName).join(', ')}</small>}
                                                </React.Fragment>
                                            })}
                                            {item.reviewer && <small>Reviewed by {item.reviewer}</small>}
                                            {item.notes && <small>{item.notes}</small>}
                                        </div>
                                        {available(item.id).length > 0 && <button title="Link uploaded file" aria-label={'Link file to ' + item.name} onClick={() => setTarget({ kind: 'link', item })}><Link2 size={15}/></button>}
                                        {reviewButton(item)}
                                    </div>
                                })}
                        </DocumentGroup>
                    })}
                </section>
            })}
        </>}
        {target && createPortal(<ReviewDialog {...target} sections={sections} linkable={available(target.item?.id)} attached={attachments.has(target.item?.id)}
            options={target.kind === 'section' ? sectionStatuses : itemStatuses}
            onSave={onReview} close={() => setTarget(null)}/>, document.body)}
    </div>
}

export function ServiceFilter({ label, value, options, onChange }) {
    const trigger = useRef(null)
    const menu = useRef(null)
    const [open, setOpen] = useState(false)
    const selected = options.find(option => option.key === value)

    function toggle() {
        const panel = menu.current
        if (panel.matches(':popover-open')) return panel.hidePopover()
        const anchor = trigger.current.getBoundingClientRect()
        panel.showPopover({ source: trigger.current })
        const below = window.innerHeight - anchor.bottom - 12
        const above = anchor.top - 12
        const flip = below < panel.offsetHeight && above > below
        panel.style.maxHeight = Math.max(above, below) + 'px'
        panel.style.left = Math.max(8, anchor.right - panel.offsetWidth) + 'px'
        panel.style.top = (flip ? anchor.top - panel.offsetHeight - 4 : anchor.bottom + 4) + 'px'
        panel.querySelector('[aria-checked=true]').focus()
    }

    function navigate(event) {
        const rows = Array.from(menu.current.children)
        const current = rows.indexOf(event.target)
        const positions = { ArrowDown: (current + 1) % rows.length, ArrowUp: (current + rows.length - 1) % rows.length,
            Home: 0, End: rows.length - 1 }
        if (event.key === 'Tab') {
            menu.current.hidePopover()
            trigger.current.focus()
        } else if (Object.hasOwn(positions, event.key)) {
            event.preventDefault()
            rows[positions[event.key]].focus()
        }
    }

    return <>
        <button type="button" ref={trigger} className="docs-service-trigger" aria-haspopup="menu"
            aria-expanded={open} aria-label={`${label}: ${selected.label} (${selected.count})`}
            onClick={toggle}>
            {selected.icon}{selected.label}<span className="docs-service-count">{selected.count}</span><ChevronDown size={14}/>
        </button>
        <div ref={menu} popover="auto" role="menu" aria-label={label}
            className="contact-file-control-popover docs-service-menu" onKeyDown={navigate}
            onToggle={event => setOpen(event.currentTarget.matches(':popover-open'))}>
            {options.map(({ key, label, icon, count }) =>
                <button key={key} type="button" role="menuitemradio" tabIndex={-1} aria-checked={value === key}
                    onClick={() => {
                        onChange(key)
                        menu.current.hidePopover()
                        trigger.current.focus({ preventScroll: true })
                    }}>
                    {icon}{label}<span className="docs-service-count">{count}</span>
                    {value === key && <Check size={15} aria-hidden="true"/>}
                </button>)}
        </div>
    </>
}

function DocumentGroup({ section, initialOpen, label, review, children }) {
    const [open, setOpen] = useState(initialOpen)
    const count = section.items.filter(item => item.status === 'accepted').length
    return <section className="docs-section">
        <div className="docs-header">
            <button className="docs-expand" aria-expanded={open} onClick={() => setOpen(!open)}>
                <ChevronDown size={15}/><span>{section.section}</span>
                <span className="docs-count">{count}/{section.items.length}</span>
            </button>
            <button className="docs-status docs-group" data-status={section.status}
                aria-label={section.section + ' status: ' + label} onClick={review}>{label} <ChevronDown size={13}/></button>
        </div>
        {open && children}
    </section>
}

function ReviewDialog({ kind, item, sections, file, last, options, attached, linkable, onSave, close }) {
    const unlink = kind === 'unlink'
    const link = kind === 'link'
    const pickRequirement = link && file
    const section = kind === 'section'
    const [value, setValue] = useState(link ? '' : item.status ?? '')
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState('')
    const dialog = useRef(null)
    React.useEffect(() => {
        const node = dialog.current
        node.showModal()
        return () => node.close()
    }, [])
    async function save(event) {
        event.preventDefault()
        setBusy(true)
        try {
            const selected = pickRequirement ? sections.flatMap(group => group.items).find(row => row.id === value) : item
            await onSave({
                kind, key: selected.id ?? selected.key, previous: selected.status,
                ...((link || unlink) && { file: file?.id ?? Number(value) }),
                ...(!link && !unlink && { status: value || null }),
            })
            close()
        } catch (failure) {
            setError(failure.message)
            setBusy(false)
        }
    }
    return <dialog ref={dialog} className="docs-review" aria-label={unlink ? 'Unlink file' : pickRequirement ? 'Link requirement' : link ? 'Link uploaded file' : 'Review status'}
        onCancel={event => busy ? event.preventDefault() : close()}>
        <form onSubmit={save}>
            <div><strong>{unlink ? 'Unlink file?' : pickRequirement ? 'Link requirement' : item.name ?? item.section}</strong><button type="button" disabled={busy} aria-label="Close" onClick={close}><X size={17}/></button></div>
            {unlink ? <>
                <p>Remove <b>{file.name}</b> from <b>{item.name}</b>?</p>
                <small>The file stays in All files. Other requirements and their reviews stay unchanged.</small>
                <small>{last ? 'This is the last file here. This requirement will return to Pending.' : 'This requirement has other files and will keep its review status.'}</small>
            </> : <>
            {file && !unlink && <p>{file.name}</p>}
            {kind === 'item' && file && <small>This review applies to the requirement across all its linked files. Other requirements keep their own reviews.</small>}
            {item?.reviewer && <small>Last reviewed by {item.reviewer}</small>}
            <label>{pickRequirement ? 'Checklist requirement' : link ? 'Uploaded file' : section ? 'Section status' : 'Requirement status'}
                <select disabled={busy} value={value} onChange={e => setValue(e.target.value)}>
                    {pickRequirement ? <>
                        <option value="">Choose a requirement</option>
                        {sections.map(group => {
                            const choices = group.items.filter(row => !file.checklistKeys?.includes(row.id))
                            return choices.length > 0 && <optgroup key={group.key} label={group.group + ' · ' + group.section}>
                                {choices.map(row => <option key={row.id} value={row.id}>{row.name}</option>)}
                            </optgroup>
                        })}
                    </> : link ? <><option value="">Choose a file</option>{linkable.map(file => <option key={file.id} value={file.id}>{file.name} · #{file.id}{file.checklistKeys?.length ? ' · Already linked (' + file.checklistKeys.length + ')' : ''}</option>)}</> : <>
                        {!section && <option value="">{attached ? 'Submitted' : 'Pending'}</option>}
                        {item.status && !options[item.status] && <option disabled value={item.status}>{item.status}</option>}
                        {Object.entries(options).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                    </>}
                </select>
            </label>
            <small>{link ? 'This keeps existing links and reviews. Check the file before linking as it may be visible on the client tracker.'
                : section ? 'Verification can unlock the next section in the client portal. Item reviews stay separate.'
                : 'This review may appear on the client tracker. File and section statuses stay separate.'}</small>
            </>}
            {error && <p role="alert">{error}</p>}
            <div><button type="button" disabled={busy} onClick={close}>Cancel</button>
                <button className="docs-save" disabled={busy || !unlink && (link ? !value : value === (item.status ?? ''))}>
                    {busy ? 'Saving…' : unlink ? 'Unlink file' : link ? 'Link file' : 'Save status'}</button></div>
        </form>
    </dialog>
}
