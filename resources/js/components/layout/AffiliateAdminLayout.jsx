import { ArrowLeft, ChartNoAxesCombined, ClipboardList, FileSignature, Users } from 'lucide-react';
import { usePage } from '@inertiajs/react';
import AffiliateWorkspaceLayout from './AffiliateWorkspaceLayout';

const nav = [
    { name: 'Affiliate Overview', href: '/admin/agents', icon: <ChartNoAxesCombined size={19} /> },
    { name: 'Applications', href: '/admin/agents/applications', icon: <ClipboardList size={19} /> },
    { name: 'All Leads', href: '/admin/leads', icon: <Users size={19} /> },
    { name: 'Affiliate Agreements', href: '/admin/agents/agreements', icon: <FileSignature size={19} /> },
];
const footerNav = [{ name: 'Back to Admin', href: '/admin/dashboard', icon: <ArrowLeft size={18} /> }];

export default function AffiliateAdminLayout({ children }) {
    const { auth } = usePage().props;
    const admin = ['admin', 'super_admin'].includes(auth?.user?.role);
    const workspace = auth?.portals?.find(portal => portal.key === auth?.user?.role) || auth?.portals?.[0];
    const visibleNav = admin ? nav : nav.filter(item => !['Applications', 'All Leads'].includes(item.name));
    const back = admin ? footerNav : [{ name: 'Back to workspace', href: workspace?.href || '/dashboard', icon: <ArrowLeft size={18} /> }];
    return <AffiliateWorkspaceLayout nav={visibleNav} subtitle="Affiliate Partner Management" footerNav={back}>{children}</AffiliateWorkspaceLayout>;
}
