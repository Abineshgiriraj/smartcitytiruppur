# Local test release: complaint first-view status

Install the additive database/complaint_first_view.sql on the intended database before testing.
Run while registration is quiescent; it captures the existing maximum ID and current database time once.
Pre-rollout open complaints are displayed Pending, not assumed newly submitted.
Post-rollout active complaints display Registered until an authorized staff detail page is visible
and the browser sends its CSRF-protected read acknowledgement. No GET mutates state.
Public tracking/list/report access never marks a complaint viewed. The primary key ensures one first-view record.
Read-only staff can record a view receipt for a complaint they are already authorized to open; this is
not permission to update the complaint. All existing update permissions and officer transition checks remain.

No changes to the complaint enum, allocation engine, escalation scheduler or existing history.
Existing Resolved records display Closed; actual historical closed_at is not backfilled.
Pending maps to the current active internal status; a Reopened -> Pending action maps to In Progress.
Closure/rejection/reopen are still existing authorized actions. Do not deploy directly to production.

Manual acceptance:
- New public complaint: internal auto-allocation still Assigned, displayed Registered.
- View public tracking and list, no first-view row; authorized staff detail opens -> Pending, one first-view record.
- Refresh or concurrently open from two staff sessions: one first-view record, no assignment/deadline changes.
- Unauthorized/invalid CSRF request does not write; public and previous unauthenticated sessions do not write.
- Existing completed/reopened records retain their status; officer update form follows original transition restrictions.
- Check all-complaints, officer list/dashboard, public tracking, standard reports, officer complaint report.
- Check citizen and officer evidence galleries, download access and live-specific settings.
Specialized ICTS, escalation/audit and historical reports are not converted by this release; their operational
status categories are intentionally retained pending report-specific reconciliation.
No browser or production DB tests have been performed in this commit.
