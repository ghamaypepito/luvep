import { useEffect, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { format, addDays, parseISO } from 'date-fns';
import {
    ArrowLeft, ArrowRight, ArrowUpRight, BarChart3, CalendarDays, CalendarRange,
    Check, ChevronDown, ChevronLeft, ChevronRight, CircleCheck, ClipboardCheck,
    FileText, FolderOpen, LayoutDashboard, Mail, Menu, Palette, Plus,
    Search, Send, Share2, Star, Tag, Video, X,
} from 'lucide-react';
import ArticleDialog from '@/components/editorial/ArticleDialog';
import SocialPostDialog from '@/components/editorial/SocialPostDialog';
import NewTaskModal from '@/components/task-board/NewTaskModal';
import TaskDetailModal from '@/components/task-board/TaskDetailModal';
import { manilaDate } from '@/components/task-board/manilaTime';
import CreativeQueue from './CreativeQueue';
import './marketing.css';

const tools = [
    ['Content calendar', CalendarDays, '/admin/content-calendar'],
    ['Social media', Share2, [
        ['Compose', '/social/compose'], ['Scheduled posts', '/social/scheduled'], ['Inbox', '/social/inbox'],
        ['Ads', '/social/ads'], ['Accounts', '/social/accounts'], ['Facebook Live', '/admin/facebook-live'],
    ]],
    ['Email marketing', Mail, [
        ['Campaigns', '/admin/email/bulk'], ['Compose email', '/admin/email/compose'],
        ['Templates', '/admin/message-templates'], ['Automation', '/admin/email-automation'],
        ['Replies', '/admin/email/replies'], ['SMS', '/admin/email/sms'],
    ]],
    ['Media Drive', FolderOpen, '/admin/media-drive'],
    ['Events', CalendarRange, '/admin/events'],
    ['Promotions', Tag, '/admin/promos'],
    ['User reviews', Star, '/admin/user-reviews'],
    ['Video testimonials', Video, '/admin/video-testimonials'],
    ['Social performance', BarChart3, '/social/performance'],
];
const channels = { social: 'Facebook', article: 'Website article', email: 'Email campaign' };
const calendarDate = date => format(date, 'yyyy-MM-dd');
const shortDate = iso => format(parseISO(iso), 'MMM d');
const label = text => text.replaceAll('_', ' ').replace(/^./, c => c.toUpperCase());
const campaignLink = id => '/admin/email/bulk/' + id;

function Sidebar({ user, open, close, show, taskCount }) {
    return <>
        {open && <button className="mk-shade" onClick={close} aria-label="Close navigation" />}
        <aside className={'mk-rail' + (open ? ' mk-open' : '')}>
            <div className="mk-brand">
                <img src="/images/ep-logo.png" alt="Luvep" />
                <strong>Marketing</strong>
                <button className="mk-mobile" onClick={close} aria-label="Close menu"><X /></button>
            </div>
            <nav aria-label="Marketing">
                <h2>Workspace</h2>
                <a href="/portal/marketing/dashboard" aria-current="page"><LayoutDashboard />Overview</a>
                <button onClick={() => show('My tasks')}><CircleCheck />My tasks <span>{taskCount}</span></button>
                <a href="/creative-requests"><Palette />Creative requests</a>
                <h2>Marketing tools</h2>
                {tools.map(([title, Icon, target]) => typeof target === 'string'
                    ? <a key={title} href={target}><Icon />{title}</a>
                    : <details key={title}>
                        <summary><Icon />{title}<ChevronDown /></summary>
                        {target.map(([name, href]) => <a key={name} href={href}>{name}</a>)}
                    </details>)}
            </nav>
            <footer>
                <a href="/admin/dashboard"><ArrowLeft />Back to Admin</a>
                <div className="mk-profile">
                    {user.avatar_url ? <img src={user.avatar_url} alt="" /> : <b>{user.name.split(' ').map(word => word[0]).slice(0, 2)}</b>}
                    <div><strong>{user.name}</strong><small>Marketing portal</small></div>
                </div>
            </footer>
        </aside>
    </>;
}

function Status({ status }) {
    return <span className={'mk-status mk-' + status}>{label(status)}</span>;
}

function ContentRow({ item, edit, showDate = false }) {
    const Icon = { social: Share2, article: FileText, email: Mail }[item.kind];
    const action = item.kind === 'email' ? { href: campaignLink(item.id) } : { onClick: () => edit(item) };
    const Row = action.href ? 'a' : 'button';
    return <Row className="mk-row" {...action}>
        <span className={'mk-thumb mk-' + item.kind}>
            {item.image ? <img src={item.image} alt="" loading="lazy" referrerPolicy="no-referrer" /> : <Icon />}
            {item.kind === 'social' && <b aria-hidden="true">f</b>}
        </span>
        <span className="mk-text">
            <strong>{item.title || channels[item.kind]}</strong>
            <small>{item.platform === 'instagram' ? 'Instagram' : channels[item.kind]}{showDate && item.date && ' · ' + shortDate(item.date)}
                {item.time && ' · ' + format(parseISO(item.date + 'T' + item.time), 'h:mm a')}</small>
        </span>
        <Status status={item.status || 'in_review'} />
    </Row>;
}

function Tasks({ tasks, today, edit, complete, busy }) {
    return tasks.length ? tasks.map(task => {
        const due = task.due_at && manilaDate(task.due_at);
        const deadline = !due ? 'No due date' : due === today ? 'Today' : due < today ? 'Overdue · ' + shortDate(due)
            : due === calendarDate(addDays(parseISO(today), 1)) ? 'Tomorrow' : shortDate(due);
        return <div className="mk-row mk-task" key={task.id}>
            <button className="mk-check" aria-label={'Complete ' + task.title} disabled={busy} onClick={() => complete(task.id)}><Check /></button>
            <button className="mk-text" onClick={() => edit({ kind: 'task', task })}>
                <strong>{task.title}</strong>
                <small><span className={due && due < today ? 'mk-overdue' : ''}>{deadline}</span>
                    <span className={'mk-priority mk-' + task.priority}>{label(task.priority || 'normal')}</span>
                </small>
            </button>
        </div>;
    }) : <p className="mk-empty">No open tasks assigned to you.</p>;
}

function Panel({ title, action, children }) {
    return <section className="mk-panel">
        <div className="mk-heading"><h2>{title}</h2>{action}</div>
        {children}
    </section>;
}

function Listing({ title, close, children }) {
    const dialog = useRef(null);
    useEffect(() => { dialog.current.showModal(); }, []);
    return <dialog ref={dialog} aria-label={title} className="mk-listing" onCancel={close}
        onClick={event => { if (event.target === dialog.current) close(); }}>
        <div>
            <div className="mk-heading"><h2>{title}</h2><button onClick={close} aria-label="Close"><X /></button></div>
            {children}
        </div>
    </dialog>;
}

export default function Dashboard({
    auth, samplePreview, today, week, start, schedule, tasks, staffOptions, reviews, campaigns, events, creativeRequests,
    canApproveArticles, canPublishArticles, canApproveSocialPosts, canPublishSocialPosts,
}) {
    const [mobile, setMobile] = useState(false);
    const [selected, select] = useState(0);
    const [list, setList] = useState('');
    const [search, setSearch] = useState('');
    const [editor, setEditor] = useState(null);
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState('');
    const create = useRef(null);
    const days = Array.from({ length: 7 }, (_, index) => addDays(parseISO(start), index));
    const date = calendarDate(days[selected]);
    const entries = schedule.filter(item => item.date === date);
    const scheduled = schedule.filter(item => item.status === 'scheduled');
    const range = format(days[0], 'MMM d') + ' – ' + format(days[6], 'MMM d');
    const show = title => { setMobile(false); setSearch(''); setList(title); };
    const edit = item => { setList(''); setEditor(item); };
    const close = () => setEditor(null);
    const reload = () => router.reload({ only: ['schedule', 'reviews'] });
    const move = offset => router.get('/portal/marketing/dashboard', offset ? { week: offset } : {}, {
        preserveScroll: true, onSuccess: () => select(0),
    });
    const complete = id => {
        setBusy(true);
        router.patch('/api/tasks/' + id, { status: 'completed' }, {
            preserveScroll: true, onSuccess: () => setFeedback('Task completed'),
            onError: () => setFeedback('Could not complete the task. Try again.'),
            onFinish: () => setBusy(false),
        });
    };
    useEffect(() => {
        if (!feedback) return;
        const timer = setTimeout(() => setFeedback(''), 3500);
        return () => clearTimeout(timer);
    }, [feedback]);
    useEffect(() => {
        const dismiss = e => { if (create.current && (e.key === 'Escape' || !create.current.contains(e.target))) create.current.open = false; };
        const escape = e => { if (e.key === 'Escape') { setMobile(false); dismiss(e); } };
        document.addEventListener('click', dismiss);
        document.addEventListener('keydown', escape);
        return () => { document.removeEventListener('click', dismiss); document.removeEventListener('keydown', escape); };
    }, []);

    const taskProps = { today, edit, complete, busy };
    const results = list === 'In review' ? reviews : list === 'Scheduled' ? scheduled : schedule;
    const matches = text => (text || '').toLowerCase().includes(search.trim().toLowerCase());
    const foundTasks = tasks.filter(task => matches(task.title));
    const foundContent = results.filter(item => matches(item.title));
    const metrics = [
        ['Planned content', schedule.length, CalendarDays, range, 'mint'],
        ['In review', reviews.length, ClipboardCheck, 'Posts and articles', 'gold'],
        ['Scheduled', scheduled.length, Send, range, 'violet'],
        ['My tasks', tasks.length, CircleCheck, tasks.filter(task => task.due_at && manilaDate(task.due_at) === today).length + ' due today', 'sky'],
    ];
    return <>
        <Head title="Marketing portal" />
        <div className="mk">
            <Sidebar user={auth.user} open={mobile} close={() => setMobile(false)} show={show} taskCount={tasks.length} />
            <main>
                <header>
                    <button className="mk-mobile" onClick={() => setMobile(true)} aria-label="Open menu"><Menu /></button>
                    <span className="mk-crumb">Marketing portal <ChevronRight /> <strong>Overview</strong></span>
                    {samplePreview && <span className="mk-sample">Preview · Sample data</span>}
                    <button className="mk-search" onClick={() => show('Search')} aria-label="Search tasks and weekly content"><Search /><span>Search</span></button>
                </header>
                <div className="mk-body">
                    <div className="mk-intro">
                        <div><h1>Welcome back, {auth.user.name.split(' ')[0]}</h1>
                            <p>{format(parseISO(today), 'EEEE, MMMM d, yyyy')} <span>·</span> Manila time</p>
                        </div>
                        <details className="mk-create" ref={create}>
                            <summary><Plus />Create<ChevronDown /></summary>
                            <div onClick={() => { create.current.open = false; }}>
                                <button onClick={() => edit({ kind: 'social' })}><Share2 />Social post</button>
                                <button onClick={() => edit({ kind: 'article' })}><FileText />Article</button>
                                <a href="/admin/email/bulk"><Mail />Email campaign</a>
                                <button onClick={() => edit({ kind: 'task' })}><CircleCheck />Marketing task</button>
                            </div>
                        </details>
                    </div>
                    <div className="mk-metrics">
                        {metrics.map(([title, count, Icon, note, tone]) => <button key={title} onClick={() => show(title)}>
                            <span className={'mk-ico mk-' + tone}><Icon /></span>
                            <span>{title}</span><b>{count}</b><small>{note}</small>
                        </button>)}
                    </div>
                    <CreativeQueue requests={creativeRequests} today={today} onFeedback={setFeedback} />
                    <div className="mk-grid">
                        <Panel title="Publishing schedule" action={<a href="/admin/content-calendar">Calendar <ArrowUpRight /></a>}>
                            <div className="mk-week">
                                <strong>{range}</strong>
                                <button onClick={() => week ? move(0) : select(0)}>Today</button>
                                <button aria-label="Previous week" disabled={week <= -520} onClick={() => move(week - 1)}><ChevronLeft /></button>
                                <button aria-label="Next week" disabled={week >= 520} onClick={() => move(week + 1)}><ChevronRight /></button>
                            </div>
                            <div className="mk-days">
                                {days.map((day, i) => {
                                    const count = schedule.filter(item => item.date === calendarDate(day)).length;
                                    return <button key={i} aria-label={format(day, 'MMMM d') + ', ' + count + ' items'} aria-pressed={selected === i} onClick={() => select(i)}>
                                        {format(day, 'EEE')}<strong>{format(day, 'd')}</strong><i hidden={!count} />
                                    </button>;
                                })}
                            </div>
                            {entries.map(item => <ContentRow key={item.kind + item.id} item={item} edit={edit} />)}
                            {!entries.length && <p className="mk-empty">Nothing planned for {shortDate(date)}. <button onClick={() => edit({ kind: 'social' })}>Create a post</button></p>}
                        </Panel>
                        <Panel title="My tasks" action={<button onClick={() => show('My tasks')}>View all <ArrowRight /></button>}>
                            <Tasks tasks={tasks.slice(0, 5)} {...taskProps} />
                            <button className="mk-add" onClick={() => edit({ kind: 'task' })}><Plus />Add task</button>
                        </Panel>
                        <Panel title="My email campaigns" action={<a href="/admin/email/bulk">Bulk mail <ArrowUpRight /></a>}>
                            {campaigns.map(c => <a className="mk-row" key={c.id} href={campaignLink(c.id)}>
                                <span className="mk-ico mk-violet"><Mail /></span>
                                <span className="mk-text"><strong>{c.name}</strong><small>{c.total_recipients} recipients
                                    {c.status === 'scheduled' && c.scheduled_at ? ' · ' + shortDate(manilaDate(c.scheduled_at)) : ' · ' + c.sent_count + ' sent · ' + c.failed_count + ' failed'}
                                </small></span><Status status={c.status} />
                            </a>)}
                            {!campaigns.length && <p className="mk-empty">You haven’t created any email campaigns yet.</p>}
                        </Panel>
                        <Panel title="Upcoming events" action={<a href="/admin/events">Events <ArrowUpRight /></a>}>
                            {events.map(event => <a className="mk-row" key={event.id} href={'/admin/events/' + event.id}>
                                <span className="mk-event">{format(parseISO(event.date), 'MMM')}<b>{format(parseISO(event.date), 'd')}</b></span>
                                <span className="mk-text"><strong>{event.name}</strong><small>{event.location}</small></span><ChevronRight />
                            </a>)}
                            {!events.length && <p className="mk-empty">No upcoming events.</p>}
                        </Panel>
                    </div>
                </div>
            </main>
            {list && <Listing title={list} close={() => setList('')}>
                <input autoFocus type="search" aria-label="Filter results" placeholder={list === 'Search' ? 'Search my tasks and content for ' + range : 'Filter ' + list.toLowerCase()} value={search} onChange={e => setSearch(e.target.value)} />
                {(list === 'My tasks' || list === 'Search') && <Tasks tasks={foundTasks} {...taskProps} />}
                {list !== 'My tasks' && foundContent.map(item => <ContentRow item={item} key={item.kind + item.id} edit={edit} showDate />)}
                {list !== 'My tasks' && !foundContent.length && <p className="mk-empty">No matching content.</p>}
                {list === 'My tasks' && <button className="mk-add" onClick={() => edit({ kind: 'task' })}><Plus />Add task</button>}
                {feedback && <p role="status">{feedback}</p>}
            </Listing>}
            {!list && feedback && <p className="mk-toast" role="status">{feedback}</p>}
        </div>
        {editor?.kind === 'social' && <SocialPostDialog postId={editor.id} initialDate={date} canApprove={canApproveSocialPosts} canPublish={canPublishSocialPosts} onClose={close} onSaved={reload} />}
        {editor?.kind === 'article' && <ArticleDialog articleId={editor.id} initialDate={date} canApprove={canApproveArticles} canPublish={canPublishArticles} onClose={close} onSaved={reload} />}
        {editor?.kind === 'task' && (editor.task ? <TaskDetailModal useManilaTime task={editor.task} onClose={close} />
            : <NewTaskModal open manilaToday={today} department="marketing" staffOptions={staffOptions} onClose={close} />)}
    </>;
}
