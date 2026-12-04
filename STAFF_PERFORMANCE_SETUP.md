# Staff Activity & Performance — local deployment

Access: Super Admin only, including direct URL and CSV export.
Based on feature/optional-submission-source (category-only form and optional source).
1. Verify SELECT DATABASE() = smartcitytiruppur and take a database backup.
2. Run database/staff_registration_activity.sql on localhost BEFORE installing new-complaint.php. It only creates a table.
3. Check PHP syntax of new-complaint.php, employee/staff-performance.php and includes/employee-navigation.php.
4. Register test complaints with authorized local test Admin and Call Centre accounts (different sources and default Website), and a citizen session. Confirm one attribution per saved complaint, correct actor ID/name/role and source; failed registrations must not create attribution.
5. Log in as Super Admin. Verify filters, detail links, export and zero-registration employees. Try the direct page and ?export=csv under Admin, Call Centre, Commissioner, officer and anonymous sessions; no data should be disclosed.
6. Verify existing category routing and PDF escalation using read-only worker test for new complaint IDs.
No historical backfill is attempted. The dashboard counts only attributed staff submissions from the updated new-complaint.php route; other routes require separate integration if used. Historical names in grouped rows use a representative snapshot (details preserve each event). Login history uses current account role. CSV is Excel-compatible, not native XLSX. No active-time or resolution-performance score. No live deployment performed.
