import { useState } from "react";
import { ModernEducationView } from "./educationView";
import "../../../css/admin-dashboard.css";
import "../../../css/admin-workspace.css";
import "../../../css/education-portal.css";
import DashboardLayout from "./DashboardLayout";
import { usePage } from "@inertiajs/react";
import {
    LayoutDashboard, UserSquare2, Users, GraduationCap,
    LineChart, User, Bell, Tag, Star, CheckSquare, ClipboardCheck,
    Building2, Ticket, Mail,
    PenLine, Megaphone, Smartphone, MessageSquare, FileText, Award,
    Clock, BookOpen, BadgeCheck, CalendarDays,
} from "lucide-react";

export default function EducationLayout({ children }) {
    const { props } = usePage();
    const storageKey = `education-view:${props.auth?.user?.id}`;
    const [modern, setModern] = useState(() => {
        try { return localStorage.getItem(storageKey) !== "classic"; }
        catch { return true; }
    });
    function switchView() {
        setModern(!modern);
        try { localStorage.setItem(storageKey, modern ? "classic" : "modern"); }
        catch { /* Storage is optional. Keep the current page usable. */ }
    }
    const toggle = (
        <button type="button" className="edu-view-toggle" role="switch" aria-label="Classic view"
            aria-checked={!modern} onClick={switchView}>
            <span aria-hidden="true" />Classic<span className="sr-only"> view</span>
        </button>
    );
    const badges = props?.sidebarBadges?.education || {};
    const modules = props?.auth?.modules || [];

    const EDUCATION_NAV = [
        { name: "Dashboard", href: "/portal/education/dashboard", icon: <LayoutDashboard size={20} /> },

        { name: "Work", section: true },
        { name: "Assessments", href: "/portal/education/assessments", icon: <ClipboardCheck size={20} />, badge: badges.assessments, badgeTone: "warning" },
        { name: "Bookings", href: "/portal/education/booking", icon: <BookOpen size={20} />, badge: badges.bookings_new, badgeTone: "warning" },
        { name: "List of Leads", href: "/portal/education/leads", icon: <UserSquare2 size={20} />, badge: badges.new_leads_today, badgeTone: "warning" },
        { name: "Proposal & Agreements", href: "/portal/education/leads/proposals-agreements", icon: <FileText size={20} /> },
        { name: "Students",  href: "/portal/education/students",  icon: <Users size={20} /> },
        { name: "Visa Application Process", href: "/portal/education/visa-application-process", icon: <BookOpen size={20} /> },
        { name: "Offers of Place", href: "/portal/education/offers-of-place", icon: <FileText size={20} /> },
        { name: "Intake Monitoring", href: "/portal/education/students/intake-monitoring", icon: <CalendarDays size={20} /> },
        // Restricted module — only shows when granted (e.g. to Dinah). Two
        // parts, each its own grantable feature.
        ...((modules.includes("program_verification.proposal") || modules.includes("program_verification.consultancy"))
            ? [{
                name: "Verification",
                icon: <BadgeCheck size={20} />,
                children: [
                    ...(modules.includes("program_verification.proposal")
                        ? [{ name: "Proposal", href: "/program-verification", icon: <FileText size={16} /> }] : []),
                    ...(modules.includes("program_verification.consultancy")
                        ? [{ name: "Consultancy Agreement", href: "/consultancy-verification", icon: <ClipboardCheck size={16} /> }] : []),
                ],
            }]
            : []),
        { name: "Task Board", href: "/portal/education/tasks", icon: <CheckSquare size={20} />, badge: badges.tasks_open, badgeTone: badges.tasks_overdue > 0 ? "danger" : "default" },

        ...(modules.includes("agents") ? [{ name: "Partner Activity Tracker", href: "/portal/education/partner-tracker", icon: <Users size={20} /> }] : []),
        { name: "Setup", section: true },
        {
            name: "Emails",
            icon: <Mail size={20} />,
            children: [
                { name: "Templates", href: "/portal/education/email-templates", icon: <PenLine size={16} /> },
                { name: "Event follow-up", href: "/portal/education/email-series", icon: <CalendarDays size={16} /> },
                { name: "Compose", href: "/portal/education/compose", icon: <Mail size={16} /> },
                { name: "Bulk Mail", href: "/portal/education/bulk-email",      icon: <Megaphone size={16} /> },
                { name: "SMS",       href: "/portal/education/sms",             icon: <Smartphone size={16} /> },
                { name: "Replies",   href: "/portal/education/email/replies",   icon: <MessageSquare size={16} /> },
            ],
        },
        { name: "Reports",       href: "/portal/education/reports", icon: <LineChart size={20} /> },
        { name: "Programs",      href: "/portal/education/programs", icon: <GraduationCap size={20} /> },
        { name: "Schools",       href: "/portal/education/schools",  icon: <Building2 size={20} /> },
        // Public-facing showcase content — testimonials, success stories, campaigns.
        {
            name: "Marketing",
            icon: <Megaphone size={20} />,
            badge: badges.user_reviews_new,
            badgeTone: "warning",
            children: [
                { name: "User Reviews",  href: "/admin/user-reviews",  icon: <Star size={16} />, badge: badges.user_reviews_new, badgeTone: "warning" },
                { name: "Visa Approved", href: "/admin/visa-approvals", icon: <Award size={16} /> },
                { name: "Promotions",    href: "/admin/promos",         icon: <Tag size={16} /> },
            ],
        },

        { name: "Account", section: true },
        { name: "Daily Time Record", href: "/portal/education/dtr", icon: <Clock size={20} /> },
        { name: "My Tickets",    href: "/portal/tickets",                icon: <Ticket size={20} /> },
        { name: "Notifications", href: "/portal/education/notifications", icon: <Bell size={20} />, badge: badges.notifications_unread, badgeTone: "warning" },
        { name: "My Profile",    href: "/portal/education/profile",       icon: <User size={20} /> },
    ];

    return (
        <ModernEducationView.Provider value={modern}>
            <DashboardLayout brand="EP." subtitle="Education Portal" accent="bg-[#14532d]"
                nav={EDUCATION_NAV} educationView={{ modern, toggle }}>
                {children}
            </DashboardLayout>
        </ModernEducationView.Provider>
    );
}
