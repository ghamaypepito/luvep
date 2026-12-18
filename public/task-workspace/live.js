const endpoint = '/admin/tasks/workspace';
export async function connect() {
    try {
        const response = await fetch(endpoint,{headers:{Accept:'application/json'},cache:'no-store'});
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (!data.me || !Array.isArray(data.records)) throw new Error();
        return data;
    } catch {
        document.querySelector('#layout').innerHTML = '<main><h2>Workspace unavailable</h2><p>Check your session or open the original board.</p><button class="button primary">Return to Classic</button></main>';
        document.querySelector('main button').onclick = () => window.parent.postMessage('tasks:classic',location.origin);
        throw new Error('Could not load tasks');
    }
}

export function writer(data) {
    const fields = ['name','description','owner','priority','due','status'];
    let previous = new Map(data.records.map(node=>[node.id,structuredClone(node)]));
    let saving = false;
    window.addEventListener('beforeunload',event=>{
        if (saving) {event.preventDefault();event.returnValue=true;}
    });
    return async (records,success) => {
        if (saving) return;
        const changes = [];
        for (const node of records) {
            const old = previous.get(node.id);
            if (JSON.stringify(node) === JSON.stringify(old)) continue;
            changes.push({...node,fields:fields.filter(field=>node[field] !== old?.[field])});
        }
        const order = records.map(t=>t.id);
        const reordered = order.join() !== [...previous.keys()].join();
        if (!changes.length && !reordered) return;
        saving = true;
        const blocker = document.createElement('dialog');
        blocker.className = 'save-state';
        blocker.textContent = 'Saving…';
        blocker.oncancel = e => e.preventDefault();
        document.body.append(blocker);
        const focus = document.activeElement;
        const timer = setTimeout(()=>blocker.showModal(),180);
        document.body.inert = true;
        const activeDialog = document.querySelector('dialog[open]');
        if (activeDialog) activeDialog.inert = true;
        try {
            const response = await fetch(endpoint,{
                method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':data.csrf},
                body:JSON.stringify({changes,revision:data.revision,order:reordered ? order : undefined}),
                signal:AbortSignal.timeout(30000)
            });
            const result = await response.json();
            if (!response.ok || result.revision == null) throw new Error(response.status === 409 ?
                'Another edit was saved first. Reload to see the latest changes.' : response.status === 422 ? result.message : 'Unable to confirm this change. Check your session and reload.');
            data.revision = result.revision;
            for (const node of records) if (result.versions[node.id]) {
                node.version = result.versions[node.id];
                node.taskId = result.ids[node.id];
            }
            previous = new Map(records.map(node=>[node.id,structuredClone(node)]));
            blocker.remove();
            success();
        } catch (err) {
            blocker.innerHTML = '<h2>Save not confirmed</h2><p></p><button class="button primary">Reload workspace</button>';
            blocker.querySelector('p').textContent = err.message;
            blocker.querySelector('button').onclick = () => location.reload();
            if (!blocker.open) blocker.showModal();
        } finally {
            clearTimeout(timer);
            document.body.inert = false;
            if (activeDialog) activeDialog.inert = false;
            saving = false;
            if (!blocker.open) focus?.focus({preventScroll:true});
        }
    };
}
