# Reviewed role grants
Base release: release/staff-performance-live-escalation.
Super Admin only saves permission changes. Existing v1 JSON and existing role restrictions remain unchanged until explicitly saved.
Optional permissions:
- Call Centre and Report User: Officer Directory, Escalation Monitor and Reports (read-only, citywide).
- Zone Officer and Ward Officer: Officer Directory only, limited to explicitly mapped active wards in their authorized zone/ward. No citywide access.
- Other existing permissions remain grantable/revocable within their prior role ceiling.
- Field Officer and Officer remain in their personal portal. Administrative actions, user management, allocation configuration, role-management grants and Staff Activity & Performance remain protected.
No database schema migration, no automatic permission grants, no escalation worker changes.
Test in local first: grant/revoke, reset, verify direct route access and CSV export after each change; test unauthorized POST, no scope, and Super Admin-only staff page. Existing v1 settings use explicit true to grant reviewed optional permissions, missing/false remains denied for customized roles. No new default grants.
Deploy only these six PHP files after backing up and comparing local/live changes, particularly includes/auth.php. Never overwrite environment configuration.
