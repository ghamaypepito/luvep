import React, { useEffect, useRef, useState } from 'react'
import { Download, Eye, FileText, MoreHorizontal, Pencil, Tag, Trash2 } from 'lucide-react'
import { fileSize } from './contact-file-upload'

export function ContactFileRow({ renderLinks, file, statuses, onPreview, onManage }) {
    const options = useRef(null)
    const menu = useRef(null)
    const [menuOpen, setMenuOpen] = useState(false)
    const [action, setAction] = useState(null)

    function openMenu(event) {
        event.preventDefault()
        const popup = menu.current
        if (popup.matches(':popover-open')) {
            popup.hidePopover()
            return
        }
        options.current.focus({ preventScroll: true })
        popup.showPopover()

        const anchor = options.current.getBoundingClientRect()
        const x = event.type === 'contextmenu' && event.clientX ? event.clientX : anchor.right - popup.offsetWidth
        const y = event.type === 'contextmenu' && event.clientY ? event.clientY : anchor.bottom + 4
        popup.style.left = Math.max(8, Math.min(x, window.innerWidth - popup.offsetWidth - 8)) + 'px'
        popup.style.top = Math.max(8, Math.min(y, window.innerHeight - popup.offsetHeight - 8)) + 'px'
        popup.querySelector('[role=menuitem]')?.focus()
    }

    function choose(next) {
        menu.current.hidePopover()
        if (next === 'preview') onPreview(file)
        else setAction(next)
    }

    function menuKeys(event) {
        const items = [...menu.current.querySelectorAll('[role=menuitem]')]
        const index = items.indexOf(document.activeElement)
        const positions = { ArrowUp: (index - 1 + items.length) % items.length,
            ArrowDown: (index + 1) % items.length, Home: 0, End: items.length - 1 }
        if (!Object.hasOwn(positions, event.key)) return
        event.preventDefault()
        items[positions[event.key]]?.focus()
    }

    return <div className="record-event contact-file-row" onContextMenu={onManage ? openMenu : undefined}>
        <FileText aria-hidden="true"/>
        <div className="contact-file-info">
            <b>{file.name}</b>
            <p>{[file.service, file.addedAt ? new Date(file.addedAt).toLocaleDateString() : null,
                file.size ? fileSize(file.size) : null].filter(Boolean).join(' · ')}</p>
            {renderLinks?.(file)}
        </div>
        <span className="contact-file-status">{file.status}</span>
        {file.previewUrl ? <button type="button" aria-haspopup="dialog"
            aria-label={'Preview ' + file.name} onClick={() => onPreview(file)}>Preview</button>
            : file.downloadUrl && <a href={file.downloadUrl} aria-label={'Download ' + file.name}>Download</a>}
        {onManage && <>
            <button type="button" ref={options} aria-label={'More actions for ' + file.name} aria-haspopup="menu"
                aria-expanded={menuOpen} onClick={openMenu}><MoreHorizontal size={16} aria-hidden="true"/></button>
            <div ref={menu} className="saved-view-menu contact-file-menu" popover="auto" role="menu"
                aria-label={'Actions for ' + file.name} onKeyDown={menuKeys}
                onToggle={event => setMenuOpen(event.currentTarget.matches(':popover-open'))}>
                {file.previewUrl && <button type="button" role="menuitem" onClick={() => choose('preview')}><Eye size={15}/> Preview</button>}
                {file.downloadUrl && <a href={file.downloadUrl} role="menuitem"
                    onClick={() => menu.current.hidePopover()}><Download size={15}/> Download</a>}
                <button type="button" role="menuitem" onClick={() => choose('rename')}><Pencil size={15}/> Rename</button>
                <button type="button" role="menuitem" onClick={() => choose('status')}><Tag size={15}/> Change status</button>
                <button type="button" role="menuitem" className="danger" onClick={() => choose('delete')}><Trash2 size={15}/> Delete</button>
            </div>
        </>}
        {action && <ManageContactFileDialog file={file} action={action} statuses={statuses} onClose={() => setAction(null)}
            onSave={input => onManage(file.id, input)}/>}
    </div>
}

function ManageContactFileDialog({ file, action, statuses, onClose, onSave }) {
    const dialog = useRef(null)
    const [name, setName] = useState(file.name)
    const [status, setStatus] = useState(file.statusValue)
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState('')
    const titles = { rename: 'Rename file', status: 'Change file status', delete: 'Delete file?' }

    useEffect(() => {
        const element = dialog.current
        element.showModal()
        return () => { if (element.open) element.close() }
    }, [])

    async function submit(event) {
        event.preventDefault()
        if (busy) return
        setBusy(true)
        setError('')
        try {
            await onSave({ action, ...(action === 'rename' ? { name: name.trim() } : action === 'status' ? { status } : {}) })
            onClose()
        } catch (failure) {
            setError(failure.message)
            setBusy(false)
        }
    }

    const disabled = busy || (action === 'rename' && !name.trim()) || (action === 'status' && !Object.hasOwn(statuses, status))
    return <dialog ref={dialog} className="saved-view-dialog contact-file-action-dialog" aria-labelledby="file-action-title"
        onCancel={event => { event.preventDefault(); if (!busy) onClose() }}>
        <form onSubmit={submit}>
            <h2 id="file-action-title">{titles[action]}</h2>
            {action === 'rename' && <label>File name<input autoFocus required maxLength={255} value={name} disabled={busy}
                onChange={event => setName(event.target.value)}/></label>}
            {action === 'status' && <label>Status<select autoFocus value={status} disabled={busy}
                onChange={event => setStatus(event.target.value)}>
                {!Object.hasOwn(statuses, status) && <option value={status} disabled>{file.status}</option>}
                {Object.entries(statuses).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </select></label>}
            {action === 'delete' && <p><b>{file.name}</b> will be removed from this contact{file.checklistKeys?.length > 1 && " and all " + file.checklistKeys.length + " linked requirements"}. This action can’t be undone.</p>}
            {error && <p className="contact-upload-error" role="alert">{error}</p>}
            <div className="saved-view-dialog-actions">
                <button type="button" autoFocus={action === 'delete'} disabled={busy} onClick={onClose}>Cancel</button>
                <button type="submit" className={action === 'delete' ? 'danger' : 'primary'} disabled={disabled}>
                    {busy ? 'Saving…' : action === 'delete' ? 'Delete file' : action === 'rename' ? 'Save name' : 'Save status'}
                </button>
            </div>
        </form>
    </dialog>
}
