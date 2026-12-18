import { useEffect, useRef, useState } from "react";
import axios from "axios";
import { usePage } from "@inertiajs/react";
import { Layers, List } from "lucide-react";
import TaskBoardPage from "@/components/task-board/TaskBoardPage";

function TaskLayouts({ initialLayout, children }) {
    const frame = useRef(null);
    const overlay = useRef(null);
    const [workspace, setWorkspace] = useState(initialLayout === 'workspace');
    const [welcome, setWelcome] = useState(false);
    const [busy, setBusy] = useState(false);

    async function choose(next) {
        setBusy(true);
        try {
            await axios.post('/admin/tasks/layout', {layout: next ? 'workspace' : 'classic'});
            if (!next) {
                window.location.reload();
                return;
            }
            setWelcome(true);
            setWorkspace(true);
        } catch {
            window.alert('Could not save your layout. Reload the page and try again.');
        } finally {
            setBusy(false);
        }
    }

    useEffect(() => {
        if (!workspace) return;
        const dialog = overlay.current;
        function receive(event) {
            if (event.origin !== location.origin || event.source !== frame.current?.contentWindow) return;
            if (event.data === 'tasks:classic') choose(false);
        }
        window.addEventListener('message', receive);
        dialog.showModal();
        return () => {
            window.removeEventListener('message', receive);
            dialog.close();
        };
    }, [workspace]);

    return <>
        <div className="mx-4 mb-3 inline-flex items-center gap-1 rounded-xl bg-gray-200 p-1 text-xs font-bold" role="group" aria-label="Task layout">
            <button type="button" aria-pressed={!workspace} className="flex items-center gap-2 rounded-lg bg-gray-900 px-3 py-2 text-white"><List size={15}/>Classic</button>
            <button type="button" aria-pressed={workspace} className="flex items-center gap-2 rounded-lg px-3 py-2 text-gray-700 hover:bg-white" disabled={busy} onClick={() => choose(true)}><Layers size={15}/>Workspace</button>
        </div>
        {children}
        {workspace && <dialog ref={overlay} aria-label="Workspace" onCancel={e => { e.preventDefault(); choose(false); }}
            style={{margin:0, padding:0, border:0, width:'100vw',height:'100dvh',maxWidth:'none',maxHeight:'none'}}>
            <iframe ref={frame} title="All Tasks workspace" className="h-full w-full border-0"
                src={'/task-workspace/index.html?admin=1&embedded=1' + (welcome ? '&welcome=1' : '') + '#inbox'}/>
        </dialog>}
    </>;
}

export default function AdminTasks(props) {
    const userId = usePage().props.auth?.user?.id;
    const board = <TaskBoardPage department="admin" {...props} />;
    if (!userId || !props.workspaceLayout) return board;
    return <TaskLayouts key={userId} initialLayout={props.workspaceLayout}>{board}</TaskLayouts>;
}
