import DashboardLayout from "./DashboardLayout";
import { Clock, GraduationCap, LayoutDashboard, Languages, Users, ClipboardCheck, Ticket, Mail } from "lucide-react";

const ENGLISH_NAV = [
    { name: "Dashboard", href: "/portal/english/dashboard", icon: <LayoutDashboard size={20} /> },
    { name: "Classes", href: "/portal/english/classes", icon: <Languages size={20} /> },
    { name: "Learners", href: "/portal/english/learners", icon: <Users size={20} /> },
    { name: "Instructors", href: "/portal/english/instructors", icon: <GraduationCap size={20} /> },
    { name: "Assessments", href: "/portal/english/assessments", icon: <ClipboardCheck size={20} /> },
    { name: "Email Templates", href: "/portal/english/email-templates", icon: <Mail size={20} /> },
    { name: "Compose", href: "/portal/english/compose", icon: <Mail size={20} /> },

    { name: "Account", section: true },
    { name: "Daily Time Record", href: "/portal/english/dtr", icon: <Clock size={20} /> },
        { name: "My Tickets", href: "/portal/tickets", icon: <Ticket size={20} /> },
];

export default function EnglishLayout({ children }) {
    return (
        <DashboardLayout brand="EP." subtitle="English Portal" accent="bg-emerald-600" nav={ENGLISH_NAV}>
            {children}
        </DashboardLayout>
    );
}
