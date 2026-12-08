# Officer & Complaint Transfer (initial release)
 
Install the additive database/migrations/2026_12_officer_handover.sql on a backed-up local/test copy using phpMyAdmin. No migration or transfer is run by a Git pull. The page is under Administration > Officer Management; both master management and complaint-update permissions are required, plus user management to disable a login.
 
1. Pick the outgoing officer (active or inactive with pending complaints). Load the pending list.
2. Choose a reason and all, selected, or filtered complaints. Retirement, resignation and suspension enforce all pending and disable after successful handover. All other reasons default to keeping the account unchanged.
3. Choose one replacement, multiple replacements (balanced among selected), or automatic recommendations. Replacements require active officer logins and existing routing authority. The original stage, deadline and assignment history are verified. Intake without a due date uses the existing intake eligibility. Invalid history, policy or missing replacements block the whole batch.
4. Review the exact preview. A ten-minute single-use confirmation is checked again inside a transaction. A new preview is required if any relevant assignment, routing, or recommendation changes. Up to 1,000 complaints per batch.
5. For disabling, all current pending complaints and every active exact allocation rule must have eligible replacements; the central intake setting must already be moved if applicable. Existing category/department/ward maps and historical approvals are retained for audit, but inactive officers are excluded by current PHP routing guards. No stage approvals are copied, no closed records are edited. Shared or privileged logins are not disabled.
6. When keeping an officer active, their master department, zone, ward, designation and future mappings are deliberately not changed by this feature. Review and update those separately in the existing Master/Allocation pages. For leave and return to duty, use a new reviewed handover for work still pending; there is no scheduled or automatic return.
 
The worker recognizes the structured transfer record and preserves the original stage anchor. Its existing authorization, due-date and history checks still apply. Existing unaudited history discrepancies must be reconciled separately. The ordinary PHP initial allocation, intake, manual reassignment and PDF worker check the target officer row under lock. Older/manual reconciliation scripts and legacy schedulers must not run concurrently with this feature until separately validated. Do not schedule the legacy escalation worker alongside the PDF worker.
 
Local test matrix (use a disposable clone, not production):
- Preview all, selected and filtered cases, single/multiple/automatic mode. Check unknown status and ineligible officer blocking, missing history and stale preview rejection.
- Transfer a Stage 1 complaint, verify its deadline and original stage anchor; run the PDF worker in dry-run mode for that complaint. Repeat handover at the same stage.
- Transfer a Stage 2+ complaint; verify original escalation row untouched, worker dry run still recognizes the current holder.
- Retirement with exact future rules, no pending work, unlinked officer, shared login, and missing eligible successor. Verify no partial changes on failure; check closed complaints, remarks and attachments remain intact.
- Check a competing allocation/escalation request and current/previous officer portal permissions. Verify disabled officer cannot log in and receives no new complaints.
- Verify all routing paths, public status milestones and reports before deploying. PHP lint is not a substitute for database integration tests.
 
No automatic reassignment of historical closed complaints, no automatic movement to a new department, no production deployment or database data changes from this commit.

Manual single/multiple handovers may choose an independently authorized same-stage officer even if the automatic exact allocation rule names someone else. They do not change the existing future routing rule unless the separately reviewed departure workflow replaces it. Preview explains missing mappings, stage mismatch, revoked authority and active-login restrictions, and lists available alternatives. The final confirmation repeats all authority checks.

Automatic current-complaint handover now considers independently authorized mapped alternatives if the preferred exact rule's holder is unavailable, while future exact routing retains the stricter rule. A blocked preview identifies the complaint scope, PDF role, exact rule, eligible/login-ready counts and potential officers whose mappings require review. No missing authority is automatically granted.
