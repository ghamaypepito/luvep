import React, { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { CheckCircle2, FileText, Upload, X } from 'lucide-react'
import { createContactUploadQueue } from './contact-upload-queue'

const extensions = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx']
const accept = extensions.map(extension => '.' + extension).join(',')

export function fileSize(bytes) {
    const megabyte = 1024 * 1024
    const divisor = bytes >= megabyte ? megabyte : 1024
    return new Intl.NumberFormat(undefined, { maximumFractionDigits: 1 }).format(bytes / divisor)
        + (bytes >= megabyte ? ' MB' : ' KB')
}

export function ContactFileUpload({ limits, upload, onUploaded, children }) {
    const picker = useRef(null)
    const dragDepth = useRef(0)
    const [dragging, setDragging] = useState(false)
    const [batch, setBatch] = useState(null)
    const [transfer, setTransfer] = useState([])
    const [queue] = useState(() => createContactUploadQueue({ upload, onUploaded, onChange: setTransfer }))
    const uploading = transfer.some(entry => ['waiting', 'uploading', 'saving'].includes(entry.status))

    function stage(files) {
        if (!files.length || uploading) return
        setBatch({ files })
    }

    function startUpload(files) {
        setBatch(null)
        queue.start(files)
    }

    function hasFiles(event) {
        return Array.from(event.dataTransfer.types).includes('Files')
    }

    return <div className="contact-file-drop" data-dragging={dragging}
        onDragEnter={event => {
            if (!hasFiles(event)) return
            event.preventDefault()
            dragDepth.current++
            if (!uploading) setDragging(true)
        }}
        onDragOver={event => {
            if (!hasFiles(event)) return
            event.preventDefault()
            event.dataTransfer.dropEffect = uploading ? 'none' : 'copy'
        }}
        onDragLeave={() => {
            dragDepth.current = Math.max(0, dragDepth.current - 1)
            if (!dragDepth.current) setDragging(false)
        }}
        onDrop={event => {
            if (!hasFiles(event)) return
            event.preventDefault()
            dragDepth.current = 0
            setDragging(false)
            stage(Array.from(event.dataTransfer.files))
        }}>
        <div className="contact-file-upload-bar">
            <p>Drag files here or choose files to upload.</p>
            <button type="button" aria-haspopup="dialog" disabled={uploading} onClick={() => picker.current.click()}><Upload size={15}/> Choose files</button>
            <input ref={picker} type="file" accept={accept} multiple hidden onChange={event => {
                stage(Array.from(event.target.files))
                event.target.value = ''
            }}/>
        </div>
        {children}
        {dragging && <div className="contact-file-drop-indicator" role="status">
            <span className="contact-file-drop-icon"><Upload size={19} aria-hidden="true"/></span>
            <b>Drop files here</b>
            <span>Review and confirm before uploading.</span>
        </div>}
        {batch && createPortal(<ConfirmUpload batch={batch} limits={limits} onClose={() => setBatch(null)} onConfirm={startUpload}/>, document.body)}
        {transfer.length > 0 && <UploadProgress entries={transfer} uploading={uploading}
            onDismiss={queue.dismiss} onRetry={queue.retry} onCancelFile={queue.cancel}/>}
    </div>
}

function ConfirmUpload({ batch, limits, onClose, onConfirm }) {
    const dialog = useRef(null)
    const [files, setFiles] = useState(batch.files)
    const total = files.reduce((size, file) => size + file.size, 0)
    const issueFor = file => {
        if (!extensions.includes(file.name.split('.').at(-1).toLowerCase())) return 'Unsupported file type'
        if (!file.size) return 'Empty file'
        if (file.size > limits.fileBytes) return 'Exceeds ' + fileSize(limits.fileBytes)
        return ''
    }
    const batchIssue = files.length > limits.count ? 'Choose up to ' + limits.count + ' files.'
        : total > limits.batchBytes ? 'The selected files exceed the total upload limit.' : ''

    useEffect(() => {
        const element = dialog.current
        element.showModal()
        return () => { if (element.open) element.close() }
    }, [])

    function confirm(event) {
        event.preventDefault()
        if (files.length && !batchIssue && !files.some(issueFor)) onConfirm(files)
    }

    return <dialog className="saved-view-dialog contact-upload-dialog" ref={dialog} aria-labelledby="contact-upload-title"
        onCancel={event => { event.preventDefault(); onClose() }}>
        <form onSubmit={confirm}>
            <div>
                <h2 id="contact-upload-title">Confirm to upload</h2>
                <p>{files.length} {files.length === 1 ? 'file' : 'files'} · {fileSize(total)}</p>
            </div>
            <ul className="contact-upload-queue">
                {files.map((file, index) => <li key={index}>
                    <FileText size={16} aria-hidden="true"/>
                    <div><b>{file.name}</b><p>{fileSize(file.size)}{issueFor(file) && <span> · {issueFor(file)}</span>}</p></div>
                    <button type="button" aria-label={'Remove ' + file.name} onClick={() => {
                        setFiles(files.filter((_, position) => index !== position))
                    }}><X size={15} aria-hidden="true"/></button>
                </li>)}
            </ul>
            {batchIssue && <p className="contact-upload-error" role="alert">{batchIssue}</p>}
            <div className="saved-view-dialog-actions">
                <button type="button" autoFocus onClick={onClose}>Cancel</button>
                <button type="submit" className="primary" disabled={!files.length || Boolean(batchIssue) || files.some(issueFor)}>
                    Confirm upload
                </button>
            </div>
        </form>
    </dialog>
}

function UploadProgress({ entries, uploading, onDismiss, onRetry, onCancelFile }) {
    const done = entries.filter(entry => entry.status === 'complete').length
    const failed = entries.filter(entry => entry.status === 'failed').length
    const included = entries.filter(entry => entry.status !== 'canceled')
    const canceled = entries.length - included.length
    const totalBytes = included.reduce((sum, entry) => sum + entry.file.size, 0)
    const percent = totalBytes ? Math.floor(included.reduce((sum, entry) => sum + entry.file.size * entry.percent, 0) / totalBytes) : 0
    const summary = uploading ? 'Uploading files' : failed ? 'Upload finished with errors'
        : included.length ? 'Upload complete' : 'Upload canceled'
    const fileStates = {
        waiting: 'Waiting',
        uploading: 'Uploading',
        saving: 'Saving',
        complete: 'Done',
        failed: 'Failed',
        canceled: 'Canceled',
    }

    return createPortal(<div className="contact-upload-progress" aria-label="File upload" role="region">
        <div className="contact-upload-progress-heading">
            {done > 0 && done === included.length ? <CheckCircle2 size={17} aria-hidden="true"/> : <Upload size={17} aria-hidden="true"/>}
            <b>{summary}</b>
            {!uploading && <button type="button" aria-label="Dismiss upload status" onClick={onDismiss}><X size={16}/></button>}
        </div>
        <p className="contact-upload-summary" role="status">{done} of {entries.length} saved{failed > 0 ? ' · ' + failed + ' failed' : ''}{canceled > 0 ? ' · ' + canceled + ' canceled' : ''}</p>
        {included.length > 0 && <div className="contact-upload-meter">
            <progress value={percent} max={100} aria-label="Batch upload progress"/>
            <span aria-hidden="true">{percent}%</span>
        </div>}
        <ul className="contact-upload-files" aria-label="Individual file progress">
            {entries.map(({ id, file, status, percent: filePercent, error }) => <li key={id}>
                <div className="contact-upload-file-heading">
                    <FileText size={14} aria-hidden="true"/>
                    <b title={file.name}>{file.name}</b>
                    <span data-status={status}>{fileStates[status]}{status === 'uploading' ? ' · ' + filePercent + '%' : ''}</span>
                    {['waiting', 'uploading'].includes(status) &&
                        <button type="button" aria-label={'Cancel upload of ' + file.name} title="Cancel upload"
                            onClick={() => onCancelFile(id)}><X size={14} aria-hidden="true"/></button>}
                </div>
                {['uploading', 'saving'].includes(status) &&
                    <progress value={filePercent} max={100} aria-label={'Upload progress for ' + file.name}/>}
                {error && <p className="contact-upload-error">{error}</p>}
            </li>)}
        </ul>
        {!uploading && failed > 0 && <button type="button" className="contact-upload-retry" onClick={onRetry}>Retry failed files</button>}
    </div>, document.body)
}
