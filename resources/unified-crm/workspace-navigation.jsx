import React, { useEffect, useRef, useState } from 'react'
import { ChevronRight, Inbox, LockKeyhole, Menu, Plus, Search, Users, X } from 'lucide-react'
import { contactViewsFor } from './saved-contact-views'
import { NavFold, SidebarSavedViews } from './sidebar-saved-views'
import { searchSidebar, sidebarViews } from './sidebar-search'
import { allContacts } from './contact-queues'
import { TodayReminder } from './today-reminder'

const groupNames = { mine: 'My views', shared: 'Shared views', starters: 'Starter views' }
const isService = scope => scope !== 'intake' && scope !== 'triage'

export function WorkspaceNavigation({ items, db, connection, location, scope, sidebar, saveSidebar, openWorkspace, navigate, openManualLead, savedActions }) {
    const [mobileOpen, setMobileOpen] = useState(false)
    const [query, setQuery] = useState('')
    const [expanded, setExpanded] = useState(scope)
    const search = useRef(null)
    const nav = useRef(null)
    const workspaces = [items[0], ['triage', allContacts.name, Users], ...items.slice(1)]
    const { page, viewId } = location
    const activeId = page === 5 || page === 4 ? viewId : null
    const results = query.trim() ? searchSidebar(query, workspaces, db, contactViewsFor) : null

    useEffect(() => {
        setMobileOpen(false)
        setExpanded(scope)
        setQuery('')
    }, [scope, page, viewId])

    // Keep the destination in view after the previous branch folds away.
    useEffect(() => {
        const target = nav.current.querySelector('[aria-current="page"]')
        if (!target || target.closest('[inert]')) return
        const frame = requestAnimationFrame(() => target.scrollIntoView({ block: 'nearest' }))
        return () => cancelAnimationFrame(frame)
    }, [scope, page, viewId, expanded])

    useEffect(() => {
        function shortcut(e) {
            if (e.key !== '/' || e.defaultPrevented || e.metaKey || e.ctrlKey || e.altKey ||
                e.target.closest('input, textarea, select, [contenteditable], [role="textbox"]') || document.querySelector('dialog[open]')) return
            e.preventDefault()
            search.current.focus()
            search.current.select()
        }
        document.addEventListener('keydown', shortcut)
        return () => document.removeEventListener('keydown', shortcut)
    }, [])

    function select({ scope: target, page, id, group }) {
        const patch = {}
        if (isService(target) && sidebar.servicesCollapsed) patch.servicesCollapsed = false
        if (group && (sidebar[target]?.[group] ?? group !== 'starters')) patch[target] = { ...sidebar[target], [group]: false }
        if (Object.keys(patch).length) saveSidebar(patch)
        setQuery('')
        setMobileOpen(false)
        setExpanded(target)
        navigate(target === 'triage' ? 'intake' : target, page, null, 0, { viewId: id })
        if (results) requestAnimationFrame(() => nav.current?.querySelector('[aria-current="page"]')?.focus())
    }

    function workspace([key, title, Icon]) {
        const current = scope === key && page !== 6
        const open = key === expanded
        const directory = key === 'triage'
        const { links, views, starters } = sidebarViews(key, db, contactViewsFor)
        const primary = directory ? links.filter(link => link.id !== allContacts.id || link.page === 0) : links.filter(link => link.page !== 3)
        const selected = current && views.find(view => view.id === activeId)
        const collapsed = { mine: selected?.access !== 'personal', shared: !selected || selected.access === 'personal', ...sidebar[key] }
        const directoryActive = current && directory && activeId === allContacts.id
        return <div key={key} className={'workspace-group' + (directory ? ' workspace-triage' : '')}>
            <div className={'directory-heading' + (current ? ' is-current' : '')}>
                <button className="workspace-switch" aria-current={directoryActive ? 'page' : undefined}
                    onClick={() => { setMobileOpen(false); setExpanded(key); openWorkspace(key) }}>
                    <Icon/><span>{title}</span>
                    {current && !open && <span className="workspace-here" aria-hidden="true">Current</span>}
                </button>
                <button className="workspace-expand" aria-expanded={open} aria-controls={'scope-' + key}
                    aria-label={(open ? 'Collapse ' : 'Expand ') + title}
                    onClick={() => setExpanded(open ? null : key)}><ChevronRight/></button>
                {directory && <button className="triage-quick-add" aria-label="Add unassigned lead" title="Add lead" onClick={openManualLead}><Plus/></button>}
            </div>
            <NavFold id={'scope-' + key} open={open}>
                <div className="workspace-views">
                    {primary.map(link => {
                        const active = current && (link.page === 0 ? [0, 3].includes(page) :
                            link.page === 1 ? page === 1 || page === 4 && !activeId : link.id === activeId)
                        const LinkIcon = link.page === 0 ? Inbox : directory ? LockKeyhole : Users
                        return <button key={link.name} aria-current={active ? 'page' : undefined}
                            title={link.description && link.description + ' Built-in view. Cannot be renamed or deleted.'}
                            onClick={() => select({ ...link, scope: key })}>
                            <LinkIcon/><span>{link.name}</span>
                        </button>
                    })}
                    <div className="directory-custom-views">
                        <SidebarSavedViews {...(key === scope ? savedActions : {})} workflow={isService(key)}
                            views={views} starters={starters} collapsed={collapsed} activeId={current ? activeId : null}
                            onCollapseChange={groups => saveSidebar({ [key]: groups })}
                            onOpen={id => select({ scope: key, page: 5, id })}/>
                    </div>
                </div>
            </NavFold>
        </div>
    }

    function clear() {
        setQuery('')
        search.current.focus()
    }
    return <>
        <div className="workspace-search">
            <button className="workspace-menu" aria-label="Workspaces" aria-controls="workspace-list" aria-expanded={mobileOpen}
                onClick={() => { setQuery(''); setMobileOpen(!mobileOpen) }}>{mobileOpen ? <X/> : <Menu/>}</button>
            <Search/><input ref={search} aria-label="Find a view" placeholder="Find a view" aria-keyshortcuts="/"
                value={query} onChange={e => setQuery(e.target.value)}
                onKeyDown={e => {
                    if (e.key === 'Escape') clear()
                    if (e.key === 'Enter' && results?.length) select(results[0])
                    if (e.key === 'ArrowDown' && results?.length) { e.preventDefault(); nav.current.querySelector('button').focus() }
                }}/>
            {query ? <button aria-label="Clear view search" onClick={clear}><X/></button> : <kbd>/</kbd>}
        </div>
        <nav id="workspace-list" data-open={mobileOpen || Boolean(results)} ref={nav} aria-label="CRM workspaces" onKeyDown={e => {
            if (e.key === 'Escape' && mobileOpen && !results) setMobileOpen(false)
            if (!results) return
            if (e.key === 'Escape') clear()
            if (['ArrowDown', 'ArrowUp'].includes(e.key)) {
                e.preventDefault()
                if (e.key === 'ArrowUp') (e.target.previousElementSibling ?? search.current).focus()
                else e.target.nextElementSibling?.focus()
            }
        }}>
            {results && <div className="workspace-results">
                {!results.length && <p role="status">No matching views. Try a service or task.</p>}
                {results.map(({ Icon, ...result }) =>
                    <button key={[result.scope, result.page, result.id].join(':')} onClick={() => select(result)}>
                        <Icon/><span>{result.name}<small>{result.title}{result.group && ' · ' + (result.group === 'starters' && isService(result.scope) ? 'Workflow' : groupNames[result.group])}</small></span>
                    </button>)}
            </div>}
            <div hidden={!!results}>
                {connection && <TodayReminder connection={connection} db={db} navigate={navigate}/>}
                {workspace(workspaces[0])}
                {workspace(workspaces[1])}
                <div className="workspace-services" role="group" aria-labelledby="workspace-services-caption">
                    <button className="workspace-services-caption" id="workspace-services-caption"
                        aria-expanded={!sidebar.servicesCollapsed} aria-controls="service-workspaces"
                        onClick={() => saveSidebar({ servicesCollapsed: !sidebar.servicesCollapsed })}>
                        <ChevronRight aria-hidden="true"/>Services
                    </button>
                    <NavFold id="service-workspaces" open={!sidebar.servicesCollapsed}>{items.slice(1).map(workspace)}</NavFold>
                </div>
            </div>
        </nav>
    </>
}
