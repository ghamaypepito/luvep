// Workspace navigation is confined to the admin task screen.
const links = [
    ['Super Dashboard','super-dashboard','crown'],['Media Drive','media-drive','folder'],
    ['Dashboard','dashboard','dashboard'],['Leads','leads','people'],
    ['Document Queue','document-queue','file'],['Offers of Place','offers-of-place','file'],
    ['Portal Invitations','portal-invitations','key'],['Events','events','calendar'],
    ['Bookings','booking','book'],['Daily Time Record','dtr','clock'],
    ['Availability','availability','clock'],['Programs','programs','cap'],
    ['Schools','schools','building'],['Activity Log','activity-logs','history']
];
const paths = {
    people:'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M9 3a4 4 0 1 0 .01 8A4 4 0 0 0 9 3M17 4q6 3.5 0 7M18 15q4 0 4 6',
    crown:'m3 6 5 5 4-8 4 8 5-5-2 11H5ZM6 21h12',
    file:'M5 3h9l5 5v13H5zM14 3v6h5M9 13h6m-6 4h5',
    key:'M14 13a6 6 0 1 0-4-4l-8 8v5h5v-4h3z',
    book:'M12 5Q8 2 2 4v15q6-2 10 1 4-3 10-1V4Q16 2 12 5v15',
    clock:'M12 3a9 9 0 1 0 .01 18A9 9 0 0 0 12 3v9l4 2',
    history:'M3 10a9 9 0 1 1 1 7M3 4v6h6M12 7v5l3 2',
    cap:'M2 9l10-5 10 5-10 5zM6 11v6q6 4 12 0v-6M22 9v8',
    task:'M20 12v8H4V4h12M9 11l3 3 9-10'
};
export function adminPreview(icon,icons,classic) {
    Object.assign(icons,paths);
    const sidebar = document.querySelector('#sidebar');
    const brand = sidebar.querySelector('.brand');
    brand.querySelector('.brand-mark').remove();
    brand.querySelector('span').innerHTML = '<img src="/images/ep-logo.png" alt="EP"><small>SUPER ADMIN</small>';
    const navLink = ([name,path,glyph]) => `<a href="/admin/${path}">${icon(glyph)}${name}</a>`;
    brand.insertAdjacentHTML('afterend',`
        <a class="back-admin" href="/admin/dashboard" target="_top">${icon('left')}Back to Admin</a>
        <nav class="admin-links" aria-label="Admin menu">
            <button class="all-tasks" data-action="classic-home">${icon('task')}All Tasks ${icon('right')}</button>
            ${links.map(navLink).join('')}
        </nav>
        <div class="admin-footer"><a href="/help-center">${icon('book')}Help Center</a>${navLink(['Settings','settings','settings'])}</div>`);
    sidebar.classList.toggle('admin-mode',classic);
    const top = document.querySelector('#topbar');
    if (top.querySelector('.preview-user')) return;
    top.querySelector('.page-kind').textContent='All Tasks';
    top.querySelector('.top-left').insertAdjacentHTML('beforeend',`
        <div class="switch-nav" role="group" aria-label="Task layout">
            <button data-action="layout" data-id="classic" aria-pressed="${classic}">${icon('list')}Classic</button>
            <button data-action="layout" data-id="workspace" aria-pressed="${!classic}">${icon('layers')}Workspace</button>
        </div>`);
    top.querySelector('.top-actions').insertAdjacentHTML('beforeend','<div class="preview-user"><span>All projects<small>Admin workspace</small></span></div>');
}
