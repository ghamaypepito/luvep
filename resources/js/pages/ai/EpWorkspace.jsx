import { Head } from '@inertiajs/react';
import ConversationPanel from '../../components/ep-agent/ConversationPanel';
import '../../../css/ep-agent.css';
export default function EpWorkspace({ ep }) {
    return <main className="ep-shell"><Head title="Ep Agent" /><header className="ep-page-heading"><div><h1>Ep Agent</h1><p>Find guidance and plan your next task.</p></div><span className="ep-status">Portal guide · Read only</span></header><ConversationPanel portal={ep.portal} portals={ep.portals} context={ep.context} initialConversationId={ep.conversation_id} /></main>;
}
