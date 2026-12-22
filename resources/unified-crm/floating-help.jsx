import React, { useCallback, useEffect, useId, useRef, useState } from 'react'
import { CircleHelp } from 'lucide-react'

export function FloatingHelp({ label, children }) {
    const [open, setOpen] = useState(false)
    const helpId = useId()
    const trigger = useRef(null)
    const tooltip = useRef(null)
    const closeTimer = useRef(null)
    const position = useCallback(() => {
        const anchor = trigger.current.getBoundingClientRect()
        const panel = tooltip.current
        const left = Math.max(8, Math.min(anchor.left, window.innerWidth - panel.offsetWidth - 8))
        const below = anchor.bottom + 5
        const top = below + panel.offsetHeight <= window.innerHeight - 8 ? below : anchor.top - panel.offsetHeight - 5
        panel.style.left = left + 'px'
        panel.style.top = Math.max(8, top) + 'px'
    }, [])

    useEffect(() => {
        if (!open) return
        position()
        window.addEventListener('resize', position)
        window.addEventListener('scroll', position, true)
        return () => {
            window.removeEventListener('resize', position)
            window.removeEventListener('scroll', position, true)
        }
    }, [open, position, children])

    useEffect(() => () => window.clearTimeout(closeTimer.current), [])

    function show() {
        window.clearTimeout(closeTimer.current)
        if (!tooltip.current.matches(':popover-open')) tooltip.current.showPopover({ source: trigger.current })
        position()
    }

    function scheduleClose() {
        window.clearTimeout(closeTimer.current)
        closeTimer.current = window.setTimeout(() => {
            if (trigger.current.matches(':hover, :focus-visible') || tooltip.current.matches(':hover')) return
            if (tooltip.current.matches(':popover-open')) tooltip.current.hidePopover()
        }, 120)
    }

    return <>
            <button ref={trigger} className="pathway-stage-help" type="button" aria-label={label}
                aria-expanded={open} aria-controls={helpId} aria-describedby={open ? helpId : undefined}
                onPointerEnter={event => { if (event.pointerType !== 'touch') show() }}
                onPointerLeave={scheduleClose}
                onFocus={event => { if (event.currentTarget.matches(':focus-visible')) show() }}
                onBlur={scheduleClose} onClick={show}>
                <CircleHelp size={15} aria-hidden="true"/>
            </button>
        <div ref={tooltip} className="pathway-stage-explanation" id={helpId} popover="auto" role="tooltip"
            onToggle={event => setOpen(event.currentTarget.matches(':popover-open'))}
            onPointerEnter={() => window.clearTimeout(closeTimer.current)} onPointerLeave={scheduleClose}>
            {children}
        </div>
    </>
}
