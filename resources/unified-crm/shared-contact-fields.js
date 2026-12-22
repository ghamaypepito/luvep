import { useEffect, useState } from 'react'
import { leadSourceLabel } from './contact-queues'

const documentStatuses = { documentProgress: 'accepted', documentReview: 'under_review', documentAttention: 'needs_attention' }
const destinations = { programs: 'Proposals', contracts: 'Proposals', documents: 'Files', payments: 'Payments' }
const groups = {
    contracts: ['Proposals & agreements', [
        ['proposalStatus', 'Current proposal status'],
        ['agreementStatus', 'Latest agreement status'],
        ['signedAgreements', 'Signed agreements', 'number'],
    ]],
    programs: ['Proposals & agreements', [
        ['proposedPrograms', 'Proposed programs', 'text', 290],
        ['qualificationLevels', 'Qualification levels', 'text', 224],
        ['verificationStatus', 'Verification status', 'text', 218],
        ['programNotes', 'Program notes', 'text', 250],
    ]],
    payments: ['Payments', [
        ['balance', 'Outstanding balance'],
        ['unpaidInvoices', 'Unpaid invoices', 'number'],
        ['overdueInvoices', 'Overdue invoices', 'number'],
        ['lastPayment', 'Last payment date', 'date'],
    ]],
    documents: ['Documents', [
        ['documentProgress', 'Accepted requirements'],
        ['documentReview', 'Requirements under review', 'number'],
        ['documentAttention', 'Requirements needing attention', 'number'],
    ]],
}

export function sharedDetails(directory) {
    return [
        ...['email', 'phone', 'whatsapp', 'country', 'affiliate'].map((key, index) => ({
            key: 'shared.' + key, type: 'text', value: person => person.details?.[key],
            label: ['Email address', 'Phone', 'WhatsApp', 'Country of residence', 'Affiliate partner'][index],
        })),
        { key: 'shared.leadSource', label: 'Source', type: 'text', defaultVisible: directory,
            value: person => leadSourceLabel(person.source) },
    ]
}

function format(value) {
    if (value === 'pending') return 'For verification'
    return String(value ?? '').replaceAll('_', ' ').replace(/^./, first => first.toUpperCase())
}

export function useSummaryFields(load, grid, people, entries) {
    const used = new Set([...(grid.extraVisible ?? []), grid.groupBy,
        ...[grid.conditions, grid.sorts, grid.groupRules].flatMap(rules => (rules ?? []).map(rule => rule.field))])
    const requested = Object.keys(groups).filter(key => groups[key][1].some(([name]) => used.has('shared.' + name))).join(',')
    const ids = load && requested ? entries.map(({id}) => people[id].dbId).sort((a,b) => a-b).join(',') : ''
    const [result, setResult] = useState({})
    const [retry, setRetry] = useState(0)
    useEffect(() => {
        if (!load || !ids) return
        let active = true
        async function fetchRows() {
            const remaining = ids.split(',').map(Number)
            const rows = {}
            while (remaining.length && active) {
                Object.assign(rows, await load(remaining.splice(0, 40), requested.split(',')))
            }
            if (active) setResult({ ids, requested, rows })
        }
        fetchRows().catch(() => { if (active) setResult({ ids, requested, error: true }) })
        return () => { active = false }
    }, [ids, requested, load, retry])
    const current = result.ids === ids && result.requested === requested
    const programs = person => current ? result.rows?.[person.dbId]?.programs ?? [] : []
    const fields = load ? Object.entries(groups).flatMap(([key, [group, items]]) => items.map(([name, label, type = 'text', width]) => ({
        group, label, type, tab: destinations[key], documentStatus: documentStatuses[name], key: 'shared.' + name,
        width, programRows: key === 'programs' ? programs : undefined,
        value: key === 'programs'
            ? person => programs(person).map(row => row[name]).filter(Boolean).join(', ')
            : person => current ? format(result.rows?.[person.dbId]?.[name]) : '',
    }))) : []
    function updateProgramNotes(id, programId, data) {
        setResult(previous => {
            const row = previous.rows?.[id]
            if (!row?.programs) return previous
            const programs = row.programs.map(program => program.id === programId ? { ...program, ...data } : program)
            return { ...previous, rows: { ...previous.rows, [id]: { ...row, programs } } }
        })
    }
    return { fields, updateProgramNotes, loading: Boolean(ids && !current), error: current && result.error,
        reload: () => { setResult({}); setRetry(value => value + 1) } }
}
