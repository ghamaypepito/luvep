import {adminPreview} from './admin-preview.js?v=scope';
import {connect,writer} from './live.js';
const live = await connect();
const save = writer(live);
const preview = true;
const embedded = window.parent !== window;
const classic = false;
const icons = {
    dashboard:'M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z',
    layers: 'M12 2 2 7l10 5 10-5-10-5ZM2 12l10 5 10-5M2 17l10 5 10-5',
    building: 'M4 21h16M6 21V5l12-2v18M9 8h1m4 0h1m-6 4h1m4 0h1m-6 4h1m4 0h1',
    folder: 'M3 6a2 2 0 0 1 2-2h4l2 3h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z',
    down: 'm6 9 6 6 6-6', right: 'm9 6 6 6-6 6', left: 'm15 6-6 6 6 6', plus: 'M12 5v14M5 12h14',
    menu: 'M3 6h18M3 12h18M3 18h18', more: 'M5 12h.01m7 0h.01m7 0h.01',
    search: 'M15.5 15.5 21 21M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0Z',
    copy: 'M8 8h12v12H8zM5 16H4V4h12v1', settings: 'M4 7h16M4 17h16M8 4v6m8 4v6',
    archive: 'M3 4h18v5H3zM5 9v11h14V9m-9 4h4', check: 'm5 12 4 4L19 6',
    list: 'M8 6h12M8 12h12M8 18h12M4 6h.01M4 12h.01M4 18h.01',
    board: 'M3 5h18v14H3zM9 5v14m6-14v14',
    calendar: 'M4 6h16v14H4zM4 10h16M8 3v5m8-5v5',
    timeline: 'M4 6h11M8 12h12M4 18h8',
    close: 'm6 6 12 12M18 6 6 18', move: 'M12 2v20M2 12h20m-3-3 3 3-3 3m-10 4 3 3 3-3',
};
function icon(name) {
    return `<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="${icons[name]}"/></svg>`;
}
const $ = (query) => document.querySelector(query);
const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[char]);
const statuses = {todo:'To do', progress:'In progress', review:'In review', done:'Done'};
const priorities = ['Low', 'Normal', 'High', 'Urgent'];
const kind = {company:'Company', project:'Project', subproject:'Subproject', task:'Task', subtask:'Subtask'};
const iconsFor = {company:'building', project:'folder', subproject:'folder', task:'check', subtask:'check'};
const parentKinds = {company:[], project:['company'], subproject:['project','subproject'], task:['project','subproject'], subtask:['task']};
const childrenKinds = {company:['project'], project:['subproject','task'], subproject:['subproject','task'], task:['subtask'], subtask:[]};
const owners = ['Unassigned',...live.staff];
const storeKey = 'luvep-workspace-' + live.userId;
const dateStamp = (date) => [date.getFullYear(), String(date.getMonth()+1).padStart(2,'0'), String(date.getDate()).padStart(2,'0')].join('-');
const prettyDate = (value) => value ? new Date(value + 'T12:00:00').toLocaleDateString('en', {month:'short',day:'numeric'}) : '—';
function fixtureDate(offset) {
    const date = new Date();
    date.setDate(date.getDate() + offset);
    return dateStamp(date);
}
let records = live.records;
const indexById = new Map(records.map(node=>[node.id,node]));
const [initialId,initialView] = location.hash.slice(1).split('/');
let selected = records.find((item) => item.id === initialId && isVisible(item))?.id
    || records.find((item) => item.type === 'company' && !item.sample && isVisible(item))?.id
    || records.find((item) => item.type === 'company' && isVisible(item))?.id;
let expanded = new Set(['luvep','inbox']);
const narrowViewport = matchMedia('(max-width:700px)');
let collapsed = narrowViewport.matches;
let view = initialId === 'my-tasks' ? 'mine' : initialView === 'dashboard' ? 'dashboard' : 'list';
let query = '';
let sortBy = 'default';
const foldedGroups = new Set();
let filter = 'all';
let hideCompleted = false;
const visibilityKey = storeKey + '-hide-completed';
try { hideCompleted = localStorage.getItem(visibilityKey) === 'true'; } catch {}
function setHideCompleted(value) {
    hideCompleted = value;
    if (value && filter === 'done') filter = 'all';
    try { localStorage.setItem(visibilityKey,String(value)); } catch {}
}
const showSubtask = task => !hideCompleted || task.status !== 'done';
function taskName(task,style = 'plain') {
    return button(task.name,'select',{id:task.id,style:style + (task.status === 'done' ? ' completed-name' : '')});
}
let month = new Date(new Date().getFullYear(), new Date().getMonth(), 1);
let dragged = null;
let noticeTimer;
const get = id => indexById.get(id) || records.find(item => item.id === id);
function lineage(item) {
    const path = [];
    while (item && !path.includes(item)) {
        path.unshift(item);
        item = indexById.get(item.parent) || records.find(candidate => candidate.id === item.parent);
    }
    return path;
}
function isVisible(item) {
    return item && !lineage(item).some((ancestor) => ancestor.archived);
}
const children = (id, types) => records.filter((item) => item.parent === id && isVisible(item) && (!types || types.includes(item.type)));
const descendants = (id) => records.filter((item) => isVisible(item) && item.id !== id && lineage(item).some((ancestor) => ancestor.id === id));
const context = (item) => lineage(item).map((entry) => entry.name).join(' / ');
function say(message) {
    clearTimeout(noticeTimer);
    const output = drawer.open ? $('#drawer-message') : $('#notice');
    output.textContent = message;
    noticeTimer = setTimeout(() => { output.textContent = ''; }, 4200);
}
let successMotion;
fetch('./motion/success.json').then(response => response.json()).then(data => {
    successMotion = data;
}).catch(() => {}); // Use the native burst when the animation is unavailable.
function celebrate(task) {
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const surface = drawer.open ? drawer : document.body;
    const target = surface.querySelector('[data-action="toggle-task"][data-id="' + task.id + '"]')
        || surface.querySelector('[data-edit="status"][data-id="' + task.id + '"]')
        || surface.querySelector('[data-id="' + task.id + '"]');
    const rect = target?.getBoundingClientRect();
    const visible = rect && rect.top > 0 && rect.bottom < innerHeight;
    const burst = document.createElement('div');
    burst.className = 'completion-burst';
    burst.setAttribute('aria-hidden','true');
    burst.style.left = (visible ? rect.left + rect.width/2 : innerWidth/2) + 'px';
    burst.style.top = (visible ? rect.top + rect.height/2 : innerHeight/2) + 'px';
    surface.append(burst);
    if (successMotion && window.lottie) {
        const player = window.lottie.loadAnimation({
            container:burst,renderer:'svg',loop:false,autoplay:true,
            animationData:structuredClone(successMotion)
        });
        player.setSpeed(1.55);
        setTimeout(() => { player.destroy(); burst.remove(); },1200);
        return;
    }
    const colors = ['#00ac81','#5364e6','#ffae34','#dc5894','#7c52de'];
    for (let i = 0; i < 24; i++) {
        const bit = document.createElement('i');
        bit.style.background = colors[i % colors.length];
        burst.append(bit);
        const angle = i * 2.4, radius = 36 + (i % 7)*9;
        const x = Math.cos(angle)*radius, y = Math.sin(angle)*radius-40;
        bit.animate([
            {transform:'scale(.3)'},
            {transform:`translate(${x}px,${y}px) rotate(${i*43}deg)`,opacity:1,offset:.45},
            {transform:`translate(${x*1.3}px,${y+65}px) rotate(${i*43+190}deg)`,opacity:0}
        ],{duration:650+i*10,fill:'forwards',easing:'ease-out'});
    }
    setTimeout(() => burst.remove(),920);
}
// Reconcile only changed checklists so unrelated edits preserve manual statuses.
function syncParentStatuses() {
    const affected = new Set();
    for (const item of records) {
        const before = previousTasks.get(item.id);
        if (item.type === 'task' && before && item.status !== before.status) {
            if (item.status === 'done') item.resumeStatus = before.status;
            else delete item.resumeStatus;
        }
        if (item.type !== 'subtask') continue;
        if (before && item.status === before.status && item.parent === before.parent
            && item.archived === before.archived) continue;
        if (before) affected.add(before.parent);
        affected.add(item.parent);
    }
    for (const id of affected) {
        const parent = get(id);
        if (parent?.type !== 'task' || !isVisible(parent)) continue;
        const steps = children(id,['subtask']);
        if (!steps.length) continue;
        const done = steps.every(step => step.status === 'done');
        if (done && parent.status !== 'done') {
            parent.resumeStatus = parent.status;
            parent.status = 'done';
        } else if (!done && parent.status === 'done') {
            parent.status = parent.resumeStatus || 'todo';
            delete parent.resumeStatus;
        }
    }
}
function persist(message) {
    for (const node of records) indexById.set(node.id,node);
    syncParentStatuses();
    const completed = records.find(node => node.status === 'done' && previousTasks.has(node.id) && previousTasks.get(node.id).status !== 'done');
    logChanges();
    render();
    queueMicrotask(()=> save(records,()=>{
        if (completed) celebrate(completed);
        if (message) say(message);
    }));
}
function button(label, action, {glyph, style = '', id = '', pressed, only = false} = {}) {
    return `<button type="button" class="${only ? 'icon' : 'button'} ${style}" data-action="${action}" data-id="${esc(id)}"${only ? ` aria-label="${esc(label)}" title="${esc(label)}"` : ''}${pressed === undefined ? '' : ` aria-pressed="${pressed}"`}>${glyph ? icon(glyph) : ''}${only ? '' : esc(label)}</button>`;
}
function statusChip(item) {
    return `<span class="chip ${esc(item.status)}">${esc(statuses[item.status] || statuses.todo)}</span>`;
}
function domainChip(item) {
    const status = item.domain ? item.domainStatus || 'pending' : 'unconfigured';
    const label = {active:'Active',pending:'Pending',unconfigured:'Unconfigured'}[status];
    return `<span class="chip ${status}">${label}</span>`;
}
const address = (item) => item.domain ? item.domain + '.luvep.com' : '';
function treeRow(item, depth = 0) {
    const folders = children(item.id, ['subproject']);
    const open = expanded.has(item.id);
    const current = selected === item.id;
    const project = item.type === 'project';
    return `<div class="tree-row ${project ? 'project-row' : ''}${current ? ' current' : ''}" draggable="false" data-node="${item.id}" data-drop="${item.id}">
        ${folders.length ? `<button class="icon toggle" type="button" aria-label="${open ? 'Collapse' : 'Expand'} ${esc(item.name)}" aria-expanded="${open}" data-action="expand" data-id="${item.id}">${icon('down')}</button>` : '<span class="toggle"></span>'}
        <button class="plain item" title="${esc(item.name)}" data-action="select" data-id="${item.id}" ${current ? 'aria-current="page"' : ''}>${icon(project ? 'board' : 'folder')}<span>${esc(item.name)}</span></button>
        ${button('Options for ' + item.name,'options',{id:item.id,glyph:'more',style:'more',only:true})}
    </div>${open && folders.length ? `<div class="tree-nest${depth >= 4 ? ' deep' : ''}">${folders.map(folder => treeRow(folder,depth+1)).join('')}</div>` : ''}`;
}
function renderSidebar(item) {
    const companies = children(undefined, ['company']);
    const company = lineage(item)[0] || companies[0];
    const projects = company ? children(company.id, ['project']) : [];
    const scroll = $('.tree')?.scrollTop || 0;
    $('#layout').classList.toggle('collapsed', collapsed);
    $('#sidebar').innerHTML = `<div class="brand"><span class="brand-mark">${icon('layers')}</span><span>Luvep<small>Project workspace</small></span>${button('Close navigation','sidebar',{glyph:'close',only:true,style:'close-nav'})}</div>
        <details class="company-picker">
            <summary title="Switch company"><span class="company-mark">${esc(company?.name[0].toUpperCase() || '+')}</span><span>${esc(company?.name || 'Companies')}</span>${icon('down')}</summary>
            <div class="company-list">
                ${companies.map(entry => `<button class="plain" data-action="select" data-id="${entry.id}" data-drop="${entry.id}">${icon('building')}<span>${esc(entry.name)}</span>${company === entry ? icon('check') : ''}</button>`).join('')}
                ${button('New company','create-company',{glyph:'plus'})}
            </div>
        </details>
        ${company ? `<div class="tree-row overview${company === item && view !== 'mine' ? ' current' : ''}">
            ${button('Dashboard','select',{glyph:'dashboard',id:company.id,style:'item'})}
            ${button('Options for ' + company.name,'options',{id:company.id,glyph:'more',style:'more',only:true})}
        </div>
        <div class="tree-row overview${view === 'mine' ? ' current' : ''}">
            ${button('My Tasks','mine',{glyph:'check',id:company.id,style:'item'})}
            <span class="my-count" title="Open assignments">${assignments().filter(t => !finished(t)).length}</span>
        </div>
        <div class="sidebar-heading"><span>Projects</span>
            ${button('Find project','find-project',{glyph:'search',only:true})}
            ${button('New project','create-project',{id:company.id,glyph:'plus',only:true})}
        </div>
        <nav class="tree" aria-label="Projects and subprojects">${projects.map(project => treeRow(project)).join('') || button('Create project','create-project',{glyph:'plus',id:company.id})}</nav>` : button('New company','create-company',{glyph:'plus'})}
        <div class="sidebar-bottom">${button('Archived items','archives',{glyph:'archive',style:'archives'})}<div class="identity"><span class="avatar">${esc(live.me[0])}</span><span>${esc(live.me)}<small>Admin workspace</small></span></div></div>`;
    if (preview) adminPreview(icon,icons,classic);
    const tree = $('.tree');
    if (tree) {
        tree.scrollTop = scroll;
        const active = tree.querySelector('.current');
        if (active && (active.offsetTop < scroll || active.offsetTop + active.offsetHeight > scroll + tree.clientHeight))
            active.scrollIntoView({block:'nearest'});
    }
}
document.addEventListener('click', event => {
    const picker = $('.company-picker');
    if (picker && !event.target.closest('.company-picker summary')) picker.open = false;
});
document.addEventListener('keydown', event => {
    const picker = $('.company-picker[open]');
    if (picker && event.key === 'Escape') {
        picker.open = false;
        picker.querySelector('summary').focus();
    }
});
document.addEventListener('dragenter', event => {
    if (dragged?.type === 'project' && event.target.closest('.company-picker')) $('.company-picker').open = true;
});
function breadcrumb(item) {
    const crumbs = lineage(item);
    return `<nav class="crumbs" aria-label="Breadcrumb">${crumbs.map((entry, index) => index === crumbs.length - 1 ? `<span aria-current="page">${esc(entry.name)}</span>` : `${button(entry.name,'select',{id:entry.id})}${icon('right')}`).join('')}</nav>`;
}
function renderTop(item) {
    $('#topbar').innerHTML = `<div class="top-left">
        <button class="icon" data-action="sidebar" aria-label="${collapsed ? 'Show' : 'Hide'} sidebar" aria-expanded="${!collapsed}" aria-controls="sidebar">${icon('menu')}</button>
        <span class="page-kind">${view === 'mine' ? 'My Tasks' : item ? icon(iconsFor[item.type]) + kind[item.type] : 'Workspace'}</span>
        </div><div class="top-actions">
        <button class="button outline" data-action="search" aria-label="Global search">${icon('search')}<span class="search-label">Search</span><kbd>⌘ K</kbd></button>
        ${button('New','quick-create',{glyph:'plus',style:'primary'})}</div>`;
}
function taskCountLabel(item) {
    const count = descendants(item.id).filter((node) => node.type === 'task').length;
    return count + (count === 1 ? ' task' : ' tasks');
}
function folderSection(item) {
    const items = children(item.id, ['project','subproject']);
    const type = item.type === 'company' ? 'project' : 'subproject';
    if (!items.length && type === 'subproject') return '';
    return `<section class="folders" aria-label="${type === 'project' ? 'Projects' : 'Subprojects'}"><div class="section-title"><h2>${type === 'project' ? 'Projects' : 'Subprojects'} <small>${items.length}</small></h2>${button('New ' + type,'create-' + type,{id:item.id,glyph:'plus',style:'outline'})}</div>
    ${items.length ? `<div class="folder-list">${items.map((entry) => `<div class="folder-row" draggable="true" data-node="${entry.id}" data-drop="${entry.id}">
    ${button(entry.name,'select',{glyph:'folder',id:entry.id})}<span class="folder-meta">${entry.type === 'project' ? esc(address(entry) || 'No subdomain') : taskCountLabel(entry)}</span>${entry.type === 'project' ? domainChip(entry) : ''}${button('Options for ' + entry.name,'options',{id:entry.id,glyph:'more',only:true})}</div>`).join('')}</div>`
    : `<div class="empty"><h3>No projects yet</h3><p>Create a project to start organizing this company’s work.</p>${button('Create project','create-project',{id:item.id,glyph:'plus',style:'primary'})}</div>`}</section>`;
}
let period = 'week';
const finished = task => task.status === 'done';
const overdue = task => !finished(task) && task.due && task.due < fixtureDate(0);
const reportFilters = {
    all:['Total tasks','list',() => true],
    done:['Completed','check',finished],
    progress:['In progress','timeline',task => task.status === 'progress'],
    overdue:['Overdue','calendar',overdue],
    upcoming:['Upcoming deadlines','calendar',task => !finished(task) && task.due && !overdue(task)]
};
function reportTasks(key) {
    const [label,,matches] = reportFilters[key];
    const tasks = descendants(selected).filter(t => t.type === 'task' && matches(t));
    tasks.sort((a,b) => (a.due || '9999').localeCompare(b.due || '9999'));
    showDialog(label + ' (' + tasks.length + ')', '<div class="search-results">' + (tasks.map(t =>
        `<button class="button" data-action="select" data-id="${t.id}"><span>${esc(t.name)}<small>${esc(get(t.parent).name)} · ${prettyDate(t.due) || 'No date'} · ${esc(ownerOf(t))}</small></span></button>`).join('') || '<p class="hint">No tasks in this category.</p>') + '</div>');
}
function completionChart(tasks) {
    const weekly = period === 'week';
    const buckets = Array.from({length:weekly ? 7 : 6},(_,i) => {
        const date = new Date();
        if (weekly) date.setDate(date.getDate()+i-6);
        else { date.setDate(1); date.setMonth(date.getMonth()+i-5); }
        const key = dateStamp(date).slice(0,weekly ? 10 : 7);
        return {key,label:date.toLocaleDateString('en',weekly ? {weekday:'short'} : {month:'short'}),count:0};
    });
    for (const task of tasks.filter(finished)) {
        const event = task.completedAt ? {at:task.completedAt} : task.activity?.find(e => e.text === 'Status changed to Done');
        if (!event) continue;
        const bucket = buckets.find(b => dateStamp(new Date(event.at)).startsWith(b.key));
        if (bucket) bucket.count++;
    }
    const max = Math.max(1,...buckets.map(b => b.count));
    return `<div class="dash-head"><h3>Completion trend</h3><div class="period">${['week','month'].map(key => button(key === 'week' ? '7 days' : '6 months','period',{id:key,pressed:key === period})).join('')}</div></div>
        <div class="bars">${buckets.map(b => `<div title="${b.key} · ${b.count} completed"><b>${b.count}</b><i style="height:${b.count/max*68}%"></i>${b.label}</div>`).join('')}</div>
        <small>Based on recorded completion dates</small>`;
}
function dashboard(item,tasks) {
    const company = item.type === 'company';

    const groups = children(item.id,['project','subproject']).map(folder => ({
        folder,items:tasks.filter(t => lineage(t).includes(folder))
    }));
    const direct = tasks.filter(t => t.parent === item.id);
    if (direct.length) groups.unshift({folder:item,items:direct});
    const next = tasks.filter(reportFilters.upcoming[2]).sort((a,b) => a.due.localeCompare(b.due));
    const events = tasks.flatMap(t => (t.activity || []).map(e => ({...e,task:t}))).sort((a,b)=>b.at-a.at);
    const percent = list => list.length ? Math.round(100*list.filter(finished).length/list.length) : 0;
    const empty = label => `<p class="hint">${label}</p>`;
    const people = owners.map(name => ({name,list:tasks.filter(t => ownerOf(t) === name)})).filter(p => p.list.length).sort((a,b)=>b.list.length-a.list.length);
    return `<section class="dashboard" aria-label="Dashboard">
        <div class="dash-head"><h2>${company ? 'Company' : item.type === 'project' ? 'Project' : 'Subproject'} dashboard</h2>
</div>
        <div class="kpis">${Object.entries(reportFilters).slice(0,4).map(([key,[label,glyph,test]]) =>
            `<button class="kpi ${key}" data-action="report" data-id="${key}"><span>${icon(glyph)}${label}</span><strong>${tasks.filter(test).length}</strong></button>`).join('')}</div>
        <div class="dash-grid">
          <section><div class="dash-head"><h3>${company ? 'Project' : 'Task'} progress</h3><strong>${percent(tasks)}% overall</strong></div>
            <div class="progress-list">${groups.map(({folder,items}) => `<button class="progress-row" data-action="${folder === item ? 'view' : 'open-dashboard'}" data-id="${folder === item ? 'list' : folder.id}">
            <span>${esc(folder === item ? 'General' : folder.name)}</span><small>${items.filter(finished).length} / ${items.length}</small><progress value="${percent(items)}" max="100"></progress><b>${percent(items)}%</b></button>`).join('') || empty('No projects or tasks yet.')}</div>
          </section>
          <section>${completionChart(tasks)}</section>
          <section><div class="dash-head"><h3>Upcoming deadlines</h3>${button('View all','report',{id:'upcoming',glyph:'right'})}</div>
            ${next.slice(0,5).map(t=>`<button class="dash-line" data-action="select" data-id="${t.id}"><span>${esc(t.name)}</span><time>${t.due === fixtureDate(0) ? 'Today' : prettyDate(t.due)}</time></button>`).join('') || empty('No upcoming deadlines.')}</section>
          <section><div class="dash-head"><h3>Team workload</h3><small>Completed / assigned</small></div>
            ${people.map(({name,list})=>`<div class="dash-line"><span class="avatar owner-${owners.indexOf(name)}">${name.split(' ').map(w=>w[0]).join('')}</span><span>${esc(name)}</span><progress value="${list.filter(finished).length}" max="${list.length}" aria-label="${esc(name)} completion"></progress><small>${list.filter(finished).length} / ${list.length}</small></div>`).join('') || empty('No assignments yet.')}</section>
          <section class="recent"><h3>Recent activity</h3>${events.slice(0,5).map(e=>`<button class="dash-line" data-action="select" data-id="${e.task.id}"><span>${esc(e.task.name)}<small>${esc(e.text)}</small></span><time>${when(e.at)}</time></button>`).join('') || empty('Task changes will appear here.')}</section>
        </div></section>`;
}
function assignments() {
    return records.filter(t => isTask(t) && (ownerOf(t) === live.me || t.coOwners?.some(id=>Number(id) === live.userId)) && isVisible(t));
}
let myScope = '';
function myResults() {
    const matches = assignments().filter(t => showSubtask(t)
        && (!myScope || lineage(t)[0].id === myScope)
        && (filter === 'all' || t.status === filter)
        && context(t).toLowerCase().includes(query.trim().toLowerCase()));
    matches.sort((a,b) => (a.due || '9999').localeCompare(b.due || '9999'));
    const groups = [['Overdue',overdue],['Today',t => !finished(t) && t.due === fixtureDate(0)],
        ['Upcoming',t => !finished(t) && t.due > fixtureDate(0)],
        ['No due date',t => !finished(t) && !t.due],['Completed',finished]];
    return groups.map(([label,test],index) => {
        const tasks = matches.filter(test);
        if (!tasks.length) return '';
        return `<section class="task-group tone-${index%4}"><h2>${label} <small>${tasks.length}</small></h2>${taskTable(tasks)}</section>`;
    }).join('') || `<div class="empty"><h3>No matching assignments</h3>${button('Clear filters','clear-board')}</div>`;
}
function myTasks() {
    const list = assignments();
    const count = list.filter(t => t.type === 'task').length;
    return `<section class="personal"><div class="hero"><div class="hero-body"><h1>My Tasks</h1>
        <p>Assigned to ${esc(live.me)} across all companies · ${count} tasks · ${list.length-count} subtasks</p></div></div>
        <div class="board-tools"><div class="toolbar">
        <label class="board-search">${icon('search')}<input type="search" id="board-query" aria-label="Search my tasks" placeholder="Search tasks or projects" value="${esc(query)}"></label>
        <select id="my-company" aria-label="Filter by company">${options([['','All companies'],...children(undefined,['company']).map(c=>[c.id,c.name])],myScope)}</select>
        <select id="board-filter" aria-label="Filter by status">${options([['all','All statuses'],...Object.entries(statuses)],filter)}</select>
        <label class="completion-filter"><input id="hide-completed" type="checkbox" role="switch" ${hideCompleted ? 'checked' : ''}>Hide completed</label>
        </div></div><div id="board-results">${myResults()}</div></section>`;
}
function assignmentLabel(task) {
    const parent = get(task.parent);
    const folder = task.type === 'subtask' ? get(parent.parent) : parent;
    return `<div class="assignment">${taskName(task)}
        <button class="assignment-path" data-action="select" data-id="${folder.id}" title="Open ${esc(folder.name)}">${task.type === 'subtask' ? '<b>Subtask</b> ' : ''}${esc(context(parent))}</button></div>`;
}
function renderMain(item) {
    indexSteps();

    if (view === 'mine') {
        $('#main').innerHTML = myTasks();
        return;
    }
    if (!item) {
        $('#main').innerHTML = `<div class="empty"><h1>Create your first company</h1><p>Companies organize projects and their tasks.</p>${button('New company','create-company',{glyph:'plus',style:'primary'})}</div>`;
        return;
    }
    const project = lineage(item).find((entry) => entry.type === 'project');
    const tasks = descendants(item.id).filter(entry => entry.type === 'task');
    $('#main').innerHTML = `<section class="hero"><div class="hero-body">${breadcrumb(item)}<h1>${esc(item.name)}</h1>${item.description ? `<p>${esc(item.description)}</p>` : ''}</div>
        ${project ? `<div class="domain"><div class="domain-head"><span>Project subdomain</span>${domainChip(project)}</div><div class="domain-address"><span>${esc(address(project) || 'No subdomain assigned')}</span>${project.domain ? button('Copy subdomain','copy',{id:project.id,glyph:'copy',only:true}) : ''}${button('Subdomain settings','domain',{id:project.id,glyph:'settings',only:true})}</div></div>`
        : `<div class="summary">${button('Company options','options',{id:item.id,glyph:'more',style:'outline light'})}</div>`}</section>
        ${item.type === 'company' ? dashboard(item,tasks) + folderSection(item) : taskSection(item,tasks)}`;
}
function taskSection(item, tasks) {
    const views = {dashboard:'Dashboard',list:'List',board:'Kanban',calendar:'Calendar',timeline:'Timeline'};
    return `<section aria-label="Tasks">
        <div class="board-tools">
            <div class="views" aria-label="Task view">${Object.entries(views).map(([key,label]) => button(label,'view',{id:key,glyph:key,pressed:view === key})).join('')}</div>
            ${view === 'dashboard' ? '' : `<div class="toolbar">
                ${button('New task','create-task',{id:item.id,glyph:'plus',style:'primary'})}
                ${button('New subproject','create-subproject',{id:item.id,glyph:'folder'})}
                <label class="board-search">${icon('search')}<input type="search" id="board-query" aria-label="Search board" placeholder="Search board" value="${esc(query)}"></label>
                <select id="board-filter" aria-label="Filter by status">${options([['all','All statuses'],...Object.entries(statuses)],filter)}</select>
                <select id="board-sort" aria-label="Sort tasks">${options([['default','Manual order'],['due','Due date'],['priority','Priority'],['name','Name']],sortBy)}</select>
                <label class="completion-filter"><input id="hide-completed" type="checkbox" role="switch" ${hideCompleted ? 'checked' : ''}>Hide completed</label>
                <span class="total">${tasks.filter(task => task.status === 'done').length} of ${tasks.length} complete</span>
            </div>`}
        </div>
        <div id="board-results">${view === 'dashboard' ? dashboard(item,tasks) : boardResults(item,tasks)}</div>
    </section>`;
}
function sortTasks(visible) {
    if (sortBy === 'priority') visible.sort((a,b) => priorities.indexOf(b.priority) - priorities.indexOf(a.priority));
    if (sortBy === 'due') visible.sort((a,b) => (a.due || '9999').localeCompare(b.due || '9999'));
    if (sortBy === 'name') visible.sort((a,b) => a.name.localeCompare(b.name));
}
function boardResults(item,tasks) {
    // Keep a parent in the list when it is the only way to reach open work.
    const openParents = new Set(hideCompleted && view === 'list'
        ? records.filter(node => node.type === 'subtask' && showSubtask(node) && !node.archived).map(node => node.parent)
        : []);
    const visible = tasks.filter(task => (showSubtask(task) || openParents.has(task.id)) && (filter === 'all' || task.status === filter)
        && task.name.toLowerCase().includes(query.trim().toLowerCase()));
    sortTasks(visible);
    if (!visible.length && (query || filter !== 'all')) {
        return `<div class="empty"><h3>No matching tasks</h3>${button('Clear filters','clear-board')}</div>`;
    }
    if (view !== 'list') return {board:boardView,calendar:calendarView,timeline:timelineView}[view](visible,item);
    const groups = [item,...descendants(item.id).filter(entry => entry.type === 'subproject')];
    return groups.map((group,index) => {
        const rows = visible.filter(task => task.parent === group.id);
        if (!rows.length && (query || filter !== 'all')) return '';
        const label = group === item ? 'General' : lineage(group).slice(lineage(item).length).map(node => node.name).join(' / ');
        const folded = foldedGroups.has(group.id);
        return `<section class="task-group tone-${index % 4}" data-drop="${group.id}">
            <div class="group-title">
                <button class="plain" data-action="fold" data-id="${group.id}" aria-expanded="${!folded}">${icon(folded ? 'right' : 'down')}${esc(label)} <small>${rows.length}</small></button>
                ${group === item ? '' : button('Open ' + group.name,'select',{id:group.id,glyph:'folder',only:true})}
                ${button('Add task to ' + label,'create-task',{id:group.id,glyph:'plus',only:true})}
            </div>
            ${folded ? '' : taskTable(rows,group)}
        </section>`;
    }).join('');
}

function ownerOf(task) {
    return task.owner || owners[0];
}
function cellSelect(task, key, entries, label, value) {
    return `<select data-edit="${key}" data-id="${task.id}" aria-label="${label} for ${esc(task.name)}">${options(entries,value)}</select>`;
}
const expandedTasks = new Set();
const stepIndex = new Map();
function indexSteps() {
    stepIndex.clear();
    for (const t of records) if (t.type==='subtask' && !t.archived) {
        if (!stepIndex.has(t.parent)) stepIndex.set(t.parent,[]);
        stepIndex.get(t.parent).push(t);
    }
}
function taskRow(task) {
    const child = task.type === 'subtask';
    const subtasks = child || view === 'mine' ? [] : (stepIndex.get(task.id) || []);
    const open = expandedTasks.has(task.id);
    const done = subtasks.filter(node => node.status === 'done').length;
    const label = esc((open ? 'Collapse' : 'Expand') + ' subtasks for ' + task.name);
    const prefix = view === 'mine' ? '' : child ? `<span class="branch" aria-hidden="true"></span>${taskGrip(task)}` :
        `${taskGrip(task)}
        <button class="sub-toggle" data-action="subtasks" data-id="${task.id}" aria-expanded="${open}" aria-label="${label}" title="${label}">${icon('right')}</button>`;
    const owner = ownerOf(task);
    const initials = owner === owners[0] ? '+' : owner.split(' ').filter(part=>!part.startsWith('(#')).slice(0,2).map(part => part[0]).join('');
    const row = `<tr class="task-row${child ? ' sub-row' : ''}" draggable="false" data-node="${task.id}">
        <td><div class="task-label">${prefix}<button class="circle-check ${task.status === 'done' ? 'done' : ''}" data-action="toggle-task" data-id="${task.id}" aria-label="${task.status === 'done' ? 'Reopen' : 'Complete'} ${esc(task.name)}">${task.status === 'done' ? icon('check') : ''}</button>
        ${view === 'mine' ? assignmentLabel(task) : taskName(task)}
        ${subtasks.length ? `<button class="sub-count" data-id="${task.id}" data-action="subtasks" aria-expanded="${open}" title="${label}" aria-label="${label}, ${done} of ${subtasks.length} complete">${done}/${subtasks.length}</button>` : ''}</div></td>
        <td><div class="owner-cell" title="${esc(owner)}"><span class="avatar owner-${owners.indexOf(owner)}">${esc(initials)}</span>${cellSelect(task,'owner',owners.map(name => [name,name]),'Owner',owner)}</div></td>
        <td class="color-cell ${task.status}">${cellSelect(task,'status',Object.entries(statuses),'Status',task.status)}</td>
        <td><input type="date" aria-label="Due date for ${esc(task.name)}" data-edit="due" data-id="${task.id}" value="${esc(task.due)}"></td>
        <td class="priority-cell ${task.priority.toLowerCase()}">${cellSelect(task,'priority',priorities.map(name => [name,name]),'Priority',task.priority)}</td>
        <td>${button('Options for ' + task.name,'options',{id:task.id,glyph:'more',only:true})}</td></tr>`;
    if (view === 'mine' || child || !open) return row;
    return row + subtasks.filter(showSubtask).map(taskRow).join('') + `
        <tr class="sub-entry"><td colspan="6">
            <form class="quick-row inline-sub" data-parent="${task.id}">
                <span class="branch" aria-hidden="true"></span>${icon('plus')}
                <input placeholder="Add subtask" aria-label="Add subtask to ${esc(task.name)}" maxlength="100" autocomplete="off" value="${esc(subtaskDrafts.get(task.id))}">
                <button class="plain">Add</button>
            </form>
        </td></tr>`;
}
function toggleSubtasks(task, adding = false) {
    const open = adding || !expandedTasks.has(task.id);
    if (open) expandedTasks.add(task.id);
    else expandedTasks.delete(task.id);
    renderMain(get(selected));
    const input = $('.inline-sub[data-parent="' + task.id + '"] input');
    if (open && (adding || !children(task.id,['subtask']).length)) input.focus();
    else $('.sub-toggle[data-id="' + task.id + '"]').focus({preventScroll:true});
}
function taskTable(tasks,group) {
    return `<div class="table" tabindex="0" role="region" aria-label="Scrollable task list"><table>
        <thead><tr><th>Task</th><th>Owner</th><th>Status</th><th>Due date</th><th>Priority</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>${tasks.map(taskRow).join('')}</tbody></table>
        ${group ? `<form class="quick-row" data-parent="${group.id}">${icon('plus')}<input aria-label="Quick add to ${esc(group.name)}" placeholder="Add task" maxlength="100" required><button class="plain">Add</button></form>` : ''}</div>`;
}
function boardView(tasks,item) {
    return `<div class="board">${Object.entries(statuses).map(([status,label]) => {
        const list = tasks.filter((task) => task.status === status);
        return `<section class="lane" data-lane="${status}" aria-label="${label}"><h3><span>${label}</span><span>${list.length}</span></h3>${list.map((task) => `<div class="card-task" draggable="true" data-node="${task.id}" data-drop="${task.id}">${taskName(task)}<div class="card-meta">${esc(task.priority || 'Normal')} · ${task.due ? prettyDate(task.due) : 'No due date'}</div>${button('Options for ' + task.name,'options',{id:task.id,glyph:'more',only:true})}</div>`).join('')}${button('Add task to ' + label,'lane-create',{id:item.id + ':' + status,glyph:'plus',only:true})}</section>`;
    }).join('')}</div>`;
}
function calendarView(tasks) {
    const year = month.getFullYear();
    const index = month.getMonth();
    const start = (new Date(year,index,1).getDay() + 6) % 7;
    const count = new Date(year,index + 1,0).getDate();
    return `<div class="calendar" tabindex="0" role="region" aria-label="Scrollable task calendar"><div class="calendar-head">${button('Previous month','month',{id:'-1',glyph:'left',only:true})}<strong>${month.toLocaleDateString('en',{month:'long',year:'numeric'})}</strong>${button('Next month','month',{id:'1',glyph:'right',only:true})}</div><div class="calendar-grid">
    ${['Mon','Tue','Wed','Thu','Fri','Sat','Sun'].map((day) => `<div class="day label">${day}</div>`).join('')}
    ${Array.from({length:Math.ceil((start+count)/7)*7},(_, cell) => {
        const day = cell - start + 1;
        if (day < 1 || day > count) return '<div class="day"></div>';
        const key = dateStamp(new Date(year,index,day));
        return `<div class="day">${day}${tasks.filter((task) => task.due === key).map((task) => taskName(task)).join('')}</div>`;
    }).join('')}</div></div>`;
}
function timelineView(tasks) {
    return `<div class="timeline">${[...tasks].sort((a,b) => (a.due || '9999').localeCompare(b.due || '9999')).map((task) => `<div class="timeline-entry"><time ${task.due ? `datetime="${esc(task.due)}"` : ''}>${task.due ? prettyDate(task.due) : 'Unscheduled'}</time>${statusChip(task)}${taskName(task)}</div>`).join('')}</div>`;
}
const drawer = $('#task-drawer');
let openId;
let drawerTab = 'Updates';
const drafts = new Map();
const subtaskDrafts = new Map();
const isTask = item => ['task','subtask'].includes(item?.type);
const taskFields = {name:'Title',status:'Status',owner:'Owner',due:'Due date',priority:'Priority',parent:'Location',description:'Description'};
function snapshotTasks() {
    return new Map(records.filter(isTask).map(item => [item.id,{...item}]));
}
let previousTasks = snapshotTasks();
function logChanges() {
    for (const task of records.filter(isTask)) {
        const previous = previousTasks.get(task.id);
        if (!previous) {
            task.activity ||= [];
            logEvent(task,'Task created');
            continue;
        }
        for (const [key,label] of Object.entries(taskFields)) {
            if (key==='status' && previous.status!==task.status) task.completedAt = task.status==='done' ? Date.now() : null;
            if ((previous[key] || '') === (task[key] || '')) continue;
            const value = key === 'parent' ? get(task.parent)?.name : key === 'status' ? statuses[task.status] : task[key];
            logEvent(task,key === 'description' ? 'Description edited' : label + (value ? ' changed to ' + value : ' cleared'));
        }
    }
    previousTasks = snapshotTasks();
}
function logEvent(task,text) {
    task.activity = [{text,at:Date.now()},...(task.activity || [])].slice(0,250);
}
function when(at) {
    return new Date(at).toLocaleString('en',{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'});
}
function openTask(item) {
    const path = lineage(item);
    if (!classic && view !== 'mine' && (!path.some(node => node.id === selected) || isTask(get(selected)))) {
        select(path.filter(node => !isTask(node)).at(-1).id);
    }
    openId = item.id;
    drawerTab = 'Updates';
    history.replaceState(null,'','#' + openId);
    renderDrawer();
    if (!drawer.open) drawer.showModal();
    drawer.querySelector('[data-action="close-task"]').focus({preventScroll:true});
    drawer.scrollTop = 0;
}
function closeTask() {
    const task = get(openId);
    if (!openId) return;
    openId = null;
    drawer.close();
    history.replaceState(null,'',view === 'mine' ? '#my-tasks' : selected ? '#' + selected + (view === 'dashboard' ? '/dashboard' : '') : location.pathname);
    document.querySelectorAll('.selected-task').forEach(row => row.classList.remove('selected-task'));
    const parent = view !== 'mine' && task?.type === 'subtask' ? task.parent : task?.id;
    document.querySelector('#main [data-action="select"][data-id="' + parent + '"]')?.focus({preventScroll:true});
}
drawer.addEventListener('cancel',event => { event.preventDefault(); closeTask(); });
drawer.addEventListener('click',event => {
    if (event.target === drawer && event.clientX < drawer.getBoundingClientRect().left) closeTask();
});
function renderDrawer() {
    const task = get(openId);
    if (!openId) return;
    if (!isVisible(task)) return closeTask();
    const parent = get(task.parent);
    const root = view !== 'mine' && task.type === 'subtask' ? parent : task;
    const subtasks = children(task.id,['subtask']);
    const tabs = ['Updates','Files','Activity'];
    document.querySelectorAll('.selected-task').forEach(row => row.classList.remove('selected-task'));
    const source = document.querySelector('#main [data-action="select"][data-id="' + root.id + '"]');
    (source?.closest('.task-row,.card-task,.timeline-entry') || source)?.classList.add('selected-task');
    drawer.innerHTML = `<header class="drawer-head">
        <div class="drawer-actions">${button('Close task','close-task',{only:true,glyph:'close'})}
        <span class="drawer-path">${esc(context(isTask(parent) ? get(parent.parent) : parent))}</span>
        ${button('Move','move',{id:task.id,glyph:'move'})}
        ${button('Task options','options',{id:task.id,only:true,glyph:'more'})}</div>
        ${isTask(parent) ? `<button class="parent-link" aria-label="Back to parent task" data-action="select" data-id="${parent.id}">${icon('left')} <span>Parent task</span> ${esc(parent.name)}</button>` : ''}
        <div class="drawer-title"><h2 id="task-heading" class="${task.status === 'done' ? 'completed-name' : ''}">${esc(task.name)}</h2>${button('Edit details','rename',{id:task.id,glyph:'settings',only:true})}</div>
        ${task.description ? `<p>${esc(task.description)}</p>` : ''}
    </header>
    <div class="drawer-body">
        <div class="properties">
            ${field('Status',cellSelect(task,'status',Object.entries(statuses),'Status',task.status))}
            ${field('Owner',cellSelect(task,'owner',owners.map(name=>[name,name]),'Owner',ownerOf(task)))}
            ${field('Priority',cellSelect(task,'priority',priorities.map(name=>[name,name]),'Priority',task.priority))}
            ${field('Due date',`<input type="date" data-edit="due" data-id="${task.id}" value="${esc(task.due)}">`)}
        </div>
        ${task.type === 'task' ? `<section class="steps"><div class="section-title"><h3>Subtasks <small>${subtasks.filter(node => node.status === 'done').length}/${subtasks.length}</small></h3></div>
            ${subtasks.filter(showSubtask).map(node => `<div class="step" data-node="${node.id}">${taskGrip(node)}<button class="circle-check ${node.status === 'done' ? 'done' : ''}" data-action="toggle-task" data-id="${node.id}" aria-label="Toggle ${esc(node.name)}">${node.status === 'done' ? icon('check') : ''}</button>
            <div class="step-info">${taskName(node,'')}<span>${esc(ownerOf(node))} · ${prettyDate(node.due) || 'No due date'}</span></div>${statusChip(node)}${button('Options for '+node.name,'options',{id:node.id,only:true,glyph:'more'})}</div>`).join('')}
            <form id="add-subtask">
                ${icon('plus')}
                <input name="name" aria-label="Add subtask" placeholder="Add a subtask…" value="${esc(subtaskDrafts.get(task.id))}" maxlength="100" autocomplete="off" enterkeyhint="done">
                <button class="plain" type="submit">Add</button>
            </form></section>` : ''}
        <div class="views drawer-tabs">${tabs.map(tab=>button(tab,'drawer-tab',{id:tab,pressed:drawerTab === tab})).join('')}</div>
        ${drawerContent(task)}
        <div role="status" id="drawer-message"></div>
    </div>`;
}
async function loadFiles(task,file) {
    const box = drawer.querySelector('#file-list');
    if (!box) return;
    const id = task.type === 'task' ? task.taskId : get(task.parent).taskId;
    const body = file ? new FormData() : undefined;
    if (file) body.append('attachments[]',file);
    try {
        const response = await fetch('/admin/tasks/workspace/'+id+'/files',{
            method:file?'POST':'GET',body,headers:{Accept:'application/json','X-CSRF-TOKEN':live.csrf}
        });
        if (!response.ok) throw new Error();
        const files = await response.json();
        box.innerHTML = files.map(f=>`<a class="event" target="_blank" rel="noopener" href="${esc(f.url)}">${esc(f.name)}</a>`).join('') || 'No files attached.';
    } catch { box.textContent = file ? 'Could not upload file. Check the format and size.' : 'Could not load files.'; }
}
drawer.addEventListener('change',e=>{
    if (e.target.id==='attach-file' && e.target.files.length) loadFiles(get(openId),e.target.files[0]);
});
function drawerContent(task) {
    if (drawerTab === 'Files') {
        queueMicrotask(()=>loadFiles(task));
        return `<label class="file-picker">${icon('plus')} Attach a file<input type="file" class="sr-only" id="attach-file"></label>
            <p class="hint">Files are shared with the main task in Classic.</p><div id="file-list">Loading files…</div>`;
    }
    if (drawerTab === 'Activity') {
        return (task.activity || []).map(entry => `<div class="event"><small>${when(entry.at)}</small>${esc(entry.text)}</div>`).join('') || '<p class="hint">Changes to this task will appear here.</p>';
    }
    return `<form id="update-form"><textarea aria-label="Write an update" placeholder="Write an update…" rows="3" maxlength="4000" required>${esc(drafts.get(task.id))}</textarea><button class="button primary">Post update</button></form>
    ${(task.updates || []).map(update=>`<article class="update"><span class="avatar owner-${owners.indexOf(update.author || live.me)}">${esc((update.author || live.me).split(' ').map(part=>part[0]).join(''))}</span><div><strong>${esc(update.author || live.me)}</strong><small>${when(update.at)}</small><p>${esc(update.text)}</p></div></article>`).join('')}`;
}
function addSubtask(task,name) {
    records.push({id:crypto.randomUUID(),type:'subtask',parent:task.id,name,status:'todo',priority:'Normal',due:''});
    subtaskDrafts.delete(task.id);
    logEvent(task,'Added subtask ' + name);
    persist('Subtask added');
}
drawer.addEventListener('input',event => {
    if (event.target.matches('#add-subtask input')) subtaskDrafts.set(openId,event.target.value);
    if (event.target.matches('textarea')) drafts.set(openId,event.target.value);
});
drawer.addEventListener('submit',event => {
    event.preventDefault();
    const task = get(openId);
    if (event.target.id === 'add-subtask') {
        const input = event.target.elements.name;
        const name = input.value.trim();
        if (!name) return input.focus();
        addSubtask(task,name);
        $('#add-subtask input').focus();
        return;
    }
    const text = event.target.querySelector('textarea').value.trim();
    if (!text) return;
    task.updates = [{text,author:live.me,at:Date.now()},...(task.updates || [])];
    logEvent(task,'Posted an update');
    drafts.delete(openId);
    persist('Update posted');
});
function render() {
    const item = get(selected);
    renderTop(item);
    renderSidebar(item);
    renderMain(item);
    renderDrawer();
}
function select(id, {keepNav = false,mode = 'list'} = {}) {
    if (id && !isVisible(get(id))) return;
    if (isTask(get(id))) return openTask(get(id));
    if (openId) closeTask();
    selected = id;
    for (const parent of lineage(get(id)).slice(0,-1)) expanded.add(parent.id);
    if (!keepNav && narrowViewport.matches) collapsed = true;
    view = mode;
    query = '';
    filter = 'all';
    history.replaceState(null,'',mode === 'mine' ? '#my-tasks' : id ? '#' + id + (mode === 'dashboard' ? '/dashboard' : '') : location.pathname);
    render();
    window.scrollTo(0,0);
    $('#main').focus({preventScroll:true});
}
const dialog = $('#dialog');
let submitForm;
function welcomeWorkspace(saved) {
    showDialog('Welcome to Workspace',`
        <div class="welcome-content">
            <p>Workspace shares your tasks with Classic and brings your projects, subtasks and dashboards together. Open <b>My Tasks</b> to see everything assigned to you.</p>
            <div class="welcome-preview" aria-hidden="true">
                <div>${icon('layers')} Projects<span></span><span></span><span></span></div>
                <div><b>My Tasks</b>
                    <span>Review applications<i>In review</i></span>
                    <span>Confirm dates<i>In progress</i></span>
                    <span>Send invitations<i>Done</i></span>
                </div>
            </div>
            <div class="welcome-saved">${icon(saved ? 'check' : 'settings')}<span>${saved ? 'Workspace is now your default for All Tasks.' : 'Browser storage is unavailable. Your choice applies to this session.'}</span></div>
            <p>Switch back anytime with <b>Classic</b> beside All Tasks.</p>
            <div class="dialog-actions">${button('Back to Classic','layout',{id:'classic'})}${button('Got it','close',{style:'primary'})}</div>
        </div>`);
    dialog.querySelector('.primary').focus();
}
function showDialog(title, body, {save, onSave} = {}) {
    submitForm = onSave;
    dialog.innerHTML = `<form id="dialog-form"><div class="dialog-head"><h2 id="dialog-title">${esc(title)}</h2>${button('Close dialog','close',{glyph:'close',only:true})}</div>${body}
    <p id="form-error" class="form-error" role="alert" hidden></p>${save ? `<div class="dialog-actions">${button('Cancel','close',{style:'outline'})}<button class="button primary" type="submit">${esc(save)}</button></div>` : ''}</form>`;
    if (!dialog.open) dialog.showModal();
    (dialog.querySelector('[autofocus]') || dialog.querySelector('input, select, textarea') || dialog.querySelector('button'))?.focus();
}
dialog.addEventListener('submit', (event) => {
    event.preventDefault();
    try {
        submitForm?.(new FormData(event.target));
    } catch (error) {
        const output = $('#form-error');
        output.textContent = error.message;
        output.hidden = false;
    }
});
const field = (label, control) => `<label class="field"><span>${label}</span>${control}</label>`;
const options = (entries, value) => entries.map(([key,label]) => `<option value="${esc(key)}" ${key === value ? 'selected' : ''}>${esc(label)}</option>`).join('');
const slug = (value) => String(value).normalize('NFKD').replace(/[\u0300-\u036f]/g,'').toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'').slice(0,63).replace(/-$/,'');
function domainField(value) {
    return `${field('Subdomain label', `<input id="domain-label-input" name="domain" value="${esc(value)}" maxlength="63" placeholder="e.g. student-onboarding" autocomplete="off">`)}
    <div class="dialog-actions"><span class="hint" id="domain-preview">${value ? esc(value + '.luvep.com') : 'No subdomain assigned'}</span>${button('Generate label','generate',{style:'outline'})}</div>`;
}
function domainValue(data, id) {
    const value = String(data.get('domain') || '').trim().toLowerCase();
    if (!value) return '';
    if (!/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(value)) throw new Error('Use up to 63 lowercase letters, numbers or hyphens. Start and end with a letter or number.');
    if (records.some((entry) => entry.domain === value && entry.id !== id)) throw new Error('That subdomain is already reserved in this workspace.');
    return value;
}
function domainSettings(item) {
    showDialog('Subdomain settings', `<p class="dialog-copy">${esc(context(item))}</p>${domainField(item.domain)}
    ${field('Preview status',`<select name="domainStatus">${options([['pending','Pending'],['active','Active']],item.domainStatus || 'pending')}</select>`)}
    <p class="hint">Preview statuses simulate provisioning. This form does not create DNS records.</p>
    ${item.domain ? button('Copy current address','copy',{id:item.id,glyph:'copy',style:'outline'}) : ''}`, {
        save:'Save subdomain',
        onSave(data) {
            const domain = domainValue(data,item.id);
            item.domain = domain;
            item.domainStatus = domain ? data.get('domainStatus') : 'unconfigured';
            dialog.close();
            persist('Subdomain settings saved');
        },
    });
    dialog.dataset.generateFrom = item.name;
}
function eligibleParents(type, item) {
    return records.filter((entry) => isVisible(entry) && parentKinds[type].includes(entry.type)
        && (!item || !lineage(entry).some((ancestor) => ancestor.id === item.id)));
}
function editor(type, parent, item = null, initialStatus = 'todo') {
    const task = ['task','subtask'].includes(type);
    const candidates = item ? [] : eligibleParents(type);
    const domain = type === 'project' && !item;
    if (!item && type !== 'company' && !candidates.length) {
        showDialog('Create ' + kind[type].toLowerCase(), `<p class="dialog-copy">Create a ${parentKinds[type][0]} first, then add this ${type} inside it.</p>`);
        return;
    }
    showDialog(item ? 'Edit ' + kind[type].toLowerCase() : 'New ' + kind[type].toLowerCase(),
        `${field('Name',`<input name="name" value="${esc(item?.name)}" required maxlength="200" autofocus>`)}
        ${!item && candidates.length ? field('Parent',`<select name="parent" required>${options(candidates.map((entry) => [entry.id,context(entry)]),parent?.id)}</select>`) : ''}
        ${field('Description',`<textarea name="description" rows="3" maxlength="2000">${esc(item?.description)}</textarea>`)}
        ${task ? field('Owner',`<select name="owner">${options(owners.map(name => [name,name]),item ? ownerOf(item) : owners[0])}</select>`) + field('Status',`<select name="status">${options(Object.entries(statuses),item?.status || initialStatus)}</select>`) + field('Priority',`<select name="priority">${options(priorities.map((value) => [value,value]),item?.priority || 'Normal')}</select>`) + field('Due date',`<input name="due" type="date" value="${esc(item?.due)}">`) : ''}
        ${domain ? domainField('') : ''}`, {
            save:item ? 'Save changes' : 'Create ' + type,
            onSave(data) {
                const name = data.get('name').trim();
                if (!name) throw new Error('Enter a name.');
                const domainLabel = domain ? domainValue(data) : '';
                const node = item || {id:crypto.randomUUID(), type, parent:data.get('parent') || undefined};
                Object.assign(node,{name,description:data.get('description').trim()});
                if (task) Object.assign(node,{owner:data.get('owner'),status:data.get('status'),priority:data.get('priority'),due:data.get('due')});
                if (domain) Object.assign(node,{domain:domainLabel,domainStatus:domainLabel ? 'pending' : 'unconfigured'});
                if (!item) records.push(node);
                dialog.close();
                if (!item) {
                    expanded.add(node.id);
                    if (type === 'task' && lineage(get(node.parent)).some(entry => entry.id === selected)) {
                        foldedGroups.delete(node.parent);
                        filter = 'all';
                        query = '';
                    } else if (type === 'subtask' || type === 'task') select(node.parent,{keepNav:true});
                    else select(node.id,{keepNav:true});
                }
                persist(item ? 'Changes saved' : kind[type] + ' created');
            },
        });
    dialog.dataset.generateFrom = '';
}
function menu(item, point) {
    const items = [
        ...childrenKinds[item.type].map((type) => ['New ' + type,'create-' + type,'plus']),
        ['Rename or edit','rename','settings'],
        ...(item.type === 'project' ? [['Subdomain settings','domain','settings']] : []),
        ...(item.type === 'company' ? [] : [['Move','move','move']]),
        ['Duplicate','duplicate','copy'], ['Archive','archive','archive'],
    ];
    const actions = `<div class="menu-options">${items.map(([label,action,glyph]) => button(label,action,{id:item.id,glyph})).join('')}</div>`;
    if (!point || !contextMenu.showPopover) {
        showDialog(item.name,`<p class="dialog-copy">${esc(context(item))}</p>${actions}`);
        return;
    }
    contextMenu.innerHTML = `<strong>${esc(item.name)}</strong>${actions}`;
    contextMenu.showPopover();
    contextMenu.style.left = Math.max(8, Math.min(point.x, innerWidth-contextMenu.offsetWidth-8)) + 'px';
    contextMenu.style.top = Math.max(8, Math.min(point.y, innerHeight-contextMenu.offsetHeight-8)) + 'px';
    contextMenu.querySelector('button').focus({preventScroll:true});
}
const contextMenu = $('#context-menu');
contextMenu.addEventListener('click', event => {
    if (event.target.closest('button')) contextMenu.hidePopover();
});
$('#main').addEventListener('contextmenu', event => {
    const row = event.target.closest('.task-row');
    if (!row || event.target.closest('input,select')) return;
    event.preventDefault();
    menu(get(row.dataset.node),{x:event.clientX,y:event.clientY});
});
$('#sidebar').addEventListener('contextmenu', event => {
    const row = event.target.closest('.tree-row, .company-list [data-drop], .company-picker summary');
    if (!row) return;
    const item = get(row.dataset.node || row.dataset.drop || $('.overview .item')?.dataset.id);
    if (!item) return;
    event.preventDefault();
    const rect = row.getBoundingClientRect();
    $('.company-picker').open = false;
    menu(item, event.clientX || event.clientY ? {x:event.clientX,y:event.clientY} : {x:rect.left+30,y:rect.bottom});
});
function taskGrip(task) {
    return `<button type="button" class="task-grip ${task.type === 'subtask' ? 'sub-grip' : 'main-grip'}"  data-id="${task.id}" aria-label="Move ${esc(task.name)}" title="Drag to reorder or move · ↑ ↓ to reorder · Click to choose a destination">⠿</button>`;
}
function placeTask(item,parent,anchor,after = false) {
    if (!isTask(item) || !isVisible(parent) || !parentKinds[item.type].includes(parent.type) || anchor === item) return;
    const old = get(item.parent);
    const siblings = children(parent.id,[item.type]);
    if (anchor && !siblings.includes(anchor)) return;
    const manual = item.type === 'task' && sortBy !== 'default';
    if (manual) sortTasks(siblings);
    const rest = siblings.filter(node => node !== item);
    const index = anchor ? rest.indexOf(anchor) + Number(after) : rest.length;
    if (old === parent && siblings.indexOf(item) === index) return;
    if (manual) {
        // Keep the destination's displayed order when switching to manual sorting.
        const ids = new Set(siblings.map(node => node.id));
        let i = 0;
        records = records.map(node => ids.has(node.id) ? siblings[i++] : node);
        sortBy = 'default';
    }
    records.splice(records.indexOf(item),1);
    const next = rest[index];
    records.splice(next ? records.indexOf(next) : records.length,0,item);
    item.parent = parent.id;
    if (item.type === 'task') {
        foldedGroups.delete(parent.id);
        lineage(parent).forEach(node => expanded.add(node.id));
    } else if (old !== parent) {
        logEvent(old,'Moved ' + item.name + ' to ' + parent.name);
        logEvent(parent,'Moved ' + item.name + ' from ' + old.name);
        expandedTasks.add(parent.id);
    }
    persist((old === parent ? kind[item.type] + ' reordered' : 'Moved to ' + parent.name) + (manual ? ' · Manual order' : ''));
}
document.addEventListener('keydown',event => {
    if (!event.target.matches('.task-grip') || !['ArrowUp','ArrowDown'].includes(event.key)) return;
    event.preventDefault();
    const item = get(event.target.dataset.id);
    const list = children(item.parent,[item.type]).filter(node => showSubtask(node) || node === item);
    if (item.type === 'task') sortTasks(list);
    const down = event.key === 'ArrowDown';
    const adjacent = list[list.indexOf(item) + (down ? 1 : -1)];
    if (!adjacent) return;
    placeTask(item,get(item.parent),adjacent,down);
    (drawer.open ? drawer : document).querySelector('.task-grip[data-id="' + item.id + '"]')?.focus();
});
function folderTarget(hit,y,item) {
    const row = hit?.closest('.tree-row[data-node],.company-list [data-drop]');
    if (!row) return;
    const target = get(row.dataset.drop);
    if (!target || lineage(target).includes(item)) return;
    const rect = row.getBoundingClientRect();
    const fraction = (y - rect.top) / rect.height;
    const nest = parentKinds[item.type].includes(target.type);
    if (nest && (target.type !== item.type || (fraction > .27 && fraction < .73))) {
        return {row,parent:target,style:'sub-destination'};
    }
    if (target.type !== item.type) return;
    const after = fraction >= .5;
    const branch = row.nextElementSibling;
    const edge = after && branch?.matches('.tree-nest') ? branch : row;
    return {row:edge,parent:get(target.parent),anchor:target,after,style:after ? 'insert-after' : 'insert-before'};
}
function placeFolder(item,parent,anchor,after) {
    if (!isVisible(parent) || !parentKinds[item.type].includes(parent.type) || lineage(parent).includes(item)) return;
    if (anchor && (anchor.parent !== parent.id || anchor === item)) return;
    const moved = item.parent !== parent.id;
    records.splice(records.indexOf(item),1);
    item.parent = parent.id;
    const index = anchor ? records.indexOf(anchor) + Number(after) : records.length;
    records.splice(index,0,item);
    lineage(parent).forEach(node => expanded.add(node.id));
    persist(moved ? 'Moved to ' + parent.name : kind[item.type] + ' reordered');
}
function taskTarget(x,y,item) {
    const hit = document.elementFromPoint(x,y);
    if (!isTask(item)) return folderTarget(hit,y,item);
    if (item.type === 'task') {
        const folder = hit?.closest('.tree-row[data-drop],.task-group');
        if (!folder) return;
        const parent = get(folder.dataset.drop);
        const row = hit.closest('.task-row:not(.sub-row)');
        if (!row) {
            if (hit.closest('.sub-row,.sub-entry')) return;
            return {row:folder,parent,style:'sub-destination'};
        }
        const anchor = get(row.dataset.node);
        if (anchor === item) return;
        const rect = row.getBoundingClientRect();
        const after = y >= rect.top + rect.height/2;
        return {row,parent,anchor,after,style:after ? 'insert-after' : 'insert-before'};
    }
    const row = hit?.closest('.task-row,.step,.inline-sub,#add-subtask');
    if (!row) return;
    const node = get(row.dataset.node || row.dataset.parent || openId);
    if (!node || node === item) return;
    if (node.type === 'task') return {row,parent:node,style:'sub-destination'};
    const rect = row.getBoundingClientRect();
    const after = y >= rect.top + rect.height/2;
    return {row,parent:get(node.parent),anchor:node,after,style:after ? 'insert-after' : 'insert-before'};
}
document.addEventListener('pointerdown',event => {
    const grip = event.target.closest('.task-grip,.tree .item');
    if (!grip || event.button !== 0 || !event.isPrimary) return;
    const item = get(grip.dataset.id);
    const folder = !isTask(item);
    if (folder && event.pointerType === 'touch' && !event.target.closest('svg')) return;
    const source = grip.closest('.task-row,.step,.tree-row');
    const surface = drawer.open ? drawer : document.body;
    const controller = new AbortController();
    const options = {signal:controller.signal};
    let x = event.clientX, y = event.clientY, target, ghost, frame;
    grip.setPointerCapture(event.pointerId);
    function preview() {
        const height = window.innerHeight;
        const speed = y < 60 ? -10 : y > height - 60 ? 10 : 0;
        const under = document.elementFromPoint(x,y);
        if (item.type === 'project' && under?.closest('.company-picker summary')) $('.company-picker').open = true;
        const tree = under?.closest('.tree,.company-list');
        if (tree) {
            const bounds = tree.getBoundingClientRect();
            tree.scrollBy(0,y < bounds.top+36 ? -8 : y > bounds.bottom-36 ? 8 : 0);
        } else if (speed) (drawer.open ? drawer : window).scrollBy(0,speed);
        ghost.style.left = Math.max(0,Math.min(x+14,innerWidth-ghost.offsetWidth-6)) + 'px';
        ghost.style.top = Math.max(0,Math.min(y+14,height-ghost.offsetHeight-6)) + 'px';
        const next = taskTarget(x,y,item);
        if (target?.row !== next?.row || target?.style !== next?.style) {
            target?.row.classList.remove(target.style);
            next?.row.classList.add(next.style);
        }
        target = next;
        frame = requestAnimationFrame(preview);
    }
    function finish() {
        controller.abort();
        cancelAnimationFrame(frame);
        target?.row.classList.remove(target.style);
        source.classList.remove('sub-dragging');
        ghost?.remove();
    }
    grip.addEventListener('pointermove',e => {
        if (e.pointerId !== event.pointerId) return;
        x = e.clientX;
        y = e.clientY;
        if (ghost || Math.hypot(x-event.clientX,y-event.clientY) < 5) return;
        source.classList.add('sub-dragging');
        ghost = document.createElement('div');
        ghost.className = 'sub-ghost';
        ghost.textContent = item.name;
        surface.append(ghost);
        preview();
    },options);
    grip.addEventListener('pointerup',e => {
        if (e.pointerId !== event.pointerId) return;
        const dest = ghost && taskTarget(e.clientX,e.clientY,item);
        finish();
        if (folder) {
            if (ghost) {
                grip.addEventListener('click',e => e.stopPropagation(),{once:true,signal:AbortSignal.timeout(350)});
                if (dest) placeFolder(item,dest.parent,dest.anchor,dest.after);
            }
            return;
        }
        if (dest) placeTask(item,dest.parent,dest.anchor,dest.after);
        else if (!ghost) movePicker(item);
    },options);
    grip.addEventListener('lostpointercapture',finish,options);
    window.addEventListener('blur',finish,options);
    document.addEventListener('keydown',e => {
        if (e.key === 'Escape') { e.preventDefault(); finish(); }
    },options);
});
document.addEventListener('click',event => {
    if (event.detail === 0 && event.target.matches('.task-grip')) movePicker(get(event.target.dataset.id));
});
function move(item, target) {
    if (item.type === 'subtask' && target.type === 'task' && target.id !== item.parent) {
        placeTask(item,target);
        return true;
    }
    if (!eligibleParents(item.type,item).some((parent) => parent.id === target.id) || item.parent === target.id) return false;
    item.parent = target.id;
    lineage(target).forEach((ancestor) => expanded.add(ancestor.id));
    persist(`Moved to ${target.name}`);
    return true;
}
function movePicker(item) {
    const candidates = eligibleParents(item.type,item).filter((entry) => entry.id !== item.parent);
    if (!candidates.length) {
        showDialog('Move ' + item.name,'<p class="dialog-copy">There are no other valid destinations yet.</p>');
        return;
    }
    showDialog('Move ' + item.name,field('Destination',`<select name="parent" required>${options(candidates.map((entry) => [entry.id,context(entry)]), '')}</select>`),{
        save:'Move',
        onSave(data) {
            dialog.close();
            move(item,get(data.get('parent')));
        },
    });
}
function duplicate(item) {
    const original = [item,...descendants(item.id)];
    const copies = new Map(original.map((entry) => [entry.id,crypto.randomUUID()]));
    records.push(...original.map((entry) => {
        const copy = {...entry, id:copies.get(entry.id), parent:copies.get(entry.parent) || entry.parent};
        delete copy.version;
        delete copy.taskId;
        delete copy.completedAt;
        delete copy.coOwners;
        delete copy.updates;
        if (entry.id === item.id) copy.name += ' (copy)';
        if (entry.type === 'project') Object.assign(copy,{domain:'',domainStatus:'unconfigured'});
        return copy;
    }));
    dialog.close();
    select(copies.get(item.id));
    persist(kind[item.type] + ' duplicated');
}
function archive(item) {
    showDialog('Archive ' + item.name,`<p class="dialog-copy">This item and its nested content will be hidden from Workspace for all admins. Classic records will remain available. You can restore it from Archived items.</p>`, {
        save:'Archive',
        onSave() {
            const fallback = get(item.parent);
            item.archived = true;
            dialog.close();
            if (!isVisible(get(selected))) select(isVisible(fallback) ? fallback.id : records.find((entry) => isVisible(entry) && entry.type === 'company')?.id);
            persist(kind[item.type] + ' archived');
        },
    });
}
function archives() {
    const list = records.filter((entry) => entry.archived);
    showDialog('Archived items',list.length ? `<div class="menu-options">${list.map((entry) => button('Restore ' + context(entry),'restore',{id:entry.id,glyph:'archive'})).join('')}</div>` : '<p class="dialog-copy">No archived items.</p>');
}
function quickCreate() {
    const here = get(selected);
    const path = lineage(here);
    const company = path.find((entry) => entry.type === 'company');
    const folder = [...path].reverse().find((entry) => ['project','subproject'].includes(entry.type));
    const task = path.find((entry) => entry.type === 'task');
    const actions = [['company',null],['project',company],['subproject',folder],['task',folder],['subtask',task]];
    showDialog('Create',`<div class="menu-options">${actions.map(([type,parent]) => button(kind[type],'create-' + type,{id:parent?.id,glyph:iconsFor[type]})).join('')}</div>`);
}
function search(pickTask = false, projectsOnly = false) {
    showDialog(projectsOnly ? 'Switch project' : pickTask ? 'Choose a parent task' : 'Search workspace','<label class="sr-only" for="global-search">Search companies, projects and tasks</label><input id="global-search" class="search-input" type="search" placeholder="Search companies, projects and tasks" autofocus><div class="search-results" id="search-results"></div>');
    const input = $('#global-search');
    if (projectsOnly) input.placeholder = 'Find a project or subproject';
    if (pickTask) input.placeholder = 'Find a task';
    const results = $('#search-results');
    const update = () => {
        const query = input.value.trim().toLowerCase();
        const matches = query || pickTask || projectsOnly ? records.filter((entry) =>
            (!projectsOnly || ['project','subproject'].includes(entry.type)) && (!pickTask || entry.type === 'task') && isVisible(entry) && [entry.name,entry.domain,kind[entry.type],entry.description].some((value) => value?.toLowerCase().includes(query))).slice(0,30) : [];
        results.innerHTML = matches.map((entry) => `<button class="button" data-action="${pickTask ? 'create-subtask' : 'select'}"  data-id="${entry.id}" type="button">${icon(iconsFor[entry.type])}<span>${esc(entry.name)}<small>${kind[entry.type]}${entry.parent ? ' · ' + esc(context(get(entry.parent))) : ''}</small></span></button>`).join('') || `<p class="dialog-copy">${query ? 'No matching items.' : projectsOnly ? 'Create a project first.' : pickTask ? 'Create a task first.' : 'Search by name, description or subdomain.'}</p>`;
    };
    input.addEventListener('input',update);
    input.addEventListener('keydown',(event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            results.querySelector('button')?.click();
        }
    });
    update();
}
function updateDomainPreview() {
    const value = $('#domain-label-input').value.trim();
    $('#domain-preview').textContent = value ? value + '.luvep.com' : 'No subdomain assigned';
}
async function copyAddress(item) {
    try {
        await navigator.clipboard.writeText(address(item));
        if (dialog.open) {
            const control = dialog.querySelector('[data-action="copy"]');
            if (control) control.textContent = 'Address copied';
        }
        say('Copied ' + address(item));
    } catch {
        showDialog('Copy subdomain',field('Project address',`<input readonly value="${esc(address(item))}" autofocus>`));
        dialog.querySelector('input').select();
    }
}
document.addEventListener('click', (event) => {
    const control = event.target.closest('[data-action]');
    if (!control) return;
    const {action,id} = control.dataset;
    const item = get(id);
    if (action === 'subtasks') return toggleSubtasks(item);
    if (action === 'create-subtask') {
        if (!item) return search(true);
        if (dialog.open) dialog.close();
        if (!drawer.open && $('.sub-toggle[data-id="' + id + '"]')) return toggleSubtasks(item,true);
        if (openId !== item.id) openTask(item);
        $('#add-subtask input').focus();
        return;
    }
    if (action.startsWith('create-')) {
        editor(action.slice(7),item);
        return;
    }
    switch (action) {
        case 'layout':
            if (dialog.open) dialog.close();
            if (id === 'classic') window.parent.postMessage('tasks:classic',location.origin);
            break;
        case 'mine': myScope = ''; select(id,{mode:'mine'}); break;
        case 'select': if (dialog.open) dialog.close(); select(id); break;
        case 'sidebar':
            collapsed = !collapsed;
            render();
            document.querySelector(collapsed || !narrowViewport.matches ? '#topbar [data-action="sidebar"]' : '.close-nav').focus();
            break;
        case 'expand': {
            if (expanded.has(id)) expanded.delete(id);
            else expanded.add(id);
            renderSidebar(get(selected));
            $('.toggle[data-id="' + id + '"]')?.focus();
            break;
        }
        case 'report': reportTasks(id); break;
        case 'open-dashboard': select(id,{mode:'dashboard'}); break;
        case 'period':
            period = id;
            renderMain(get(selected));
            $('[data-action="period"][aria-pressed=true]').focus({preventScroll:true});
            break;
        case 'view': view = id;
            history.replaceState(null,'','#' + selected + (view === 'dashboard' ? '/dashboard' : ''));
            renderMain(get(selected)); $('[data-action="view"][data-id="' + id + '"]')?.focus(); break;
        case 'clear-board': myScope = ''; query = ''; filter = 'all'; setHideCompleted(false); renderMain(get(selected)); break;
        case 'fold':
            if (foldedGroups.has(id)) foldedGroups.delete(id);
            else foldedGroups.add(id);
            renderMain(get(selected));
            document.querySelector('[data-action="fold"][data-id="' + id + '"]')?.focus({preventScroll:true});
            break;
        case 'month': month = new Date(month.getFullYear(),month.getMonth() + Number(id),1); renderMain(get(selected)); $('[data-action="month"][data-id="' + id + '"]')?.focus(); break;
        case 'options': menu(item); break;
        case 'quick-create': quickCreate(); break;
        case 'domain': domainSettings(item); break;
        case 'copy': copyAddress(item); break;
        case 'close': dialog.close(); break;
        case 'rename': editor(item.type,get(item.parent),item); break;
        case 'move': movePicker(item); break;
        case 'duplicate': duplicate(item); break;
        case 'archive': archive(item); break;
        case 'archives': archives(); break;
        case 'restore': {
            lineage(item).forEach((entry) => { entry.archived = false; });
            dialog.close();
            select(item.id);
            persist(kind[item.type] + ' restored');
            break;
        }
        case 'find-project': search(false,true); break;
        case 'search': search(); break;
        case 'close-task': closeTask(); break;
        case 'drawer-tab':
            drawerTab = id;
            renderDrawer();
            drawer.querySelector('[data-action="drawer-tab"][aria-pressed=true]').focus({preventScroll:true});
            break;
        case 'toggle-task': item.status = item.status === 'done' ? 'todo' : 'done'; persist(item.status === 'done' ? 'Task completed' : 'Task reopened'); break;
        case 'lane-create': { const [parent,status] = id.split(':'); editor('task',get(parent),null,status); break; }
        case 'generate': {
            const base = slug(dialog.querySelector('[name=name]')?.value || dialog.dataset.generateFrom || 'project') || 'project';
            let candidate = base;
            let suffix = 2;
            while (records.some((entry) => entry.domain === candidate)) {
                const tail = '-' + suffix++;
                candidate = base.slice(0,63-tail.length).replace(/-$/,'') + tail;
            }
            $('#domain-label-input').value = candidate;
            updateDomainPreview();
            break;
        }
    }
});
document.addEventListener('input',(event) => {
    if (event.target.matches('.inline-sub input')) subtaskDrafts.set(event.target.form.dataset.parent,event.target.value);
    if (event.target.id === 'board-query') {
        query = event.target.value;
        $('#board-results').innerHTML = view === 'mine' ? myResults() : boardResults(get(selected), descendants(selected).filter(entry => entry.type === 'task'));
    }
    if (event.target.id === 'domain-label-input') updateDomainPreview();
});
document.addEventListener('change',(event) => {
    const control = event.target;
    if (control.id === 'my-company') {
        myScope = control.value;
        $('#board-results').innerHTML = myResults();
        return;
    }
    if (control.id === 'hide-completed') {
        setHideCompleted(control.checked);
        renderMain(get(selected));
        $('#hide-completed').focus({preventScroll:true});
        return;
    }
    if (control.id === 'board-sort' || control.id === 'board-filter') {
        if (control.id === 'board-sort') sortBy = control.value;
        else {
            filter = control.value;
            if (filter === 'done') setHideCompleted(false);
        }
        renderMain(get(selected));
        document.getElementById(control.id).focus({preventScroll:true});
    }
    if (control.dataset.edit) {
        const {id,edit} = control.dataset;
        get(id)[edit] = control.value;
        persist('Task updated');
        (drawer.open ? drawer : document).querySelector('[data-edit="' + edit + '"][data-id="' + id + '"]')?.focus({preventScroll:true});
    }

});
document.addEventListener('keydown',(event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        search();
    }
});
document.addEventListener('submit', event => {
    const form = event.target;
    if (!form.matches('.quick-row')) return;
    event.preventDefault();
    const name = form.querySelector('input').value.trim();
    if (!name) return;
    const parent = form.dataset.parent;
    if (form.matches('.inline-sub')) {
        addSubtask(get(parent),name);
        $('.inline-sub[data-parent="' + parent + '"] input')?.focus();
        return;
    }
    records.push({id:crypto.randomUUID(),type:'task',parent,name,status:filter === 'all' ? 'todo' : filter,priority:'Normal',due:''});
    query = '';
    persist('Task added');
    document.querySelector('.quick-row[data-parent="' + parent + '"] input')?.focus({preventScroll:true});
});
document.addEventListener('dragstart',(event) => {
    const source = event.target.closest('[data-node][draggable=true]');
    if (!source) return;
    dragged = get(source.dataset.node);
    event.dataTransfer.setData('text/plain',dragged.name);
    event.dataTransfer.effectAllowed = 'move';
});
function dropTarget(event) {
    const target = event.target.closest('[data-lane]') || event.target.closest('[data-drop]');
    if (!dragged || !target) return null;
    if (target.dataset.lane && dragged.type === 'task') return target;
    if (eligibleParents(dragged.type,dragged).some((entry) => entry.id === target.dataset.drop && entry.id !== dragged.parent)) return target;
    return null;
}
function clearDrop() {
    document.querySelectorAll('.drop').forEach((element) => element.classList.remove('drop'));
}
document.addEventListener('dragover',(event) => {
    const target = dropTarget(event);
    clearDrop();
    if (!target) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    target.classList.add('drop');
});
document.addEventListener('drop',(event) => {
    const target = dropTarget(event);
    if (!target) return;
    event.preventDefault();
    if (target.dataset.lane) {
        dragged.status = target.dataset.lane;
        persist('Status updated');
    } else move(dragged,get(target.dataset.drop));
    dragged = null;
    clearDrop();
});
document.addEventListener('dragend',() => { dragged = null; clearDrop(); });
narrowViewport.addEventListener('change', (event) => {
    collapsed = event.matches;
    render();
});
const initialItem = get(selected);
if (isTask(initialItem)) selected = lineage(initialItem).filter(node => !isTask(node)).at(-1).id;
for (const parent of lineage(get(selected))) expanded.add(parent.id);
render();
if (isTask(initialItem)) openTask(initialItem);
if (embedded && new URLSearchParams(location.search).has('welcome')) welcomeWorkspace(true);
new ResizeObserver(([entry]) => {
    document.documentElement.style.setProperty('--top-height', entry.target.offsetHeight + 'px');
}).observe($('#topbar'));

// Enhance the native editors where popovers are supported.
function openChoices(control) {
    const menu = document.createElement('div');
    if (!menu.showPopover) return;
    const key = control.dataset.edit;
    menu.popover = 'auto';
    menu.className = 'cell-choices';
    menu.setAttribute('role','group');
    menu.setAttribute('aria-label',control.getAttribute('aria-label'));
    const title = document.createElement('strong');
    title.textContent = taskFields[key];
    menu.append(title);
    const buttons = Array.from(control.options,(option,index) => {
        const choice = document.createElement('button');
        choice.type = 'button';
        choice.setAttribute('aria-pressed',String(option.selected));
        if (key === 'owner') {
            choice.innerHTML = `<span class="avatar owner-${index}">${index ? esc(option.text.split(' ').map(s=>s[0]).join('')) : '+'}</span>`;
        } else {
            choice.className = (key === 'status' ? 'color-cell ' : 'priority-cell ') + option.value.toLowerCase();
        }
        choice.append(option.text);
        if (option.selected) choice.insertAdjacentHTML('beforeend',icon('check'));
        choice.onclick = () => {
            menu.hidePopover();
            control.focus({preventScroll:true});
            if (control.value !== option.value) {
                control.value = option.value;
                control.dispatchEvent(new Event('change',{bubbles:true}));
            }
        };
        menu.append(choice);
        return choice;
    });
    const cleanup = new AbortController();
    menu.addEventListener('toggle',event=>{
        if (event.newState === 'closed') {cleanup.abort(); menu.remove();}
    });
    menu.onkeydown = event => {
        const step = {ArrowUp:-1,ArrowDown:1}[event.key];
        if (step) {
            event.preventDefault();
            buttons[(buttons.indexOf(document.activeElement)+step+buttons.length)%buttons.length].focus();
        } else if (event.key === 'Escape' || event.key === 'Tab') {
            if (event.key === 'Escape') event.preventDefault();
            menu.hidePopover();
            control.focus({preventScroll:true});
        }
    };
    (control.closest('dialog') || document.body).append(menu);
    const rect = control.getBoundingClientRect();
    menu.showPopover();
    menu.style.left = Math.max(8,Math.min(innerWidth-menu.offsetWidth-8,rect.left+(rect.width-menu.offsetWidth)/2))+'px';
    menu.style.top = Math.max(8,rect.bottom+menu.offsetHeight+16 < innerHeight ? rect.bottom+7 : rect.top-menu.offsetHeight-7)+'px';
    buttons[control.selectedIndex]?.focus({preventScroll:true});
    const dismiss = e=>{if (!e.composedPath().includes(menu) && menu.matches(':popover-open')) menu.hidePopover();};
    document.addEventListener('scroll',dismiss,{capture:true,signal:cleanup.signal});
    window.addEventListener('resize',dismiss,{signal:cleanup.signal});
}
function handleChoices(event) {
    if (!event.target.matches('select[data-edit]') || !HTMLElement.prototype.showPopover) return;
    if (event.type === 'keydown' ? ![' ','Enter','F4'].includes(event.key) : event.button !== 0) return;
    event.preventDefault();
    openChoices(event.target);
}
document.addEventListener('mousedown',e=>{ if (e.button === 0 && e.target.matches('select[data-edit]') && HTMLElement.prototype.showPopover) e.preventDefault(); });
document.addEventListener('click',handleChoices);
document.addEventListener('keydown',handleChoices);
