// Built-in layouts are resolved at read time. Only a staff member's copy goes into contactViews.
const last = 'shared.lastActivity'
const contact = 'shared.lastContact'
const phone = 'shared.phone'
const email = 'shared.email'
const source = 'shared.leadSource'
const proposal = 'shared.proposalStatus'
const agreement = 'shared.agreementStatus'
const recent = [{ field: last, direction: 'desc' }]
const oldest = [{ field: contact, direction: 'asc' }]
const byStage = [{ field: 'stage', direction: 'asc' }, ...recent]
const stages = (...names) => names.map(name => ['stage', 'is', name])
const widths = {
    stage: 210, 'shared.proposalStatus': 225, 'shared.agreementStatus': 225,
    'shared.documentReview': 245, 'shared.documentAttention': 280, 'shared.documentProgress': 210,
    'shared.balance': 265, 'education.course': 260, 'immigration.lodged': 175,
}

function starter(id, name, description, columns, rules, sorts = byStage, icon = 'List', logic = 'any') {
    const keys = ['contact', ...columns]
    return {
        id: 'starter-' + id, name, description, icon,
        empty: rules.every(([field]) => field === 'stage')
            ? 'No contacts at these stages yet. Included stages are ' + rules.map(rule => rule[2]).join(', ') + '.'
            : {
                'follow-up': 'No follow-up calls queued. Contacts appear when their relationship is set to Follow up.',
                contracts: 'No current proposals or agreements. Open a contact and choose Proposals & agreements to start one.',
                documents: 'No checklist items are marked Under Review or Needs Attention.',
                invoices: 'No invoices have an outstanding balance.',
                routing: 'No contacts with a conversation channel are waiting for a service. Check Inbox for new inquiries.',
            }[id],
        grid: {
            rowHeight: 'compact', columnOrder: keys, logic, sorts,
            hiddenColumns: ['relationship', 'channel', 'services', source, last].filter(key => !keys.includes(key)),
            extraVisible: columns.filter(key => key.includes('.')),
            widths: Object.fromEntries(keys.filter(key => widths[key]).map(key => [key, widths[key]])),
            conditions: rules.map(([field, operator, value = ''], index) => ({ id: id + '-' + index, field, operator, value })),
        },
    }
}

export function starterViews(scope, db) {
    if (!db?.connected) return []
    const profile = db.canAccessContactProfile
    const contracts = profile ? [proposal, agreement] : []
    switch (scope) {
        case 'triage':
            return [
                starter('follow-up', 'Follow-up calls', 'Contacts marked Follow up, oldest contact first. Check Activity before calling and log the outcome.',
                    [contact, phone, email, 'services', last], [['relationship', 'is', 'Follow up']], oldest, 'Clock'),
                ...(profile ? [
                    starter('contracts', 'Proposals & signing', 'Open a status to review the latest proposal or agreement. Each contact appears once, even with several programs.',
                        [proposal, agreement, 'shared.proposedPrograms', 'shared.verificationStatus', 'shared.programNotes', 'shared.qualificationLevels', last],
                        [[proposal, 'is not empty'], [agreement, 'is not empty']], recent, 'Briefcase'),
                    starter('documents', 'Document review', 'Start with documents needing attention. Select a count to open that checklist status across the contact’s services.',
                        ['shared.documentAttention', 'shared.documentReview', 'shared.documentProgress', 'services', last],
                        [['shared.documentAttention', 'greater than', '0'], ['shared.documentReview', 'greater than', '0']],
                        ['shared.documentAttention', 'shared.documentReview'].map(field => ({field, direction: 'desc'})), 'Check circle'),
                    starter('invoices', 'Unpaid invoices', 'Overdue invoices come first. Open the balance to check payments across all services before following up.',
                        ['shared.overdueInvoices', 'shared.unpaidInvoices', 'shared.balance', 'shared.lastPayment', contact],
                        [['shared.unpaidInvoices', 'greater than', '0']], [{field: 'shared.overdueInvoices', direction: 'desc'}, ...oldest], 'Flag'),
                ] : []),
            ]
        case 'intake':
            return [starter('routing', 'Route inquiries', 'Contacts with a conversation channel and no linked service. Check their inquiry and add the right service.',
                ['channel', 'relationship', last, phone, email], [['channel', 'is not empty'], ['services', 'is empty']], recent, 'Users', 'all')]
        case '0': {
            const study = ['stage', 'education.course', 'education.school', 'education.intake']
            const handoff = db.educationHandoffStages ?? []
            return [
                starter('screening', 'Screening', 'Start with new leads. Check the assessment and study preferences, then move screened students to For Proposal.',
                    ['stage', contact, phone, email, 'education.course', last], stages('New Lead', 'Pre-Screening Done'), byStage, 'Users'),
                starter('proposals', 'Proposal desk', 'Open proposals to prepare a new one, follow up on a sent proposal or check an engagement agreement.',
                    ['stage', ...contracts, ...(profile ? ['shared.proposedPrograms', 'shared.programNotes'] : ['education.course']), contact, last],
                    stages('For Proposal', 'Proposal Sent', 'Engagement Sent'), byStage, 'Briefcase'),
                starter('offers', 'Enrolment & offers', 'Confirm the school and intake, then check offer conditions before handing the student to Immigration.',
                    [...study, last], stages('Goal Setting Done', 'School Enrolment', 'Conditional Offer', 'Unconditional Offer'), byStage, 'Check circle'),
                ...(handoff.length ? [starter('handoff', 'Visa handoff', 'These Education stages also route to Immigration. Open the linked Immigration service to check the case and visa outcome.',
                    ['stage', 'services', 'education.course', 'education.intake', last], stages(...handoff), recent, 'Flag')] : []),
            ]
        }
        case '1': {
            const cases = ['stage', 'immigration.priority', 'immigration.visa']
            return [
                starter('assessment', 'Assessment', 'Review the case priority and visa type. Complete the assessment before preparing the agreement.',
                    [...cases, contact, last], stages('For Assessment', 'Endorsed'), byStage, 'Users'),
                starter('lodgement', 'Before lodgement', 'Check agreement and invoice progress, then confirm the applicant is ready to lodge.',
                    [...cases, ...(profile ? [agreement] : []), last], stages('Agreement Sent', 'Agreement Signed', 'For Agreement & Invoice', 'Invoice Paid', 'Request to Lodge'), byStage, 'Briefcase'),
                starter('requests', 'INZ requests', 'Check the latest medical or information request and follow up with the applicant for evidence.',
                    [...cases, 'immigration.lodged', contact, last], stages('Request for Medical', 'Request for Information'), oldest, 'Flag'),
            ]
        }
        case '2': {
            const tests = ['stage', 'english.test', 'english.score', contact, phone, last]
            return [
                starter('review', 'Test preparation', 'Check the latest score and plan the next review session with the student.', tests, stages('PTE Review', 'DIY Review'), byStage, 'List'),
                starter('exams', 'Mocks & exams', 'Confirm mock tests and exam bookings, then update the score when results arrive.', tests, stages('For PTE Mocktest', 'For PTE Exam'), byStage, 'Clock'),
            ]
        }
        case '3':
            return [
                starter('viewings', 'Viewings', 'Confirm housing requirements and arrange a viewing. Check Activity for the last conversation.',
                    ['stage', phone, email, contact, last], stages('Accommodation client', 'Viewing'), byStage, 'Clock'),
                starter('move-in', 'Move-in', 'Follow up on the accommodation agreement and confirm the move-in with the client.',
                    ['stage', contact, phone, email, last], stages('Agreement', 'Moved in'), byStage, 'Check circle'),
            ]
        default: return []
    }
}
