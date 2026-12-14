# HR DTR transition implementation plan

> Use superpowers:subagent-driven-development for independent implementation and review. Deployment is already authorized by user.

Goal: release the approved HR DTR transition without duplicate attendance or leaked tasks.
Architecture: extend existing ClockService/DtrService/HR enrollment, add one scoped Recent days read model and reusable frontend table/task editor. One compatible nullable actor change records system transitions honestly.
Spec: docs/superpowers/specs/2026-12-14-hr-dtr-transition-design.md

- [x] Personal task/subtask editor and DtrService validation/carry-forward, focused red/green tests.
- [x] Guarded legacy clock connection, enrollment hook and dry-run/apply command; focused red/green tests including preserved05:08, no duplicate, no guessed breaks, ambiguous/old/inactive skip.
- [x] Recent days read-only table with consistent attendance stats and employee scoping; focused tests.
- [x] Official holiday calendar updates, preserve special working-day semantics.
- [ ] Review, build, CI, deploy, apply eligible legacy connections and verify live timer/history without manufacturing attendance.

Rulings: preserve existing HR reviewer access; all My DTR task lists remain personal. Carry to the first next recorded working day, never generate attendance on a holiday/leave/weekend. Existing returned/draft report rules remain authoritative.

Verification: 278 HR/DTR tests (2,540 assertions) passed before final import-audit refinement; follow-up clock/task checks passed. Five new React interactions and existing HR calendar/report/navigation/overview/team checks passed. Browser QA on isolated SQLite verified05:08 continuedclock, quick add/task/subtask save, read-only keyboard history, PH workingholiday label. Independent review found no remaining blockers after legacytask fixes.
Final review: legacy carry aliases normalized during connection; server-stamped original task identity preserves unrecorded legacy task timing without trusting forged client fields. Resolved follow-ups stay closed. Focused final audit/task/DTR checks: 58 tests /405 assertions; printable subtask state and escaping also verified. System connection attribution uses a nullable actor; no employee action is invented. Real browser verified tasks save with original notes/time retained. Existing HR calendar, report, navigation, overview and team interactions passed.
