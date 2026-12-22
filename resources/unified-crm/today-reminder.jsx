import React, { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { ChevronRight, Clock, X } from 'lucide-react'
import { allContacts } from './contact-queues'

const timezone = () => Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
const dueTime = task => new Date(task.dueAt).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })

export function TodayReminder({ connection, db, navigate }) {
    const [tasks, setTasks] = useState([])
    const [failed, setFailed] = useState(false)
    const [busy, setBusy] = useState(null)
    const [message, setMessage] = useState('')
    const [open, setOpen] = useState(false)
    const dialog = useRef(null)
    const version = useRef(0)

    async function refresh() {
        const request = ++version.current
        try {
            const result = await connection.todayTasks(timezone())
            if (request !== version.current) return
            if (result.userId !== connection.emailAccount.userId) throw new Error('Session changed')
            setTasks(result.tasks)
            setFailed(false)
        } catch {
            if (request === version.current) {
                setTasks([])
                setFailed(true)
            }
        }
    }
    useEffect(() => {
        const check = () => { if (!document.hidden) refresh() }
        check()
        const timer = setInterval(check, 60000)
        window.addEventListener('focus', check)
        document.addEventListener('visibilitychange', check)
        return () => {
            version.current++
            clearInterval(timer)
            window.removeEventListener('focus', check)
            document.removeEventListener('visibilitychange', check)
        }
    }, [connection])
    useEffect(() => {
        if (open) dialog.current.showModal()
    }, [open])

    async function complete(task) {
        setBusy(task.id)
        setMessage('')
        try {
            await connection.completeTodayTask(task.id, timezone())
            version.current++
            setTasks(list => list.filter(row => row.id !== task.id))
            setMessage('Task completed.')
        } catch (error) {
            setMessage(error.httpStatus === 404 ? 'That task is no longer due or assigned to you.' : 'Could not save the change. Please try again.')
        } finally {
            setBusy(null)
            refresh()
        }
    }

    const next = tasks[0]
    return <>
        {failed ? <button className="today-retry" onClick={refresh}>Tasks unavailable · Retry</button> :
            next && <button className="today-reminder" aria-haspopup="dialog" title={next.title}
                onClick={() => { setOpen(true); setMessage(''); refresh() }}>
                <Clock/><span><small>Due today · {dueTime(next)}</small>{next.title}</span><ChevronRight/>
            </button>}
        {open && createPortal(<dialog ref={dialog} className="today-dialog" aria-labelledby="today-title" onClose={() => setOpen(false)}>
            <header><h2 id="today-title">Due today</h2>
                <button aria-label="Close tasks" onClick={() => dialog.current.close()}><X/></button>
            </header>
            <p>Assigned to you in Task Manager · {timezone().replaceAll('_', ' ')}</p>
            <div role="status">{message}</div>
            {failed ? <button onClick={refresh}>Tasks unavailable · Retry</button> :
                !next && <p>No open tasks due today.</p>}
            {tasks.map(task => <div key={task.id} className="today-task">
                <div><time dateTime={task.dueAt}>{dueTime(task)}</time>
                    <b>{task.title}</b>
                    {task.leadIds.map(id => {
                        const index = db.threads.findIndex(t => t.contactOnly && db.people[t.id]?.dbId === id)
                        return index < 0 ? null : <button key={id} className="today-contact" onClick={() => {
                            dialog.current.close()
                            navigate('intake', 4, index, 0, { viewId: allContacts.id, tab: 'Activity' })
                        }}>{db.threads[index].name}<ChevronRight/></button>
                    })}
                    {task.shared && <p>Completing this task marks it done for all assignees.</p>}
                </div>
                <button className="primary" disabled={busy !== null} onClick={() => complete(task)}>
                    {busy === task.id ? 'Saving…' : 'Mark complete'}
                </button>
            </div>)}
        </dialog>, document.body)}
    </>
}
