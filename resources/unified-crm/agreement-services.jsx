import React from 'react'

export function ServiceLabels({ values, icon }) {
    return <span className="agreement-tags">{values.map(name =>
        <span key={name}>{icon(name, 14)}{name}</span>)}</span>
}

export function ServiceChoices({ options, values, icon, change, disabled }) {
    function toggle(name) {
        if (name === 'Shared') return change(['Shared'])
        const next = values.includes(name) ? values.filter(item => item !== name)
            : [...values.filter(item => item !== 'Shared'), name]
        change(next.length ? next : ['Shared'])
    }
    return <div className="agreement-choices" role="group" aria-label="Related services">
        <b>Related services</b>
        <div>{options.map(name => <button type="button" key={name} aria-pressed={values.includes(name)}
            onClick={() => toggle(name)} disabled={disabled}>{icon(name, 15)}{name}</button>)}</div>
        <small>{options.length === 1 ? 'Link a service to this contact to make it available here.'
            : 'Select all that apply, or choose Shared to keep it at contact level.'}</small>
    </div>
}
