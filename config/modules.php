<?php

return [
    'school_agreement_accounts' => [
        'eireen@dimmigration.co',
        'dinah@luvep.com',
        'dev@dimmigration.co',
    ],

    'accommodation_finance_accounts' => [
        'exaltinfo@luvep.com',
        'alane@ferdzservices.com',
        'janille@janilles.me',
        'dev@dimmigration.co',
        'dinah@luvep.com',
        'support@luvep.com',
        'digital@luvep.com',
    ],

    /*
    |--------------------------------------------------------------------------
    | Restricted modules
    |--------------------------------------------------------------------------
    |
    | Modules listed here are HIDDEN by default and must be granted per-user by
    | a super admin from Module Management. Super admins always see them.
    |
    | Every module that already exists in the app is GRANDFATHERED — it is NOT
    | listed here, so it stays visible exactly as it is today (role-based). Only
    | add a module here when it should ship hidden-by-default until granted.
    |
    | Keyed by a stable module key (used on the users.module_permissions array
    | and on the frontend nav item's `module` field).
    |
    | A module may expose `features` — grantable SUB-PARTS. A grant may then be
    | the whole module key (`dtr`, implies every feature) or a dotted feature
    | key (`dtr.reports`). `admin_default: true` marks a module admins + super
    | admins always see (it was historically an admin surface); such a module is
    | additionally grantable to non-admin staff. Without it, only super admins
    | see the module until granted.
    |
    */
    'restricted' => [
        'finance_invoice_draft_removal' => [
            'label' => 'Finance invoice draft removal',
            'description' => 'Delete individual unsent case invoice drafts from Finance. Requires Finance access.',
        ],
        'case_name_correction' => [
            'label' => 'Name Correction — Immigration',
            'description' => 'Allow an individually authorized Immigration manager to correct applicant and dependant names. No case archiving, role changes or other Admin access.',
            'admin_default' => true,
        ],
        'marketing_portal' => [
            'label' => 'Marketing portal',
            'description' => 'Open the Marketing dashboard as an administrator with Social & Marketing access. Publishing permissions are managed separately.',
        ],
        'social_marketing' => [
            'label' => 'Social & Marketing — Digital team',
            'description' => 'Create social drafts, use Content Planner and access the private Social Drive. Admins can approve social posts. Publishing requires the separate Social Post Publishing permission.',
            'admin_default' => true,
        ],
        'social_publishing' => [
            'label' => 'Social Post Publishing',
            'description' => 'Send only the current approved social post version to GHL. Requires Social & Marketing access; does not grant approval or connection settings.',
        ],
        'article_approval' => [
            'label' => 'Article Approval',
            'description' => 'Approve submitted article revisions in the Content Calendar. Requires Social & Marketing access and is separate from Article Publishing.',
        ],
        'article_publishing' => [
            'label' => 'Article Publishing',
            'description' => 'Publish approved article revisions from the Content Calendar. Requires Social & Marketing access.',
        ],
        'client_pathways' => [
            'label' => 'Add client pathways',
            'description' => 'Allow lead-handling staff to add Student, Immigration, English or Accommodation pathways from List of Leads. Does not grant access to other department portals.',
            'admin_default' => true,
        ],
        'hr' => [
            'label' => 'Human Resources',
            'description' => 'Private employee services. Sensitive features require explicit individual grants.',
            'features' => array_combine(config('hr.abilities'), array_map(fn ($ability) => ['label' => ucfirst(str_replace('.', ' ', $ability)), 'description' => 'Explicit HR permission'], config('hr.abilities'))),
        ],
        'agents' => [
            'admin_default' => true,
            'label' => 'Affiliate Partners',
            'description' => 'Manage Affiliate Partners, their referrals, performance, and agreements.',
        ],
        // Historically "Program Verification"; the key is kept so existing grants
        // keep working. Now a two-part "Verification" module: the Proposal queue
        // and the Consultancy Agreement queue. A whole-module grant covers both;
        // each part is also grantable on its own.
        'program_verification' => [
            'label' => 'Verification',
            'description' => 'Verify and approve study proposals and consultancy agreements before they reach the client.',
            // Admins + super admins always see it (in the admin panel); still
            // grantable to department staff (e.g. Education) via Module Management.
            'admin_default' => true,
            'features' => [
                'proposal' => [
                    'label' => 'Proposal',
                    'description' => 'Verify and approve study proposals (programmes) before they reach the client.',
                ],
                'consultancy' => [
                    'label' => 'Consultancy Agreement',
                    'description' => 'Verify and approve consultancy agreements & their fees before they reach the client.',
                ],
            ],
        ],
        'dtr' => [
            'label' => 'DTR',
            'description' => 'Daily Time Record admin — grant the whole module or specific parts.',
            'admin_default' => true,
            'features' => [
                'reports' => [
                    'label' => 'Team Daily Reports',
                    'description' => 'See who submitted their end-of-day report and read each report.',
                ],
                'manage' => [
                    'label' => 'Setup Manager',
                    'description' => 'Configure staff schedules, timezones and hours; archive staff.',
                ],
                'summary' => [
                    'label' => 'Summary / Analytics',
                    'description' => 'Team DTR summary and analytics.',
                ],
            ],
        ],
        'portal_invitation' => [
            'label' => 'Portal Invitations',
            'description' => 'Approve/reject/revoke client portal invitations and generate credentials.',
            'admin_default' => true,
        ],
        'employer_portal_invitation' => [
            'label' => 'Employer Portal Invitations',
            'description' => 'Review employer portal requests and generate employer credentials.',
            'admin_default' => false,
        ],
        // Read-only Students list inside the Agent / Sub-agent portals, scoped
        // to that portal's own referrals. Deliberately NOT admin_default: it
        // ships hidden and a super admin grants it per agent from Module
        // Management, so giving one agent visibility doesn't give it to all.
        'referral_students' => [
            'label' => 'Students (referral portals)',
            'description' => 'Let a recruiting agent or sub-agent see the students their own referrals became. Read-only — no edits, no deletes.',
        ],
        // Cases list + Case Profile inside the Agent portal, scoped to the
        // agent's OWN referrals that have become immigration cases. Unlike
        // referral_students this grants full case management (stage, documents,
        // financials, agreements) — but only over the agent's own referrals,
        // enforced row-by-row by the `case.owner` middleware, never every case.
        // Ships hidden; a super admin grants it per agent from Module Management.
        'referral_cases' => [
            'label' => 'Cases (referral portal)',
            'description' => "Manage permitted actions on the agent's own referred Immigration cases, including case edits and documents. Advice-bearing actions remain licence-gated. Department-wide Immigration portal access is separate.",
        ],
        'assigned_immigration_cases' => [
            'label' => 'Assigned Immigration cases (Agent helper)',
            'description' => 'Only explicitly helper-assigned cases: summaries, visible uploaded files and requested uploads. No finance, notes, stages, signatures or approvals. Existing referral access is separate.',
        ],
    ],

];
