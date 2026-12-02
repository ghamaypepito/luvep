# Education queue — 2 December 2026

## Scope and evidence

Live System Tickets is authoritative. Eight active Education tickets were read, plus Education Leads request TKT-7NOA5O filed under Super_admin. User standing instructions authorize fixing, testing, reviewing, merging and deploying verified changes and recording resolutions. Do not send emails. No real client changes, role grants, signatures, consent or document approval changes are part of testing.

| Ticket | Request / acceptance |
| --- | --- |
| TKT-7QQZVL | Add optional CC to standalone Education Emails → Compose; screenshot identifies this separate surface. Existing record-level Communications CC is insufficient. Retain personalized separate messages, validation, draft errors and partner/other-portal restrictions. |
| TKT-73B5SE | Education staff must edit Education stage after Immigration endorsement; show Immigration stage alongside without editing it or repeating handoff. Shared Admin student navigation must retain this context; other portal behavior remains unchanged. |
| TKT-7NOA5O | Add Education Leads date range in filters. Kent specifies Updated dates matching the displayed column: inclusive browser-local days, open ends, combined filters, reset/pagination and visible reversed-range error. |
| TKT-5N1LBR | Reopened Schools dashboard follow-up PR238: school-scoped student programme/intake associations, existing catalogue intake periods, saved-contact correspondence composer with CC, private files and retained history/delivery status. Preserve original confirmed-enrolment/date invariants in TKT-5N1LBR-school-dashboard.md. Associations and overall Education progress do not establish a confirmed programme/intake/date. |
| TKT-93T4KX | New Schools improvements refer only to a WhatsApp video; no attachment/replies/written changes available. In Review / Needs your attention / Requester until video, accessible link or written acceptance criteria are supplied. Do not equate with the older Schools scope. |

Four older review tickets have no new requester evidence: WDZE1V needs the intended Visa Process/converted-record visibility rule; W3FKMH keeps Jaskirat418/845 separate per explicit user decision pending identity confirmation; RKQ1MO needs original registration URL/client/failing step/error; 1FFVFG needs original profile/file/upload details and Education checklist. Existing safe fixes are released; keep these In Review / Needs your attention / Requester, preserving owners and reports.

## Candidate

Base `09ce6ec342b350cc82efe8ce21495c795f834b40`.
Original PR pins:238 `bc2dacd0ec4b1b06db7bb9438ebaef1e8879f7ee`;241 `9cfdaf9ae98f3a5b7a17c7ceab1394ff81707b21`;245 `704d00b1e1e8b516ec9f1974ef5f16fae5ea44df`;248 `2f08eac40db16772220e8522b3658e1223ccbeab`. All four mergeable at inventory. Local combined merge preserves their parent history; refresh before publishing.

Review correction: PR238 inferred a confirmed school enrolment/status and start date from a preferred study plan plus overall Education stage. Removed inference and derived summary counting. Associations remain visible for staff confirmation; only explicit enrolment records contribute to totals. Month-only catalogue intake text remains unverified and never becomes an exact deadline/start/completion date.

Review integration correction: school message IDs or shared contact email addresses could collide with event/client histories. Extend their existing partner-correspondence exclusions to school correspondence while retaining legacy null-source and ordinary Compose client messages. A synthetic collision regression fails (three messages instead of two) before the correction. No history or existing messages are deleted.

## Interface references

Fetched current Taste Vault workflow and searched CRM/dashboard/filter/email, refined with `clean minimalist design`. Read tags/notes and inspected screenshot of **dashboard for the assessment takers** (742025bc-1a59-4f34-81a1-b545f5bab3e5): card based layout, sans serif typography, clear filter grouping and whitespace. Apply these as small additions within existing Luvep styling; retain existing typography/palette and responsible components, no redesign.

## Verification and release gate

Independent tester must exercise synthetic PHP/fake mail/private storage and actual React interactions. A different Standards reviewer and Spec reviewer assess the final tested revision. Full required CI and deployment checks must pass before live source/UI verification and built-in ticket resolutions/Done. School send is tested with fake transport only. No test sends, client changes or production enrolment backfill.

Results and release references will be appended after verification.
