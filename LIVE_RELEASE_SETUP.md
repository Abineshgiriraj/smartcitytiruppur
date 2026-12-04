# Live release — staff performance, role filters and escalation

Includes feature/staff-activity-performance and employee/users.php from feature/users-role-wise-filters.
No configuration changes. Do not overwrite local/live database credentials, BASE_URL, or unrelated modified files.

## Before installing
- Confirm live and test PHP paths and DB name. Back up the live database and affected files. Review live diffs; merge any live-only changes rather than blindly restoring.
- Import database/staff_registration_activity.sql into the live smartcitytiruppur database first.
- Syntax-check all changed PHP files. Test staff attribution and Super Admin-only access, including CSV export. Verify live category IDs and department mappings.
- Keep existing scheduled task in dry-run until pilot verified.

## Escalation
The existing shared guard remains unchanged for other scripts. The worker validates the expected database even for dry-run. Local execute requires exact test path and local APP_ENV. Live execute requires exact live path D:/xampp/htdocs/smartcitytiruppur, loopback DB host, expected DB smartcitytiruppur and SMARTCITY_ENABLE_LIVE_ESCALATION=1. This does not require changing APP_ENV and does not bypass approved PDF stages or routing checks.

Dry-run:
D:\xampp\php\php.exe pdf-escalate-complaints.php --dry-run --expect-db=smartcitytiruppur

Pilot a single verified ready complaint ID:
$env:SMARTCITY_ENABLE_LIVE_ESCALATION='1'
D:\xampp\php\php.exe pdf-escalate-complaints.php --live-execute --expect-db=smartcitytiruppur --complaint-id=REPLACE_WITH_VERIFIED_ID
Remove-Item Env:SMARTCITY_ENABLE_LIVE_ESCALATION

Review assignment, status history, stage and deadline before enabling all. A live run modifies actual complaint assignments. Unapproved, mismatched or terminal records remain skipped and require manual review. Each scan snapshots overdue complaints once; no repeated transitions in a single scan. Worker returns nonzero on per-complaint errors. The existing named lock prevents concurrent write workers. Task scheduler configuration is not modified by this release.
