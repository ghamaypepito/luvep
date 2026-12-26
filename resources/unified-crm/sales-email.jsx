import React, { useEffect, useState } from 'react'
import { createRoot } from 'react-dom/client'
import { ContactActivity, EmailComposer } from './contact-activity'

async function request(url, body) {
    const headers = { Accept: 'application/json' }
    if (body) {
        headers['Content-Type'] = 'application/json'
        headers['X-CSRF-TOKEN'] = document.querySelector('meta[name="csrf-token"]').content
    }
    const response = await fetch(url, { method: body ? 'POST' : 'GET', headers, body: body && JSON.stringify(body) })
    const data = await response.json().catch(() => ({}))
    if (!response.ok) throw new Error(data.message || 'Could not load CRM email. Try again.')
    return data
}

function SalesEmail({ contact, account, historyUrl, leadUrl }) {
    const [history, setHistory] = useState({ emails: [] })
    const [loading, setLoading] = useState(true)
    const [revision, refresh] = useState(0)
    const [notice, setNotice] = useState('')
    const [composer, setComposer] = useState(null)

    useEffect(() => {
        let current = true
        setLoading(true)
        request(historyUrl).then(data => {
            if (current) setHistory(data)
        }).catch(error => {
            if (current) setHistory(previous => ({ emails: previous.emails, notice: error.message }))
        }).finally(() => {
            if (current) setLoading(false)
        })
        return () => { current = false }
    }, [historyUrl, revision])

    function open(mode, original) {
        const prefix = mode === 'forward' ? 'Fwd: ' : 'Re: '
        const subject = original ? (original.subject.startsWith(prefix) ? original.subject : prefix + original.subject) : ''
        setComposer({ mode, original, subject, to: mode === 'forward' ? '' : contact.details.email })
    }

    async function send(email) {
        try {
            const sent = await request(historyUrl, email)
            setHistory(previous => ({ ...previous, emails: [sent, ...previous.emails.filter(item => item.id !== sent.id)] }))
            setComposer(null)
            setNotice('Email sent.')
        } catch (error) {
            return error.message
        }
    }

    return <main className="sales-crm-email">
        <div className="sales-crm-email-actions"><a href={leadUrl}>← Back to lead</a><a href="/portal/staff-email">Email settings</a></div>
        <header>
            <div><p>Sales · CRM email</p><h1>{contact.name}</h1><p>{contact.details.email}</p></div>
            <button type="button" className="primary" disabled={loading || !(history.canSend || history.canSendGmail)} onClick={() => open('new')}>Compose email</button>
        </header>
        <section className="sales-crm-email-activity" aria-labelledby="sales-activity-title">
            <div className="sales-crm-email-actions">
                <h2 id="sales-activity-title">Activity</h2>
                <button type="button" disabled={loading} onClick={() => refresh(value => value + 1)}>Refresh emails</button>
            </div>
            {(loading || history.notice || notice) && <p role="status">{loading ? 'Loading email history…' : history.notice || notice}</p>}
            <ContactActivity person={{ ...contact, notes: [] }} threads={[]} channels={[]} providerEmails={history.emails}
                emailHistoryReady={!loading} canForward={false} onEmail={open} />
        </section>
        {composer && <EmailComposer account={account} initial={composer} person={contact} connected
            canSend={history.canSend} canSendGmail={history.canSendGmail} canCopy={false} onSend={send} onClose={() => setComposer(null)} />}
    </main>
}

const root = document.getElementById('sales-email')
createRoot(root).render(<SalesEmail contact={JSON.parse(root.dataset.contact)} account={JSON.parse(root.dataset.account)}
    historyUrl={root.dataset.historyUrl} leadUrl={root.dataset.leadUrl} />)
