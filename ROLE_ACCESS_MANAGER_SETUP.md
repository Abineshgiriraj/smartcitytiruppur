# Navigation role access manager — phase 1

New page retains employee/page-permissions.php. Groups match navigation. Existing role_page_permissions_v1 settings are inherited until explicit v2 saves. New role_page_features_v2 row uses existing system_settings table. No migration required. All saves are Super Admin only, atomic with audit history. Staff Activity dashboard stays hard role gated. Scope restrictions are not removed. Officer personal portal remains separate.

Review: optional read-only officer performance grants for Call Centre and Report User, existing optional officer directory/escalation grants, individual ICTS report views, route-level checks, shared action permissions and export check. No unrestricted grants for protected administration or cross-scope officer access. Shared update permissions are deliberately grouped where the existing handlers do not offer independent controls. No new delete complaint action, no independent close/reopen/reassign/upload/source permission switches; do not claim full per-action coverage. Public unauthenticated complaint form remains available. Other legacy/unlisted routes keep their previous checks. UI preview is illustrative of selected pages; dependent checks remain in force.

Test locally before live:
- syntax-check all modified PHP files
- existing v1 role restrictions survive before saving; save/revoke/reset; confirm a new v2 settings row and role_features_save audit
- allow Call Centre officer directory, escalation reports, officer performance; deny selected report type and direct URL/export; test role scope and forged POST
- verify Admin cannot save, Super Admin cannot be denied, staff dashboard direct URL/CSV remains restricted
- verify officer own complaint route and login flow; citizen submission remains public
- backup live files, compare changes before restoring. Live employee/icts-reports.php has local modifications: merge the two targeted report-filter/export changes into that file, not wholesale replace. Other live files likewise check.
No scheduler, database schema, complaint data, registration form, routing or escalation worker changes.
