# Administration workspace — initial release

The existing routes and permission keys are retained. Shared task navigation links the officer directory, master settings and login access. Officer profiles display recorded responsibilities for globally scoped users only. Current permission overrides are preserved; the editor supports inherited defaults, explicit allow/deny, stale-revision checks, changed-feature comparison and confirmation.

Safety: generic user status/role/link/delete paths reject removing operational officer access and protect Super Admin accounts. Existing handover is still the intended departure workflow. Master deactivation checks known active dependencies; no automatic cascading or historical deletion. Direct exact rule delete/toggle is disabled until an impact-reviewed rule lifecycle is implemented. No SQL migration is included.

Local acceptance: lint changed files; run tests/test_administration_workspace.php; exercise existing role grants and direct URL/POST restrictions with representative roles. Verify active officer login removal is blocked, historical unlink works only for authorized staff, protected accounts cannot be disabled by Admin, dependent master records cannot be deactivated, and inherited choices remain inherited. Test existing handover, registration, routing and reporting. Do not test write operations using production data.

Remaining: full officer onboarding wizard, editable responsibility replacement/removal, master impact preview, public locality source integration, complete route-level effective access verification, complete paginated advanced records and integration tests. Existing authorization and complaint history remain intact. No live deployment.
