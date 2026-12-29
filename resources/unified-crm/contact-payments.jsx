import React, { useState } from 'react'
import { Eye, RefreshCw } from 'lucide-react'
import { ServiceFilter, serviceIconFor } from './contact-documents'
import { ServiceLabels } from './agreement-services'

const statuses = { paid: 'Paid', open: 'Awaiting payment', partial: 'Partially paid', overdue: 'Overdue', draft: 'Draft', void: 'Void', review: 'Needs reconciliation' }
const date = value => value ? new Date(value + 'T00:00:00').toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '—'
const money = (currency, cents) => cents == null ? '—' : (currency || 'Unknown currency') + ' ' + (cents / 100).toLocaleString('en-NZ', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

function totals(rows) {
    const groups = new Map()
    for (const row of rows) {
        if (row.outstanding == null) continue
        const group = groups.get(row.currency) || { currency: row.currency, amount: 0, paid: 0, outstanding: 0 }
        group.amount += row.amount
        group.paid = row.paid == null || group.paid == null ? null : group.paid + row.paid
        group.outstanding += row.outstanding
        groups.set(row.currency, group)
    }
    return [...groups.values()]
}

export function outstandingLabel(rows) {
    if (rows.some(row => row.status === 'review')) return 'Needs review'
    const groups = totals(rows)
    return groups.filter(row => row.outstanding > 0).map(row => money(row.currency, row.outstanding)).join(' · ')
        || (groups.length ? 'Settled' : '—')
}

export function previewInvoice(row, onPreview) {
    const pdf = { id: row.previewUrl, name: row.number + (row.original || row.mock ? '' : ' — Summary') + '.pdf',
        previewUrl: row.previewUrl, mime: 'application/pdf' }
    onPreview(pdf, [pdf])
}

export function ContactPayments({ data, services, icons, colors, onPreview, refresh, onRecord }) {
    const [selected, setSelected] = useState(null)
    const [scope, setScope] = useState('')
    const [history, setHistory] = useState(false)
    const icon = serviceIconFor(services, icons, colors)
    const matches = key => row => !key || row.services.includes(key)
    const invoices = data.invoices.filter(matches(scope))
    const payments = data.history.filter(matches(scope))
    const source = history ? data.history : data.invoices
    const amounts = totals(invoices)
    const byId = new Map(data.invoices.map(row => [row.id, row]))
    const previewButton = row => <button className="assessment-action" type="button" aria-haspopup="dialog"
        aria-label={'Preview ' + row.number} onClick={() => previewInvoice(row, onPreview)}><Eye size={15}/>{row.original || row.mock ? 'Preview PDF' : 'View summary'}</button>
    return <section className="record-block payment-panel">
        <div className="record-heading"><h2>Payments</h2>
            <button type="button" onClick={refresh} aria-label="Refresh payments" title="Refresh payments"><RefreshCw size={15}/></button>
        </div>
        {data.invoices.some(row => row.mock) && <p className="payment-notice">Includes local mock data. No payment is required for sample invoices.</p>}
        <div className="crm-docs">
            <div className="docs-controls">
                <button aria-pressed={!history} onClick={() => setHistory(false)}>Invoices ({invoices.length})</button>
                <button aria-pressed={history} onClick={() => setHistory(true)}>Payment history ({payments.length})</button>
                <ServiceFilter label={history ? 'Filter payments by service' : 'Filter invoices by service'} value={scope} onChange={setScope}
                    options={['', 'Education', 'Immigration', 'English', 'Accommodation', 'Shared'].map(key => ({
                        key, label: key || 'All services', icon: icon(key, 16), count: source.filter(matches(key)).length,
                    }))}/>
            </div>
        </div>
        {!history && amounts.length > 0 && <div className="payment-totals">
            {Object.entries({amount:'Invoiced', paid:'Paid', outstanding:'Outstanding'}).map(([key, title]) =>
                <div key={key}><span>{title}</span>{amounts.map(row => <b key={row.currency}>{money(row.currency, row[key])}</b>)}</div>)}
        </div>}
        {!history && invoices.some(row => row.outstanding == null) && <p>Totals exclude drafts, void invoices and records awaiting reconciliation.</p>}
        {!history && !invoices.length && <p>{scope ? 'No invoices for this service.' : 'No invoices linked to this contact.'}</p>}
        {!history && invoices.map(row => <article className="payment-row" key={row.id}>
            <div><strong>{row.name}</strong><small>{row.number} · Issued {date(row.issued)}</small>
                <ServiceLabels values={row.services} icon={icon}/></div>
            <div className="payment-side"><span className="payment-status" data-state={row.status}>{statuses[row.status]}</span>
                <b>{money(row.currency, row.amount)}</b></div>
            <div>{row.status === 'partial' && <progress aria-label="Invoice paid" value={row.paid} max={row.amount}/>}
                <small>{row.paid > 0 && money(row.currency, row.paid) + ' paid · '}
                    {row.outstanding > 0 && money(row.currency, row.outstanding) + ' remaining · '}
                    {row.status === 'paid' ? 'Settled' : row.due ? 'Due ' + date(row.due) : 'No due date'}</small></div>
            <div className="receipt-actions">{previewButton(row)}
                {row.outstanding > 0 && row.id.startsWith('finance-') && <button type="button" className="assessment-action"
                    aria-haspopup="dialog" onClick={() => setSelected(row)}>Record payment</button>}
            </div>
        </article>)}
        {history && !payments.length && <p>No payments recorded{scope ? ' for this service' : ''}.</p>}
        {history && payments.map(payment => {
            const row = byId.get(payment.invoice)
            return <article className="payment-row" key={payment.id}>
                <div><strong>{row?.name || (payment.method === 'Booking' ? 'Consultation booking' : 'Case payment')}</strong>
                    <small>{date(payment.date)} · {(payment.method || 'Payment').replaceAll('_',' ')}{payment.reference && ' · ' + payment.reference}</small>
                    <ServiceLabels values={payment.services} icon={icon}/></div>
                <div className="payment-side"><b>{money(payment.currency, payment.amount)}</b>
                    {row && previewButton(row)}</div>
            </article>
        })}
        {selected && <PaymentDialog row={selected} today={data.today} close={() => setSelected(null)} onRecord={onRecord}/>}
    </section>
}

function PaymentDialog({ row, today, close, onRecord }) {
    const dialog = React.useRef(null)
    const [amount, setAmount] = useState('')
    const [error, setError] = useState('')
    const [saving, setSaving] = useState(false)
    const remaining = row.outstanding - Math.round(Number(amount) * 100)
    React.useEffect(() => {
        const node = dialog.current
        node.showModal()
        node.querySelector('input').focus()
        return () => node.close()
    }, [])
    async function submit(event) {
        event.preventDefault()
        if (saving) return
        const fields = Object.fromEntries(new FormData(event.currentTarget))
        setSaving(true)
        setError('')
        try {
            await onRecord(row, { ...fields, currency: row.currency, expected: row.outstanding, number: row.number })
            close()
        } catch (err) {
            setError(err.message)
            setSaving(false)
        }
    }
    return <dialog className="education-details-dialog payment-entry" ref={dialog} aria-labelledby="payment-title"
        onCancel={event => { event.preventDefault(); if (!saving) close() }}>
        <form onSubmit={submit}>
            <h2 id="payment-title">Record payment</h2>
            <p>{row.number} · {row.name}</p>
            <div className="receipt-balance"><span>Outstanding</span><b>{money(row.currency, row.outstanding)}</b></div>
            <label>Amount received ({row.currency})
                <input required type="number" name="amount" min="0.01" max={row.outstanding / 100} step="0.01"
                    placeholder="0.00" value={amount} onChange={event => setAmount(event.target.value)}/>
            </label>
            <label>Date received<input required type="date" name="paid_on" defaultValue={today} max={today}/></label>
            <label>Payment method<select name="method">
                {['Bank transfer', 'Cash', 'Card', 'Other'].map(method => <option key={method}>{method}</option>)}
            </select></label>
            <label>Transaction or receipt reference<input required name="reference" maxLength={120} autoComplete="off"/></label>
            <div className="receipt-balance" aria-live="polite"><span>Remaining after payment</span>
                <b>{remaining < 0 ? 'Exceeds balance' : money(row.currency, remaining)}</b></div>
            <p>This records a payment already received. It won’t charge the contact.</p>
            {error && <p role="alert">{error}</p>}
            <div className="receipt-actions">
                <button type="button" className="assessment-action" disabled={saving} onClick={close}>Cancel</button>
                <button type="submit" className="assessment-action" disabled={saving || remaining < 0}>{saving ? 'Saving…' : 'Record payment'}</button>
            </div>
        </form>
    </dialog>
}
