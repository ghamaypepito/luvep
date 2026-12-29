const catalog = [
    ['Nina Villanueva', 0, 'Qualified', { 0: 0 }, 0, 'Could we talk about the July nursing intake?'],
    ['Ethan Navarro', 1, 'Client', { 0: 2, 2: 2 }, 3, 'My application is in. Can I book a mock test this week?'],
    ['Mei Tan', 2, 'Client', { 0: 4, 3: 3 }, 4, 'I enrolled this morning. Thank you for the move-in checklist.'],
    ['Camille Mendoza', 0, 'Follow up', { 0: 1 }, 2, 'I’m deciding between the two business programs we discussed.'],
    ['Noah Sy', 1, 'Client', { 0: 3, 1: 2 }, 1, 'The school sent my offer. Which documents do you need for my visa?'],
    ['Tessa Ramos', 2, 'Client', { 1: 0 }, 0, 'Can we confirm the time for my initial visa assessment?'],
    ['Hugo Park', 0, 'Qualified', { 1: 1 }, 3, 'I’ve read the agreement. Can we go over the next steps?'],
    ['Lea Bautista', 1, 'Client', { 1: 3 }, 4, 'Could you let me know when there’s a decision?'],
    ['Diego Aquino', 2, 'Client', { 1: 4, 3: 1 }, 2, 'My visa decision arrived. Can we arrange a viewing next week?'],
    ['Rina Koh', 0, 'Client', { 2: 0 }, 0, 'Where do I take the English placement test?'],
    ['Lucas Dizon', 1, 'Client', { 2: 1 }, 1, 'I’d like more practice with the speaking section.'],
    ['Ella Fernandez', 2, 'Follow up', { 2: 2 }, 3, 'Could we move my mock exam to Saturday?'],
    ['Ash Lee', 0, 'Client', { 2: 3, 0: 2 }, 4, 'I finished the exam and will share the result when it’s ready.'],
    ['Jules Cruz', 1, 'Qualified', { 3: 0 }, 0, 'I’m looking for a furnished room close to the campus bus stop.'],
    ['Mika Reyes', 2, 'Client', { 3: 1 }, 3, 'Is the Saturday viewing still available?'],
    ['Rafael Mateo', 0, 'Client', { 3: 2 }, 4, 'I reviewed the tenancy agreement and have one question.'],
    ['Serena Lim', 1, 'Client', { 3: 3 }, 5, 'I’ve moved in. When is the next property check-in?'],
    ['Ari Molina', 2, 'New lead', {}, 1, 'Thanks for explaining the services. I’ll check my availability.'],
    ['Dani Vega', 0, 'Follow up', {}, 3, 'I’m still deciding which pathway fits my plans.'],
    ['Maya Flores', 1, null, {}, 0, 'Hello, do you help with choosing a course in New Zealand?'],
    ['Leo Cheng', 2, null, {}, 1, 'I’m moving to Auckland soon. Do you help people find rooms?'],
    ['Sienna Santos', 0, null, {}, 2, 'How does the PTE review work?'],
    ['Theo Valdez', 1, null, {}, 3, 'Could I speak to someone about my visa options?'],
    ['Ivy Domingo', 2, null, {}, 4, 'Can I start with a call to discuss schools and housing?'],
]

export function addMockContacts(db, today) {
    if (db.mockContactsAdded) return db

    for (const [name, channel, stage, work, offset, message] of catalog) {
        const id = stage === null ? null : db.people.push({
            name, stage, work: { ...work }, notes: [],
        }) - 1

        db.threads.push({
            id, name, ch: channel, time: '09:15',
            messages: [[message]],
            followUpDay: today + offset,
        })
    }

    db.mockContactsAdded = true
    return db
}

export function addDuplicateCheckInquiries(db, today) {
    if (db.duplicateCheckInquiriesAdded) return

    const isabel = db.people.find(person => person.name === 'Isabel Reyes')
    const alyssa = db.people.find(person => person.name === 'Alyssa Santos')
    if (isabel?.details?.email) {
        db.threads.push({
            id: null, name: 'Isabel R.', ch: 1, time: '11:06', followUpDay: today,
            email: isabel.details.email,
            messages: [['Hi! I contacted you on Messenger about nursing programs. Can I continue the conversation here?']],
        })
    }
    if (alyssa?.details?.whatsapp) {
        db.threads.push({
            id: null, name: 'Aly Santos', ch: 2, time: '11:14', followUpDay: today,
            email: 'alyssa.housing.inquiry@example.com', whatsapp: alyssa.details.whatsapp,
            messages: [['Hi, it’s Alyssa. I’m following up about the accommodation viewing.']],
        })
    }
    db.duplicateCheckInquiriesAdded = true
}
