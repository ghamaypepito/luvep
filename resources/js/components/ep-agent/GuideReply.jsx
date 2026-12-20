import { ArrowUpRight, BookOpen } from 'lucide-react';

export default function GuideReply({ message, explain, busy }) {
    return <>
        <div className="ep-guide-links">{message.links.map(({ label, url }) =>
            <a key={url} href={url} target="_blank" rel="noopener noreferrer">
                <BookOpen size={14} aria-hidden="true" />{label}<ArrowUpRight size={14} aria-hidden="true" />
            </a>)}</div>
        {message.article && <div className="ep-guide-detail">
            <strong>Published support guide · {message.article.title}</strong>
            <p>{message.article.excerpt}</p>
            <a href="/admin/system-tickets/documentation" target="_blank" rel="noopener noreferrer">Ticket documentation ↗</a>
        </div>}
        {message.draft && <div className="ep-guide-detail">
            <strong>OpenAI draft · Verify against the source</strong>
            <p>{message.draft}</p>
        </div>}
        {message.can_explain && explain && <div className="ep-guide-detail">
            <p>This sends your last question and matching guide instructions to OpenAI using Luvep’s budget. Only continue if the question contains no client or confidential information.</p>
            <button type="button" className="ep-text-button" disabled={busy} onClick={explain}>Send question to OpenAI</button>
        </div>}
    </>;
}
