import React, { useEffect, useRef, useState } from 'react'
import { ChevronLeft, ChevronRight, Download, FileText, X } from 'lucide-react'

export function FilePreviewDialog({ files, index, onNavigate, onClose, onRename }) {
    const dialog = useRef(null)
    const titleButton = useRef(null)
    const [draft, setDraft] = useState(null)
    const [saving, setSaving] = useState(false)
    const [renameError, setRenameError] = useState('')
    const file = files[index]
    const editing = draft !== null
    const [pdfCopy, setPdfCopy] = useState(null)
    const downloadUrl = file.downloadUrl || (pdfCopy?.source === file.previewUrl ? pdfCopy?.url : null)
    const isPdf = file.mime === 'application/pdf'

    function stopEditing() {
        setDraft(null)
        setRenameError('')
        requestAnimationFrame(() => titleButton.current?.focus())
    }

    async function rename(event) {
        event.preventDefault()
        const name = draft.trim()
        if (!name || saving) return
        if (name === file.name) {
            stopEditing()
            return
        }
        setSaving(true)
        setRenameError('')
        try {
            await onRename(file.id, name)
            stopEditing()
        } catch (error) {
            setRenameError(error.message || 'The file could not be renamed.')
        } finally {
            setSaving(false)
        }
    }

    useEffect(() => {
        const element = dialog.current
        element.showModal()
        return () => { if (element.open) element.close() }
    }, [])

    function close() {
        dialog.current.close()
        onClose()
    }

    return <dialog className="contact-file-preview" ref={dialog} aria-labelledby="contact-file-preview-title"
        onCancel={event => {
            event.preventDefault()
            if (saving) return
            if (editing) stopEditing()
            else close()
        }}>
        <header className="contact-file-preview-heading">
            <FileText size={18} aria-hidden="true"/>
            {editing ? <form className="contact-preview-rename" onSubmit={rename}>
                <h2 className="sr-only" id="contact-file-preview-title">Rename {file.name}</h2>
                <input aria-label="File name" autoFocus onFocus={event => event.target.select()}
                    value={draft} maxLength={255} required disabled={saving}
                    onChange={event => setDraft(event.target.value)}/>
                <button type="submit" disabled={saving || !draft.trim()}>{saving ? 'Saving…' : 'Save name'}</button>
                <button type="button" disabled={saving} onClick={stopEditing}>Cancel</button>
                {renameError && <p role="alert">{renameError}</p>}
            </form> : <h2 id="contact-file-preview-title">
                {onRename && file.manageable ? <button type="button" ref={titleButton} className="contact-preview-filename"
                    title="Double-click to rename"
                    onDoubleClick={() => setDraft(file.name)}
                    onClick={event => { if (event.detail === 0) setDraft(file.name) }}>{file.name}</button> : file.name}
            </h2>}
            <div className="contact-file-preview-actions">
                {downloadUrl && <a href={downloadUrl} download={file.downloadUrl ? undefined : file.name}
                    aria-label={(isPdf ? 'Download PDF' : 'Download') + ' · ' + file.name}>
                    <Download size={16} aria-hidden="true"/><span>{isPdf ? 'Download PDF' : 'Download'}</span>
                </a>}
                <button type="button" autoFocus disabled={saving} aria-label="Close file preview" onClick={close}><X size={18} aria-hidden="true"/></button>
            </div>
        </header>
        {files.length > 1 && <nav className="contact-preview-files" aria-label="Files">
            <button type="button" disabled={editing || index === 0} onClick={() => onNavigate(index - 1)}>
                <ChevronLeft size={16} aria-hidden="true"/> Previous<span className="sr-only"> file</span>
            </button>
            <span aria-live="polite">File {index + 1} of {files.length}</span>
            <button type="button" disabled={editing || index === files.length - 1} onClick={() => onNavigate(index + 1)}>
                Next<span className="sr-only"> file</span> <ChevronRight size={16} aria-hidden="true"/>
            </button>
        </nav>}
        <FilePreviewContent key={file.id ?? file.name} file={file} setPdfCopy={setPdfCopy}/>
    </dialog>
}

function FilePreviewContent({ file, setPdfCopy }) {
    const canvas = useRef(null)
    const scroller = useRef(null)
    const [pdf, setPdf] = useState(null)
    const [page, setPage] = useState(1)
    const [loading, setLoading] = useState(true)
    const [error, setError] = useState('')
    const imagePreview = file.mime?.startsWith('image/')

    useEffect(() => {
        if (imagePreview || !file.previewUrl) return
        let active = true
        let task
        async function load() {
            const url = new URL('/unified-crm/pdf.min.js', window.location.origin).href
            const { getDocument, GlobalWorkerOptions } = await import(url)
            if (!active) return
            GlobalWorkerOptions.workerSrc = new URL('./pdf.worker.min.js', url).href
            task = getDocument({ url: file.previewUrl, isEvalSupported: false })
            const document = await task.promise
            if (active) setPdf(document)
        }
        load().catch(() => {
            if (active) {
                setLoading(false)
                setError('This PDF couldn’t be opened. You can download the file instead.')
            }
        })
        return () => { active = false; task?.destroy().catch(() => {}) }
    }, [file.previewUrl, imagePreview])

    // Preview-only records have no download endpoint. Save the exact bytes PDF.js opened.
    useEffect(() => {
        if (!pdf || file.downloadUrl) return
        let active = true
        let url
        pdf.getData().then(bytes => {
            if (!active) return
            url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }))
            setPdfCopy({ source: file.previewUrl, url })
        }).catch(() => {
            if (active) setError('Couldn’t prepare the PDF download. Reopen the preview to retry.')
        })
        return () => {
            active = false
            if (url) URL.revokeObjectURL(url)
            setPdfCopy(null)
        }
    }, [pdf, file.downloadUrl, file.previewUrl, setPdfCopy])

    useEffect(() => {
        if (!pdf) return
        let active = true
        let render
        setLoading(true)
        setError('')
        scroller.current.scrollTop = 0

        async function draw() {
            const pdfPage = await pdf.getPage(page)
            if (!active) return
            const viewport = pdfPage.getViewport({ scale: 1.6 })
            const element = canvas.current
            element.width = Math.ceil(viewport.width)
            element.height = Math.ceil(viewport.height)
            render = pdfPage.render({ canvas: element, viewport })
            await render.promise
            if (active) setLoading(false)
        }
        draw().catch(() => {
            if (active) {
                setLoading(false)
                setError('This page couldn’t be displayed. You can download the PDF instead.')
            }
        })

        return () => { active = false; render?.cancel() }
    }, [pdf, page])

    return <>
        {pdf && pdf.numPages > 1 && <nav className="contact-pdf-pages" aria-label="PDF pages">
            <button type="button" aria-label="Previous PDF page" disabled={page === 1} onClick={() => setPage(page - 1)}>
                <ChevronLeft size={16} aria-hidden="true"/>
            </button>
            <span aria-live="polite">Page {page} of {pdf.numPages}</span>
            <button type="button" aria-label="Next PDF page" disabled={page === pdf.numPages} onClick={() => setPage(page + 1)}>
                <ChevronRight size={16} aria-hidden="true"/>
            </button>
        </nav>}
        {!file.previewUrl ? <div className="contact-pdf-body">
            <p>Download this file to open it.</p>
        </div> : imagePreview ? <div className="contact-pdf-body">
            <img src={file.previewUrl} alt={file.name} onError={() => setError('This image couldn’t be displayed. You can download the file instead.')} hidden={Boolean(error)}/>
            {error && <p role="alert">{error}</p>}
        </div> : <div className="contact-pdf-body" ref={scroller} tabIndex={0} role="region" aria-label="PDF document">
            {loading && <p role="status">Loading PDF…</p>}
            {error && <p role="alert">{error}</p>}
            <canvas ref={canvas} hidden={loading || Boolean(error)} role="img" aria-label={file.name + ', page ' + page}/>
        </div>}
    </>
}
