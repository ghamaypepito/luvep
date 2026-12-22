import React, { useEffect, useRef, useState } from 'react'
import { Pencil, X } from 'lucide-react'

export function BulkContactEdit({ count, fields, onApply, onClose }) {
    const dialog = useRef(null)
    const [key, chooseField] = useState('')
    const [operation, setOperation] = useState('set')
    const [value, setValue] = useState('')
    const [choices, setChoices] = useState([])
    const [error, setError] = useState('')
    const field = fields.find(field => field.key === key)
    const ready = field && (operation === 'clear' ||
        (field.type === 'multi-select' ? choices.length > 0 : value.trim() !== ''))

    useEffect(() => {
        dialog.current.showModal()
    }, [])

    function changeField(event) {
        chooseField(event.target.value)
        setOperation('set')
        setValue('')
        setChoices([])
        setError('')
    }

    return <dialog className="email-composer bulk-contact-dialog" ref={dialog} aria-labelledby="bulk-edit-title"
        onCancel={event => { event.preventDefault(); onClose() }}>
        <div className="email-composer-header">
            <Pencil size={16}/><h2 id="bulk-edit-title">Bulk edit {count} {count === 1 ? 'contact' : 'contacts'}</h2>
            <button type="button" aria-label="Close bulk edit" onClick={onClose}><X size={17}/></button>
        </div>
        <form className="email-composer-form bulk-contact-form" onSubmit={event => {
            event.preventDefault()
            if (!ready) return
            const failure = onApply(key, operation, field.type === 'multi-select' ? choices : value)
            if (failure) setError(failure)
        }}>
            <label>Field to update<select aria-label="Field to update" required autoFocus value={key} onChange={changeField}>
                <option value="">Choose a field</option>
                {fields.map(item => <option key={item.key} value={item.key}>{item.label}</option>)}
            </select></label>
            {field?.custom && <label>Change<select aria-label="Change" value={operation} onChange={event => {
                setOperation(event.target.value)
                setError('')
            }}>
                <option value="set">{field.type === 'multi-select' ? 'Replace selections' : 'Set value'}</option>
                {field.type === 'multi-select' && <>
                    <option value="add">Add selections</option><option value="remove">Remove selections</option>
                </>}
                <option value="clear">Clear values</option>
            </select></label>}
            {field && operation !== 'clear' && (field.type === 'multi-select'
                ? <fieldset><legend>New selections</legend>
                    {field.choices.map(choice => <label key={choice}>
                        <input type="checkbox" checked={choices.includes(choice)} onChange={event => {
                            setChoices(event.target.checked ? [...choices, choice] : choices.filter(item => item !== choice))
                            setError('')
                        }}/>{choice}
                    </label>)}
                </fieldset>
                : field.choices ? <label>New value<select aria-label="New value" required value={value} onChange={event => { setValue(event.target.value); setError('') }}>
                    <option value="">Choose a value</option>
                    {field.choices.map(choice => <option key={choice} value={choice}>{choice}</option>)}
                </select></label>
                : <label>New value<input aria-label="New value" required type={field.type || 'text'} maxLength={field.type === 'text' ? 240 : undefined}
                    step={field.type === 'number' ? 'any' : undefined} value={value}
                    onChange={event => { setValue(event.target.value); setError('') }}/></label>)}
            {field && <p>{operation === 'clear'
                ? 'Clear ' + field.label + ' for the selected contacts.'
                : 'Update ' + field.label + ' for the selected contacts.'}</p>}
            {error && <p role="alert" className="engagement-error">{error}</p>}
            <div className="email-composer-footer">
                <button className="primary" disabled={!ready}>Apply to {count}</button>
                <button type="button" onClick={onClose}>Cancel</button>
            </div>
        </form>
    </dialog>
}
