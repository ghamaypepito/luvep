<?php

// Keyed by destination. Only these server-defined links can appear in EP replies.
// Each entry contains the navigation label, common search terms and the first steps.
return [
    'common' => [
        'tasks' => ['Task Board', 'task tasks work workload priority priorities focus overdue today next assigned follow up recommendation suggest pending', 'Open your own queue. Review overdue work first, then deadlines for today. Check the latest comment before following up.'],
        'leads' => ['List of Leads', 'lead enquiry prospect', 'Search for the person before adding a lead. If they have already converted, check Students or their case instead.'],
        'reports' => ['Reports', 'report reporting analytics weekly statistics totals', 'Choose a date range, then check the period shown above the figures. Check the label on each metric before comparing totals.'],
        'assessments' => ['Assessments', 'assessment submission triage', 'Search for the applicant and review the submitted answers. Check existing links before converting a record.'],
        'compose' => ['Email → Compose', 'compose mail email recipient sent history', 'Select the recipient and template. Check the email preview, reply address and attachments before sending.'],
        'email-templates' => ['Email → Templates', 'templates template branding banner footer', 'Open a template and choose Customize email body for the layout. Preview it before saving.'],
        'dtr' => ['Daily Time Record', 'time clock break attendance dtr', 'Check your current shift and break status here before recording a change.'],
        'notifications' => ['Notifications', 'notifications alerts', 'Open an alert to check its linked record before following up.'],
        'profile' => ['My Profile', 'profile account settings', 'Open your profile to check your account details and available settings.'],
    ],
    'education' => [
        'students' => ['Students', 'student stage archive enrolment documents upload', 'Find the student by name. Open the profile for documents, or use the stage selector in the list to review the current stage.'],
        'students/intake-monitoring' => ['Intake Monitoring', 'student intake course start monitoring', 'Check the intake period and confirm the actual start date in the student record before scheduling a reminder.'],
        'leads/proposals-agreements' => ['Proposal & Agreements', 'proposal consultancy agreement verification', 'Select the lead, category and document type. Review fees and the preview before submitting for verification.'],
        'cost-breakdowns' => ['Breakdown Cost', 'breakdown estimate quotation cost costs', 'Choose the client, currency and applicant group. Check the itemized amounts and preview the separate PDF.'],
        'offers-of-place' => ['Offers of Place', 'offer offers place conditional unconditional', 'Find the student and check the school and programme against the offer.'],
        'schools' => ['Schools', 'school provider contact', 'Open the school profile to check its contacts and related programmes.'],
        'programs' => ['Programs', 'program programme course specializations', 'Search the catalogue and check the school and specialization before choosing a programme.'],
        'booking' => ['Bookings', 'bookings appointments', 'Check the appointment date and assigned staff member before following up.'],
    ],
    'immigration' => [
        'cases/engagement' => ['Case → Engagement', 'engagement agreement pack consultation oia', 'Search inside Engagement for existing packs. For a new pack, choose the case and engagement type, then check the applicants and fees in the preview.'],
        'cases/invoice' => ['Case → Invoice', 'invoice invoices payment plan', 'Find the case invoice and check its number, issue date and payment status before preparing another invoice.'],
        'documents' => ['Documents', 'documents document checklist upload supporting others', 'Find the case and check its document checklist. For uncategorized supporting files, open the case documents and look under Others.'],
        'cases/inz-forms' => ['Case → INZ Forms', 'inz forms', 'Check the applicant and visa type on the case before selecting the required form.'],
        'cases' => ['Case → List of Cases', 'case cases applicant dependants family pathway', 'Search by case reference or name. Check the applicant identity and pathway before using the case profile.'],
        'appointments' => ['Appointments', 'appointments bookings', 'Check the appointment time and adviser before following up.'],
    ],
    'admin' => [
        '/admin/system-tickets' => ['System Tickets', 'ticket tickets support bug review resolution', 'Choose a status tab and search by ticket reference. Check the latest reply, owner and blocker before deciding the next step.'],
        '/admin/system-tickets/analytics' => ['System Tickets → Analytics', 'ticket analytics trends', 'Check the reporting period and department before comparing ticket counts.'],
        '/admin/system-tickets/documentation' => ['System Tickets → Documentation', 'published documentation articles', 'Look for a published resolution before repeating an investigation.'],
        '/portal/finance/receivables' => ['Finance → Receivables', 'receivable receivables collection customer invoices', 'Find the invoice by reference and compare receipts and the balance against Receivables Aging.'],
        '/portal/finance/payables' => ['Finance → Payables', 'payable payables supplier bills expense expenses', 'Find the supplier bill by reference. Compare its balance with Payables Aging and verify the bank date before recording payment.'],
        '/portal/finance/reports' => ['Finance → Reports', 'finance aging collections financial', 'Choose the reporting period and use Collections for recorded cash movements. Check the aging views for unpaid balances.'],
        '/portal/accommodation/properties' => ['Accommodation → Properties', 'property properties rooms occupancy', 'Open the property and check room assignments against current agreements.'],
        '/portal/accommodation/forms/agreements' => ['Accommodation → Tenant agreements', 'tenant tenancy lease rental', 'Open the tenant agreement and check the property, assigned rooms and signing status.'],
        '/portal/accommodation/purchase-invoices' => ['Accommodation → Purchase invoices', 'purchase purchases receipts', 'Check the tenant and property before linking supporting receipts.'],
    ],
];
