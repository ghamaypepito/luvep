const histories = [
    {
        name: 'Isabel Reyes',
        email: ['Your July nursing intake', 'Hi Isabel, I’ve shared the shortlist with our Education team. We can review English requirements together on our next call.'],
        channel: 1,
        messages: [
            ['Hi! Can I send my updated nursing shortlist here?'],
            ['Yes, please share the program names. I’ll add them to our discussion notes.', 1],
        ],
        timeline: [
            ['note', 'Consultation note', 'Prefers an Auckland campus and is targeting the July intake.', 4],
            ['update', 'Education stage updated', 'Program selected', 3],
            ['task', 'Task completed', 'Send the nursing program shortlist', 2],
            ['update', 'Follow-up scheduled', 'English · Review preparation', 1],
        ],
    },
    {
        name: 'Alyssa Santos',
        email: ['Offer and housing next steps', 'Hi Alyssa, your school offer is on file. We’re preparing the visa document checklist and can arrange a viewing near campus.'],
        channel: 0,
        messages: [
            ['I received the offer. Can you help me understand what happens next?'],
            ['Congratulations! We’ll confirm your visa document checklist and walk you through the housing options.', 1],
        ],
        timeline: [
            ['note', 'Consultation note', 'Interested in a furnished room within a short bus ride of campus.', 5],
            ['update', 'Education stage updated', 'Offer received', 4],
            ['update', 'Inquiry routed to Immigration', 'Documents requested', 3],
            ['task', 'Task created', 'Confirm available viewing times', 2],
        ],
    },
]

function timestamp(days, hours = 0) {
    return new Date(Date.now() - (days * 24 + hours) * 3600000).toISOString()
}

export function addDemoActivity(db) {
    if (db.expandedDemoActivityAdded) return
    for (const sample of histories) {
        const id = db.people.findIndex(person => person.name === sample.name)
        if (id === -1) continue
        const person = db.people[id]
        const primary = db.threads.find(thread => thread.id === id)
        if (primary) {
            primary.messages = primary.messages.map(([text, outgoing, at], index) =>
                [text, outgoing, at ?? timestamp(0, Math.max(1, primary.messages.length - index))])
        }
        person.timeline ??= []
        person.timeline.push(...sample.timeline.map(([kind, title, text, days]) =>
            ({ kind, title, text, at: timestamp(days) })))
        person.emails ??= []
        person.emails.push({
            to: person.details?.email ?? sample.name.toLowerCase().replaceAll(' ', '.') + '@example.com',
            subject: sample.email[0], body: sample.email[1], at: timestamp(2),
        })
        db.threads.push({
            id, name: sample.name, ch: sample.channel, time: '11:30',
            messages: sample.messages.map(([text, outgoing], index) =>
                [text, outgoing, timestamp(3, 2 - index)]),
        })
    }
    db.expandedDemoActivityAdded = true
}

export function addDemoEngagements(db) {
    if (db.demoEngagementsAdded) return
    const samples = [
        {
            name: 'Isabel Reyes',
            calls: [
                { days: 4, duration: 15, direction: 'Outbound', outcome: 'Connected', text: 'Confirmed Isabel is targeting the July nursing intake and prefers Auckland.' },
                { days: 1, duration: 5, direction: 'Outbound', outcome: 'Left voicemail', text: 'Asked Isabel to confirm availability for the program shortlist review.' },
            ],
            meetings: [
                { days: 2, duration: 30, title: 'July nursing program review', location: 'Video consultation', text: 'Compare the two shortlisted programs and review application deadlines.' },
                { days: 5, duration: 20, title: 'PTE preparation check-in', location: 'Phone consultation', text: 'Review practice results and agree on the next mock exam date.' },
            ],
        },
        {
            name: 'Alyssa Santos',
            calls: [
                { days: 3, duration: 20, direction: 'Inbound', outcome: 'Connected', text: 'Alyssa called after receiving her offer to ask about the visa document checklist.' },
                { days: 1, duration: 5, direction: 'Outbound', outcome: 'No answer', text: 'Tried to confirm a convenient time for the housing viewing.' },
            ],
            meetings: [
                { days: 1, duration: 30, title: 'Visa document review', location: 'Video consultation', text: 'Check the outstanding items on the visa evidence checklist.' },
                { days: 4, duration: 45, title: 'Accommodation viewing', location: 'Meet at campus reception', text: 'View two sample room options near the campus bus stop.' },
            ],
        },
    ]

    for (const sample of samples) {
        const person = db.people.find(contact => contact.name === sample.name)
        if (!person) continue
        person.timeline ??= []
        for (const { days, ...call } of sample.calls) {
            const at = timestamp(days)
            person.timeline.push({ ...call, kind: 'call', title: 'Call logged', when: at, at })
        }
        for (const { days, ...meeting } of sample.meetings) {
            const start = new Date()
            start.setDate(start.getDate() + days)
            start.setHours(14, 0, 0, 0)
            person.timeline.push({
                ...meeting, kind: 'meeting', when: start.toISOString(),
                at: timestamp(0, days / 2),
            })
        }
    }
    db.demoEngagementsAdded = true
}
