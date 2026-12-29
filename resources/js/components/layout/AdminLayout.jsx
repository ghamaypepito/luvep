import "../../../css/admin-workspace.css";
import { usePage } from "@inertiajs/react";
import DashboardLayout from "./DashboardLayout";
import {
    Home, Users, UserCog, History, Calendar as CalendarIcon, BookOpen,
    GraduationCap, Video, Globe, FileText, Star, LayoutDashboard,
    Briefcase, Languages, Building2, KeyRound, Sparkles, Tag,
    Radio, PenLine, CalendarDays, Inbox, Megaphone, BarChart3,
    CheckSquare, Clock, Crown, LifeBuoy, Mail, MessageSquare, Smartphone,
    Wallet, UserCheck, Wrench, Award, User, BadgeCheck, Send, Boxes,
} from "lucide-react";

// Super-admin-only entry — only injected when the current user holds
// the `super_admin` role. The route itself is also gated server-side
// (portal:super_admin in routes/web.php), so this filter is purely
// cosmetic — admins won't even see the link.
const SUPER_ADMIN_NAV = {
    name: "Super Dashboard",
    href: "/admin/super-dashboard",
    icon: <Crown size={20} />,
};

const ADMIN_SETTINGS_NAV = [
    { name: "User Management", href: "/admin/users", icon: <UserCog size={16} /> },
    { name: "Activity Log", href: "/admin/activity-logs", icon: <History size={16} /> },
];

const SUPER_ADMIN_SETTINGS_NAV = [
    { name: "AI Connectors", href: "/admin/ai-connectors", icon: <KeyRound size={16} /> },
    { name: "Module Management", href: "/admin/module-management", icon: <Boxes size={16} /> },
    { name: "Maintenance Mode", href: "/admin/maintenance", icon: <Wrench size={16} /> },
];

// Drop nav items gated by a restricted module the user can't see. Items with
// no `module` field are grandfathered and always shown; a group is removed if
// gating empties its children. `modules` is the granted-key list from
// auth.modules (super admins get every key).
function gateNav(items, modules) {
    return items
        .filter((it) => ! it.module || modules.includes(it.module))
        .map((it) => (it.children ? { ...it, children: gateNav(it.children, modules) } : it))
        .filter((it) => ! it.children || it.children.length > 0);
}

const ADMIN_NAV = [
    { name: "Dashboard", href: "/admin/dashboard", icon: <Home size={20} /> },
    {
        name: "Leads",
        icon: <Users size={20} />,
        children: [
            { name: "List of Leads",         href: "/admin/leads",                      icon: <Users size={16} /> },
            { name: "Document Queue",        href: "/admin/document-queue",             icon: <Inbox size={16} /> },
            { name: "Proposal & Agreements", href: "/admin/leads/proposals-agreements", icon: <FileText size={16} /> },
        ],
    },
    {
        name: "Verification",
        icon: <BadgeCheck size={20} />,
        children: [
            { name: "Proposal", href: "/program-verification", icon: <FileText size={16} />, module: "program_verification.proposal" },
            { name: "Consultancy Agreement", href: "/consultancy-verification", icon: <Wallet size={16} />, module: "program_verification.consultancy" },
            { name: "Refund requests", href: "/admin/refund-requests", icon: <Wallet size={16} /> },
        ],
    },
    { name: "Offers of Place", href: "/admin/offers-of-place", icon: <FileText size={20} /> },
    { name: "Programs", href: "/admin/programs", icon: <GraduationCap size={20} /> },
    { name: "Schools",  href: "/admin/schools",  icon: <Building2 size={20} /> },
    { name: "System Tickets", href: "/admin/system-tickets", icon: <LifeBuoy size={20} /> },
    { name: "Portal Invitations", href: "/admin/portal-invitations", icon: <KeyRound size={20} />, module: "portal_invitation" },
    {
        name: "Immigration",
        icon: <Globe size={20} />,
        children: [
            { name: "Dashboard", href: "/portal/immigration/dashboard", icon: <LayoutDashboard size={16} /> },
        ],
    },
    {
        // Cross-portal view — admin can open any role's dashboard.
        name: "Portals",
        icon: <LayoutDashboard size={20} />,
        children: [
            { name: "Sales Portal", href: "/portal/sales/dashboard", icon: <Briefcase size={16} /> },
            { name: "Education Portal", href: "/portal/education/dashboard", icon: <GraduationCap size={16} /> },
            { name: "English Portal", href: "/portal/english/dashboard", icon: <Languages size={16} /> },
            { name: "Immigration Portal", href: "/portal/immigration/dashboard", icon: <Globe size={16} /> },
            { name: "Immigration Adviser Portal", href: "/portal/immigration-adviser/dashboard", icon: <BadgeCheck size={16} /> },
            { name: "Accommodation Portal", href: "/portal/accommodation/dashboard", icon: <Building2 size={16} /> },
            { name: "Finance Portal", href: "/portal/finance/dashboard", icon: <Wallet size={16} /> },
            { name: "Affiliate Partner Portal", href: "/portal/agent/dashboard", icon: <UserCheck size={16} /> },
            { name: "Client Portal", href: "/portal/lead/dashboard", icon: <User size={16} /> },
        ],
    },

    // Restricted module — hidden unless granted (default super-admin-only).
    { name: "Affiliate Partners", href: "/admin/agents", icon: <UserCheck size={20} />, module: "agents" },
    {
        name: "Marketing",
        icon: <Megaphone size={20} />,
        children: [
            {
                name: "Marketing portal", href: "/portal/marketing/dashboard", icon: <LayoutDashboard size={20} />, module: "marketing_portal",
            },
            {
                name: "Social",
                icon: <Radio size={20} />,
                children: [
                    { name: "Compose",     href: "/social/compose",     icon: <PenLine size={16} /> },
                    { name: "Content Calendar", href: "/admin/content-calendar", icon: <CalendarIcon size={16} /> },
                    { name: "Scheduled",   href: "/social/scheduled",   icon: <CalendarDays size={16} /> },
                    { name: "Inbox",       href: "/social/inbox",       icon: <Inbox size={16} /> },
                    { name: "Ads",         href: "/social/ads",         icon: <Megaphone size={16} /> },
                    { name: "Performance", href: "/social/performance", icon: <BarChart3 size={16} /> },
                    { name: "Accounts",    href: "/social/accounts",    icon: <Users size={16} /> },
                ],
            },
            { name: "User Reviews", href: "/admin/user-reviews", icon: <Star size={20} /> },
            { name: "Video Testimonials", href: "/admin/video-testimonials", icon: <Video size={20} /> },
            { name: "Promotions", href: "/admin/promos", icon: <Tag size={20} /> },
            { name: "Facebook Live", href: "/admin/facebook-live", icon: <Video size={20} /> },
            { name: "Events", href: "/admin/events", icon: <CalendarIcon size={20} /> },
            {
                name: "Email",
                icon: <Mail size={20} />,
                children: [
                    { name: "Templates", href: "/admin/message-templates", icon: <PenLine size={16} /> },
                    { name: "Automation", href: "/admin/email-automation", icon: <Send size={16} /> },
                    { name: "Compose", href: "/admin/email/compose", icon: <Send size={16} /> },
                    { name: "Bulk Mail", href: "/admin/email/bulk", icon: <Megaphone size={16} /> },
                    { name: "SMS", href: "/admin/email/sms", icon: <Smartphone size={16} /> },
                    { name: "Replies", href: "/admin/email/replies", icon: <MessageSquare size={16} /> },
                ],
            },
        ],
    },
    { name: "Bookings", href: "/admin/booking", icon: <BookOpen size={20} /> },
    { name: "Availability", href: "/admin/availability", icon: <Clock size={20} /> },

    { name: "Visa Approved", href: "/admin/visa-approvals", icon: <Award size={20} /> },
    { name: "Daily Time Record", href: "/admin/dtr", icon: <Clock size={20} /> },
    {
        name: "Task Manager",
        icon: <CheckSquare size={20} />,
        children: [
            { name: "All Tasks", href: "/admin/tasks", icon: <CheckSquare size={16} /> },
            { name: "My Task Calendar", href: "/admin/my-task-calendar", icon: <CalendarDays size={16} /> },
        ],
    },
];

export default function AdminLayout({ children }) {
    const { props } = usePage();
    const isSuperAdmin = props?.auth?.user?.role === "super_admin";
    const modules = props?.auth?.modules || [];
    const nav = gateNav(isSuperAdmin ? [SUPER_ADMIN_NAV, ...ADMIN_NAV] : ADMIN_NAV, modules);
    const settingsNav = gateNav(
        isSuperAdmin ? [...ADMIN_SETTINGS_NAV, ...SUPER_ADMIN_SETTINGS_NAV] : ADMIN_SETTINGS_NAV,
        modules,
    );

    return (
        <DashboardLayout
            brand="EP."
            subtitle={isSuperAdmin ? "Super Admin" : "Admin Panel"}
            accent="bg-gray-900"
            nav={nav}
            settingsHref="/admin/settings"
            settingsNav={settingsNav}
        >
            {children}
        </DashboardLayout>
    );
}
