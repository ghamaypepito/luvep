const date = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Manila' });
const time = new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Manila', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });

export const manilaDate = iso => date.format(new Date(iso));
export const manilaTime = iso => time.format(new Date(iso));

// Manila uses UTC+8 year-round. Task deadlines are stored in UTC.
export const manilaDeadline = (day, clock) => new Date(day + 'T' + (clock || '17:00') + ':00+08:00').toISOString();
