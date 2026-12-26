import React, { useEffect, useRef, useState } from 'react'
import { Pencil, Plus, X } from 'lucide-react'

export function ProgramNoteCells({programs, onOpen}) {
    return <div className="program-stack program-note-cells">
        {programs.map(program => <span key={program.id}>
            <button type="button" aria-haspopup="dialog" onClick={() => onOpen(program)}
                aria-label={(program.programNotes ? 'Manage notes for ' : 'Add note for ') + program.proposedPrograms}
                title={program.programNotes || 'Add note'}>
                <span>{program.programNotes || 'Add note'}</span>
                {program.programNotes ? <Pencil size={14}/> : <Plus size={14}/>}
            </button>
        </span>)}
    </div>
}

export function ActivityProgramNote({person, target, connection, onSaved, onClose}) {
    const [result, setResult] = useState(null)
    const [error, setError] = useState('')
    useEffect(() => {
        let active = true
        connection.summaries([person.dbId], ['programs']).then(rows => {
            if (!active) return
            const program = rows[person.dbId]?.programs.find(item => item.id === target.programId)
            const note = program?.notes.find(item => item.id === target.noteId)
            if (note) setResult({program, note})
            else setError('This note or program is no longer on the proposal.')
        }).catch(() => { if (active) setError('Could not load the current note. Please try again.') })
        return () => { active = false }
    }, [person.dbId, target, connection])
    if (!result) return <p role={error ? 'alert' : 'status'}>{error || 'Loading program note…'} <button onClick={onClose}>{error ? 'Dismiss' : 'Cancel'}</button></p>
    return <ProgramNoteDialog person={person} program={result.program} selectedNote={result.note}
        onClose={onClose} onSave={async data => {
            await connection.saveProgramNote(person.dbId, target.programId, data)
            onSaved(result.program.proposedPrograms)
        }}/>
}

export function ProgramNoteDialog({person, program, selectedNote, onSave, onClose}) {
    const dialog = useRef(null)
    const input = useRef(null)
    const [editing, setEditing] = useState(selectedNote ?? null)
    const [body, setBody] = useState(selectedNote?.body ?? '')
    const [busy, setBusy] = useState(false)
    const [error, setError] = useState('')
    const limit = editing?.id === 'verification' ? 1000 : 2000
    useEffect(() => {
        const node = dialog.current
        node.showModal()
        input.current?.focus()
        return () => node.close()
    }, [])
    function edit(note) {
        setEditing(note)
        setBody(note?.body ?? '')
        setError('')
        input.current?.focus()
    }
    async function submit(event) {
        event.preventDefault()
        if (!body.trim() || busy) return
        setBusy(true)
        setError('')
        try {
            await onSave({body: body.trim(), ...(editing && {id: editing.id, original: editing.body.trim()})})
        } catch (err) {
            setError(err.message)
            setBusy(false)
        }
    }
    return <dialog ref={dialog} className="program-note-dialog" aria-labelledby="program-note-heading"
        onCancel={event => {event.preventDefault(); if (!busy) onClose()}}>
        <header><strong id="program-note-heading">Program notes</strong>
            <button type="button" aria-label="Close notes" disabled={busy} onClick={onClose}><X size={17}/></button>
        </header>
        <section>
            <strong>{program.proposedPrograms}</strong>
            <small>{person.name} · Internal only</small>
            {(selectedNote ? [selectedNote] : program.notes).map((note, index) => <article key={note.id ?? index}>
                <header><b>{note.author}{note.tag === 'change_requested' && ' · Change requested'}</b>
                    {!selectedNote && note.editable && <button type="button" disabled={busy || Boolean(body.trim() && editing !== note)}
                        onClick={() => edit(note)}>Edit</button>}
                </header>
                <p>{note.body}</p>
                {note.replies?.map((reply, i) => <blockquote key={i}>{reply}</blockquote>)}
            </article>)}
        </section>
        {selectedNote && !selectedNote.editable ? <section>This verification note is locked after review.</section> :
        <form onSubmit={submit}>
            <label>{editing ? 'Edit note' : 'Add note'}
                <textarea ref={input} required rows={4} value={body} maxLength={limit} disabled={busy}
                    placeholder="Write an internal note…" onChange={event => setBody(event.target.value)}/>
            </label>
            {error && <p role="alert">{error}</p>}
            <footer><small>{body.length}/{limit}</small>
                <button type="button" disabled={busy} onClick={() => editing && !selectedNote ? edit(null) : onClose()}>Cancel</button>
                <button className="primary" disabled={busy || !body.trim() || body.trim() === editing?.body.trim()}>
                    {busy ? 'Saving…' : editing ? 'Save changes' : 'Save note'}
                </button>
            </footer>
        </form>}
    </dialog>
}
