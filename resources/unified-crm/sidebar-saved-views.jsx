import React, { useEffect, useId, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { ChevronRight, CircleHelp, LockKeyhole, LockKeyholeOpen, UserRound, ArrowDown, ArrowUp, Bookmark, Briefcase, Copy, CircleCheck, Clock, Flag, GripVertical, List, MoreHorizontal, Pencil, Plus, Settings2, Star, Trash2, Users } from 'lucide-react'
import { suggestedCopyName, viewNameError, ViewSourceSelect } from './saved-contact-views'

const accessIcons = {
    personal: { icon: UserRound, label: 'Personal' },
    shared: { icon: Users, label: 'Shared' },
    locked: { icon: LockKeyhole, label: 'Locked' },
}
const legacyAccess = { icon: CircleHelp, label: 'Access not set' }

const viewIcons = { Bookmark, List, Star, Flag, Clock, Users, Briefcase, 'Check circle': CircleCheck }
const viewColors = ['Default', 'Blue', 'Teal', 'Green', 'Amber', 'Rose', 'Purple']

// Older views are visible to the workspace even though each user has their own layout.
const viewGroup = access => access === 'personal' ? 'mine' : 'shared'

export function NavFold({ id, open, children }) {
    return <div className="nav-fold" id={id} inert={!open} aria-hidden={!open}><div>{children}</div></div>
}

export function SidebarSavedViews({ starters = [], workflow, collapsed, onCollapseChange, userId, onAccess, sources, defaultSourceId, views, activeId, onOpen, onCreate, onEdit, onRename, onDuplicate, onDelete, onReorder }) {
    const [dragging, setDragging] = useState(null)
    const [dropTarget, setDropTarget] = useState(null)
    const [announcement, setAnnouncement] = useState('')
    const dragSource = useRef(null)
    const listRef = useRef(null)

    const tooltipId = useId()
    const [tooltip, setTooltip] = useState(null)

    function showDescription(event, view, access) {
        const text = view.description?.trim() || (
            view.id === 'new' && view.stage === '0' ? 'Contacts at the first stage in this portal.' :
                view.id === 'new' && view.relationship === 'New lead' ? 'Contacts with the New lead relationship.' :
                    view.id === 'follow' && view.relationship === 'Follow up' ? 'Contacts marked for follow-up.' : ''
        )
        if (menu || action || dragSource.current) return
        const trigger = event.currentTarget
        const rect = trigger.closest('.sidebar-view-row').getBoundingClientRect()
        setTooltip({ id: view.id, name: view.name, access: access.label, owner: view.ownerName || 'Not recorded', text, left: rect.right + 10, top: rect.top })
    }

    useEffect(() => {
        if (!tooltip) return
        const dismiss = () => setTooltip(null)
        const escape = event => { if (event.key === 'Escape') dismiss() }
        window.addEventListener('scroll', dismiss, true)
        window.addEventListener('resize', dismiss)
        document.addEventListener('keydown', escape)
        return () => {
            window.removeEventListener('scroll', dismiss, true)
            window.removeEventListener('resize', dismiss)
            document.removeEventListener('keydown', escape)
        }
    }, [tooltip])

    const [menu, setMenu] = useState(null)
    const groupId = useId()
    function setGroupCollapsed(group, value) {
        if (Boolean(collapsed[group]) !== value) onCollapseChange({ ...collapsed, [group]: value })
    }
    const groups = { mine: [], shared: [] }
    for (const view of views) groups[viewGroup(view.access)].push(view)
    const menuViews = groups[viewGroup(menu?.view.access)]
    const menuIndex = menuViews.findIndex(view => view.id === menu?.view.id)
    const [action, setAction] = useState(null)
    const [name, setName] = useState('')
    const [access, setAccess] = useState('personal')
    const [templateId, setTemplateId] = useState('')
    const [sourceId, setSourceId] = useState('')
    const [description, setDescription] = useState('')
    const [appearance, setAppearance] = useState({ icon: 'Bookmark', color: 'Default' })
    const PreviewIcon = viewIcons[appearance.icon] ?? Bookmark
    const [error, setError] = useState('')
    const menuRef = useRef(null)
    const dialogRef = useRef(null)
    const newViewRef = useRef(null)
    const triggerRef = useRef(null)

    function focusTrigger() {
        const trigger = triggerRef.current
        requestAnimationFrame(() => (trigger?.isConnected ? trigger : newViewRef.current)?.focus())
    }

    function openMenu(event, view, keyboard = false) {
        event.preventDefault()
        setTooltip(null)
        const trigger = event.currentTarget
        const rect = trigger.getBoundingClientRect()
        if (menu?.view.id === view.id && triggerRef.current === trigger && event.type === 'click') {
            setMenu(null)
            return
        }
        triggerRef.current = trigger
        setMenu({
            view,
            x: Math.max(8, Math.min(keyboard ? rect.left : event.clientX, window.innerWidth - 184)),
            y: Math.max(8, Math.min(keyboard ? rect.bottom : event.clientY, window.innerHeight - 302)),
        })
    }

    useEffect(() => {
        if (!menu) return
        menuRef.current?.querySelector('button:not(:disabled)')?.focus()
        const dismiss = event => {
            if (!menuRef.current?.contains(event.target) && !triggerRef.current?.contains(event.target)) setMenu(null)
        }
        const close = () => setMenu(null)
        document.addEventListener('pointerdown', dismiss)
        window.addEventListener('resize', close)
        return () => {
            document.removeEventListener('pointerdown', dismiss)
            window.removeEventListener('resize', close)
        }
    }, [menu])

    useEffect(() => {
        if (!action) return
        const dialog = dialogRef.current
        dialog.showModal()
        if (action.position) {
            const height = dialog.getBoundingClientRect().height
            dialog.style.top = Math.max(12, Math.min(action.position.top, window.innerHeight - height - 12)) + 'px'
        }
        if (action.kind === 'duplicate') dialog.querySelector('input')?.select()
    }, [action])

    function choose(kind) {
        setAction({
            kind,
            view: menu.view,
            position: kind === 'duplicate' ? floatingPosition(triggerRef.current) : undefined,
        })
        setAccess('personal')
        setName(kind === 'duplicate' ? suggestedCopyName(menu.view, views) : menu.view.name)
        setDescription(kind === 'duplicate' ? menu.view.description ?? '' : '')
        setAppearance({
            icon: Object.hasOwn(viewIcons, menu.view.icon) ? menu.view.icon : 'Bookmark',
            color: viewColors.includes(menu.view.color) ? menu.view.color : 'Default',
        })
        setError('')
        setMenu(null)
    }

    function floatingPosition(trigger) {
        const rect = trigger.getBoundingClientRect()
        return {
            left: Math.max(12, Math.min(rect.right + 8, window.innerWidth - 332)),
            top: rect.top,
        }
    }

    function openCreate(event) {
        triggerRef.current = event.currentTarget
        setAccess('personal')
        setTemplateId('')
        setSourceId(defaultSourceId)
        setName('')
        setDescription('')
        setAppearance({ icon: 'Bookmark', color: 'Default' })
        setError('')
        setMenu(null)
        setAction({
            kind: 'create',
            position: floatingPosition(event.currentTarget),
        })
    }

    function chooseTemplate(id) {
        const template = starters.find(item => item.id === id)
        const previous = starters.find(item => item.id === templateId)
        setTemplateId(id)
        setError('')
        if (!name || (previous && name === suggestedCopyName(previous, views))) {
            setName(template ? suggestedCopyName(template, views) : '')
        }
        if (!description || description === previous?.description) setDescription(template?.description ?? '')
        setAppearance({ icon: template?.icon ?? 'Bookmark', color: template ? 'Blue' : 'Default' })
    }

    function closeDialog() {
        dialogRef.current?.close()
        setAction(null)
        focusTrigger()
    }

    function submit(event) {
        event.preventDefault()
        if (action.kind !== 'delete') {
            const message = viewNameError(name.trim(), action.kind === 'rename' ? action.view.id : null, views)
            if (message) {
                setError(message)
                return
            }
            if (action.kind !== 'rename') setGroupCollapsed(viewGroup(access), false)
            const settings = { ...appearance, access, description: description.trim() }
            if (action.kind === 'create') onCreate(name.trim(), settings, sourceId, starters.find(item => item.id === templateId))
            else if (action.kind === 'duplicate') onDuplicate(action.view.id, name.trim(), settings)
            else onRename(action.view.id, { name: name.trim(), ...appearance })
        } else {
            onDelete(action.view.id)
        }
        closeDialog()
    }

    function reorder(items, id, destination) {
        const from = items.findIndex(view => view.id === id)
        if (from < 0 || destination < 0 || destination >= items.length || from === destination) return
        const next = [...items]
        const [view] = next.splice(from, 1)
        next.splice(destination, 0, view)
        // Keep the other group's slots untouched in the saved workspace order.
        let i = 0
        onReorder(views.map(item => viewGroup(item.access) === viewGroup(view.access) ? next[i++] : item))
        setAnnouncement(view.name + ' moved to position ' + (destination + 1) + ' of ' + next.length + '.')
    }

    function moveFromMenu(offset) {
        reorder(menuViews, menu.view.id, menuIndex + offset)
        setMenu(null)
        focusTrigger()
    }

    function startDrag(event, id, group) {
        if (event.button !== 0) return
        setTooltip(null)
        dragSource.current = { id, group, startY: event.clientY, moved: false }
        event.currentTarget.setPointerCapture(event.pointerId)
        setMenu(null)
    }

    function targetAt(event) {
        const target = document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-view-id]')
        if (!target || target.dataset.group !== dragSource.current?.group || !listRef.current?.contains(target)) return null
        const rect = target.getBoundingClientRect()
        return { id: target.dataset.viewId, side: event.clientY < rect.top + rect.height / 2 ? 'before' : 'after' }
    }

    function dragOver(event) {
        const source = dragSource.current
        if (!source || (!source.moved && Math.abs(event.clientY - source.startY) < 4)) return
        source.moved = true
        setDragging(source.id)
        const target = targetAt(event)
        setDropTarget(target?.id !== source.id ? target : null)
    }

    function finishDrag(event, commit) {
        const source = dragSource.current
        const target = commit && source?.moved ? targetAt(event) : null
        if (target && target.id !== source.id) {
            const items = groups[source.group]
            const from = items.findIndex(view => view.id === source.id)
            const index = items.findIndex(view => view.id === target.id)
            const insertion = index + Number(target.side === 'after')
            reorder(items, source.id, insertion - Number(from < insertion))
        }
        dragSource.current = null
        setDragging(null)
        setDropTarget(null)
    }

    function menuKeys(event) {
        if (event.key === 'Escape' || event.key === 'Tab') {
            event.preventDefault()
            setMenu(null)
            focusTrigger()
        } else if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
            event.preventDefault()
            const buttons = Array.from(menuRef.current.querySelectorAll('button:not(:disabled)'))
            const index = buttons.indexOf(document.activeElement)
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1 :
                (index + (event.key === 'ArrowDown' ? 1 : -1) + buttons.length) % buttons.length
            buttons[next]?.focus()
        }
    }

    const locked = menu?.view.access === 'locked'
    const owned = menu?.view.ownerId === userId
    function changeAccess(mode) {
        if (mode === 'shared' && !locked && !window.confirm('Share this view with everyone who has CRM access? Your filters, field layout, sorting and grouping will be visible and editable by the team. You will own the view.')) return
        setGroupCollapsed(viewGroup(mode), false)
        onAccess(menu.view.id, mode)
        setMenu(null)
        focusTrigger()
    }

    function renderView(view) {
        const group = viewGroup(view.access)
        const active = activeId === view.id
        const access = accessIcons[view.access] ?? legacyAccess
        const AccessIcon = access.icon
        const ViewIcon = Object.hasOwn(viewIcons, view.icon) ? viewIcons[view.icon] : Bookmark
        return <div key={view.id} className={'sidebar-view-row' + (active ? ' sel' : '')}
            data-dragging={dragging === view.id || undefined}
            data-drop={dropTarget?.id === view.id ? dropTarget.side : undefined}
            data-view-id={view.id} data-group={group}
            onContextMenu={onEdit ? event => openMenu(event, view, event.button !== 2) : undefined}>
            <button className="sidebar-saved-view" aria-current={active ? 'page' : undefined}
                aria-describedby={tooltip?.id === view.id ? tooltipId : undefined}
                onMouseEnter={event => showDescription(event, view, access)} onMouseLeave={() => setTooltip(null)}
                onFocus={event => showDescription(event, view, access)} onBlur={() => setTooltip(null)}
                onClick={() => { setTooltip(null); onOpen(view.id) }}
                onKeyDown={onEdit && (event => {
                    if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) openMenu(event, view, true)
                })}>
                <ViewIcon className="sidebar-view-icon" data-view-color={view.color}/><span>{view.name}</span>
                <AccessIcon className="sidebar-view-access" data-access={view.access} aria-hidden="true"/>
                {onReorder && groups[group].length > 1 && <span className="sidebar-view-grip" aria-hidden="true" title="Drag to reorder"
                    onPointerDown={event => startDrag(event, view.id, group)} onPointerMove={dragOver}
                    onPointerUp={event => finishDrag(event, true)} onPointerCancel={event => finishDrag(event, false)}
                    onLostPointerCapture={event => finishDrag(event, false)}
                    onClick={event => event.stopPropagation()}><GripVertical/></span>}
            </button>
            {onEdit && <button type="button" className="sidebar-view-options" aria-label={'Options for ' + view.name}
                title={'Options for ' + view.name} aria-haspopup="menu" aria-expanded={menu?.view.id === view.id}
                onClick={event => openMenu(event, view, true)}><MoreHorizontal aria-hidden="true"/></button>}
        </div>
    }

    return <div ref={listRef} className="contact-view-links" role="group" aria-label="Views under Contacts">
        {starters.length > 0 && <div className="sidebar-view-section">
            <button type="button" className="sidebar-view-toggle" aria-expanded={!collapsed.starters}
                aria-controls={groupId + '-starters'} onClick={() => setGroupCollapsed('starters', !collapsed.starters)}>
                <ChevronRight aria-hidden="true"/><span>{workflow ? 'Workflow' : 'Starter views'}</span>
            </button>
            <NavFold id={groupId + '-starters'} open={!collapsed.starters}>
                {starters.map(view => {
                    const Icon = viewIcons[view.icon]
                    return <button type="button" key={view.id} className={'starter-link' + (activeId === view.id ? ' sel' : '')}
                        aria-current={activeId === view.id ? 'page' : undefined} title={view.description}
                        onClick={() => onOpen(view.id)}><Icon aria-hidden="true"/><span>{view.name}</span></button>
                })}
            </NavFold>
        </div>}
        {Object.entries(groups).map(([group, items]) => {
            const title = group === 'mine' ? 'My views' : 'Shared views'
            const expanded = !collapsed[group]
            const id = groupId + '-' + group
            return <div key={group} className="sidebar-view-section">
                <button type="button" className="sidebar-view-toggle" aria-expanded={expanded} aria-controls={id}
                    onClick={() => setGroupCollapsed(group, expanded)}>
                    <ChevronRight aria-hidden="true"/><span>{title}</span>
                </button>
                <NavFold id={id} open={expanded}>
                    {items.length ? items.map(renderView) : <div className="sidebar-view-empty">No {group === 'mine' ? 'personal' : 'shared'} views yet</div>}
                </NavFold>
            </div>
        })}
        <span className="sidebar-view-announcement" role="status">{announcement}</span>
        {onCreate && <button ref={newViewRef} className="add-contact-view" aria-haspopup="dialog" onClick={openCreate}><Plus/>New view</button>}
        {tooltip && !menu && !action && createPortal(<div id={tooltipId} role="tooltip" className="sidebar-view-tooltip"
            style={{ left: Math.max(8, Math.min(tooltip.left, window.innerWidth - 280)),
                top: Math.max(8, Math.min(tooltip.top, window.innerHeight - 156)) }}>
            <b>{tooltip.name}</b>
            <div>{tooltip.access} · Owner: {tooltip.owner}</div>
            {tooltip.text && <div className="view-tooltip-description">{tooltip.text}</div>}
        </div>, document.body)}
        {menu && createPortal(<div ref={menuRef} className="saved-view-menu" role="menu"
            aria-label={'Actions for ' + menu.view.name} style={{ left: menu.x, top: menu.y }} onKeyDown={menuKeys}
            onContextMenu={event => event.preventDefault()}>
            {(!menu.view.access || owned) && <button role="menuitem" tabIndex={-1}
                onClick={() => changeAccess(menu.view.access === 'shared' ? 'locked' : 'shared')}>
                {locked ? <LockKeyholeOpen size={15}/> : menu.view.access === 'shared' ? <LockKeyhole size={15}/> : <Users size={15}/>}
                {locked ? 'Unlock view' : menu.view.access === 'shared' ? 'Lock view' : 'Share view'}
            </button>}
            {owned && menu.view.access === 'shared' && <button role="menuitem" tabIndex={-1}
                onClick={() => { if (window.confirm('Make this view personal? Other staff will lose access to this view.')) changeAccess('personal') }}>
                <UserRound size={15}/>Make personal</button>}
            <button role="menuitem" disabled={locked} tabIndex={-1} onClick={() => {
                onEdit(menu.view.id)
                setMenu(null)
            }}><Settings2 size={15}/>Edit view</button>
            <button role="menuitem" tabIndex={-1} disabled={locked} onClick={() => choose('rename')}><Pencil size={15}/>Rename</button>
            <button role="menuitem" tabIndex={-1} onClick={() => choose('duplicate')}><Copy size={15}/>Duplicate view</button>
            <button role="menuitem" tabIndex={-1} disabled={menuIndex <= 0} onClick={() => moveFromMenu(-1)}><ArrowUp size={15}/>Move up</button>
            <button role="menuitem" tabIndex={-1} disabled={menuIndex >= menuViews.length - 1} onClick={() => moveFromMenu(1)}><ArrowDown size={15}/>Move down</button>
            <button role="menuitem" tabIndex={-1} className="danger" disabled={locked || (!!menu.view.access && !owned)} onClick={() => choose('delete')}><Trash2 size={15}/>Delete</button>
        </div>, document.body)}
        {action && createPortal(<dialog ref={dialogRef} className={'saved-view-dialog' + (action.position ? ' saved-view-create-dialog' : '')}
            style={action.position} aria-labelledby="saved-view-dialog-title"
            onCancel={event => { event.preventDefault(); closeDialog() }}>
            <form onSubmit={submit}>
                <h2 id="saved-view-dialog-title">{action.kind === 'create' ? 'New view' : action.kind === 'duplicate' ? 'Duplicate view' : action.kind === 'rename' ? 'Rename view' : 'Delete view?'}</h2>
                {action.kind === 'create' && starters.length > 0 && <div className="saved-view-source">
                    <label>Layout<select value={templateId} onChange={event => chooseTemplate(event.target.value)}>
                        <option value="">Default layout</option>
                        {starters.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
                    </select></label>
                </div>}
                {action.kind !== 'delete'
                    ? <label>View name<input autoFocus maxLength={60} required value={name} placeholder="e.g. Follow up this week"
                        onChange={event => { setName(event.target.value); setError('') }}/></label>
                    : <p>Delete <b>{action.view.name}</b> from this workspace? Contacts in the view will remain.</p>}
                {['create', 'duplicate'].includes(action.kind) && <div className="saved-view-source">
                    <label>View access<select value={access} onChange={event => setAccess(event.target.value)}>
                        <option value="personal">Personal</option>
                        <option value="shared">Shared</option>
                        <option value="locked">Locked</option>
                    </select></label>
                    <small>{access === 'personal' ? 'Only you can see and edit this view.' : access === 'shared' ? 'Everyone with CRM access can see and edit the layout.' : 'Everyone can see the layout. Only you can unlock it.'}</small>
                </div>}
                {action.kind === 'create' && sources && <ViewSourceSelect sources={sources} value={sourceId} onChange={setSourceId}>
                    Contacts update as services change. Filters and fields are copied once and can be edited separately.
                </ViewSourceSelect>}
                {(action.kind === 'create' || action.kind === 'duplicate') &&
                    <label className="saved-view-description-field">Description
                        <textarea rows={3} maxLength={500} value={description} placeholder="What is this view used for?"
                            onChange={event => setDescription(event.target.value)}/>
                    </label>}
                {action.kind !== 'delete' && <div className="saved-view-appearance">
                    <label>Icon<select value={appearance.icon}
                        onChange={event => setAppearance({ ...appearance, icon: event.target.value })}>
                        {Object.keys(viewIcons).map(icon => <option key={icon}>{icon}</option>)}
                    </select></label>
                    <fieldset>
                        <legend>Icon color</legend>
                        <div className="saved-view-colors">
                            {viewColors.map(color => <button key={color} type="button" title={color}
                                aria-label={color} aria-pressed={appearance.color === color} data-view-color={color}
                                onClick={() => setAppearance({ ...appearance, color })}/>)}
                        </div>
                    </fieldset>
                    <div className="saved-view-preview">
                        <PreviewIcon size={16} data-view-color={appearance.color}/>
                        <span>{name.trim() || 'View name'}</span>
                    </div>
                </div>}
                {error && <p role="alert" className="engagement-error">{error}</p>}
                <div className="saved-view-dialog-actions">
                    <button type="button" autoFocus={action.kind === 'delete'} onClick={closeDialog}>Cancel</button>
                    <button className={action.kind === 'delete' ? 'danger' : 'primary'}>
                        {action.kind === 'delete' ? 'Delete view' : action.kind === 'create' ? 'Create view' : action.kind === 'duplicate' ? 'Save copy' : 'Save name'}
                    </button>
                </div>
            </form>
        </dialog>, document.body)}
    </div>
}
