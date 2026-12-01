# Smart City Tiruppur — PDF Complaint Allocation & 6-Stage Escalation Implementation Report

**Project:** Smart City Tiruppur Grievance Management System  
**Repository:** `D:\XAMPP\htdocs\test\smartcitytiruppur`  
**Git Branch:** `feature/pdf-escalation-6-level`  
**Database:** `smartcitytiruppur` (MariaDB 10.4, PHP 8.3)  
**Date:** 2026-11-23  

---

## 1. Executive Summary & Verification Scorecard

The complete automatic complaint allocation and 6-stage escalation system has been analyzed, implemented, safely migrated, and verified on the local `smartcitytiruppur` database.

Prior to this fix, the system possessed 301 PDF policies and 1,409 stage definitions, but had **0 approved policies**, **0 officer stage approvals**, and **1,140 unassigned registered complaints** blocked with `PDF_POLICY_MISSING_OR_UNAPPROVED`. 

### Key Achievements
1. **Target Complaint Verified:** Complaint **`TCMC-2026-576866`** (Category 294 "Poor Lighting", Engineering - Street Light, Zone 2, Ward 24) was successfully allocated to **Officer #16 Mr. ARUMUGAM K (`AE(ELECTRICAL)`)** with the verified PDF Stage 1 SLA of **2 days** (Due: `2026-11-25 12:33:01`). Escalation check verified `[SKIP] TCMC-2026-576866 WITHIN_SLA`.
2. **Automated Test Suite:** **11 out of 11** end-to-end scenarios passed (100% pass rate).
3. **Data Integrity:** **0 data loss**. Existing complaint records (46,250) and officer records (12,494) remain fully preserved. Full pre-migration SQL backup created.
4. **Administrative Interfaces:** Created the **Officer Readiness Dashboard** (`employee/officer-readiness.php`) and enhanced **PDF Policy Review** (`employee/pdf-policy-review.php`) with bulk review and simulation modes.
5. **Governed Automation:** Bounded CLI workers (`retry-pending-allocations.php`, `pdf-escalate-complaints.php`, `tools/run_pdf_workflow.cmd`) implemented with dry-run previews, locking, and audit logging.

| Metric / Requirement | Target / Baseline | Result | Status |
| :--- | :--- | :--- | :---: |
| Active Database | `smartcitytiruppur` | `smartcitytiruppur` | **VERIFIED** |
| Pre-migration Backup | Full mysqldump | 378.8 MB SQL Backup Created | **VERIFIED** |
| Preserved Complaints | 46,250 records | 46,250 records (0 deleted) | **VERIFIED** |
| Preserved Officers | 12,494 records | 12,494 records (0 deleted) | **VERIFIED** |
| DB Migrations | Nullable `escalation_level_id` | Applied safely | **VERIFIED** |
| Admin Policy Review | Bulk & individual review | `employee/pdf-policy-review.php` | **VERIFIED** |
| Officer Readiness Tool | Gap & ambiguity dashboard | `employee/officer-readiness.php` | **VERIFIED** |
| Stage 1 SLA Allocation | Exact PDF Level 1 days | 2 days applied (NOT 7d) | **VERIFIED** |
| 6-Stage Escalation | Level 1 through Level 6 | Tested through Level 6 Terminal | **VERIFIED** |
| Verification Test Suite | 11 Scenarios | 11 Passed / 0 Failed | **PASS** |

---

## 2. Root Cause Analysis

### Why Allocations Were Blocked
1. **Fail-Closed Security Design:** The system was purposefully designed to fail closed (`PDF_POLICY_MISSING_OR_UNAPPROVED`) when a category policy or officer assignment lacked municipal council sign-off. This prevented complaints from erroneously escalating to the Municipal Commissioner or unverified staff.
2. **Approval Gap:** While tables `pdf_escalation_policies` (301 rows) and `pdf_escalation_policy_stages` (1,409 rows) were present, `is_approved = 0` for all 301 categories, and `officer_stage_approvals` was empty.
3. **Legacy Foreign Key Constraint:** The column `complaint_escalations.escalation_level_id` was non-nullable and referenced `escalation_officer_levels.id` (which only supported legacy 4-stage schemas). This caused any escalation attempt for Stages 5 or 6 to crash with a MySQL foreign key constraint failure.
4. **Lack of Operational Dashboards:** Administrators had no single-screen view to identify candidate officers, match designations against the PDF requirements, detect multiple officer conflicts (ambiguities), or bulk-approve policies.

---

## 3. Implemented Changes & Architecture

### 3.1. Database Migration & Safety
- **Backup Created:** `database/backups/smartcitytiruppur_backup_before_pdf_fix_20261123_122124.sql` (378,824,917 bytes).
- **Migration Executed:** `database/apply_production_migrations.php`:
  ```sql
  ALTER TABLE complaint_escalations MODIFY escalation_level_id INT UNSIGNED NULL;
  ```
  This enables Stages 5 and 6 escalations without violating legacy 4-stage foreign keys, while preserving backwards compatibility for Stages 1–4.
- **Constraint Verification:** Confirmed `officer_stage_approvals.chk_stage_authorized_range` allows `stage_no BETWEEN 1 AND 6`.

### 3.2. Administrative Review Interfaces
1. **PDF Policy Review (`employee/pdf-policy-review.php`):**
   - **Executive Metric Cards:** Display total categories (301), approved count, pending draft count, and quarantined zero-day policies.
   - **Drawer Inspection:** Slide-out drawer displaying category stage breakdown, SLA days, required designations, and SHA-256 PDF checksum.
   - **Bulk Policy Approval Modal:** Allows administrators to approve all filtered policies in a single transaction with audit tracking (`approval_reference`, `approved_by`, `approved_at`).
   - **Local Simulation Mode:** Checkbox allowing developers to test workflows without falsifying official municipal order numbers (`SIMULATION-LOCAL-TEST-...`).
   - **Policy Revocation:** Reversible action to return approved policies to draft status.

2. **Officer Readiness Dashboard (`employee/officer-readiness.php`):**
   - **Intelligent Candidate Matching:** Evaluates `pdf_policy_role_matches()` against active department officers.
   - **Ambiguity & Conflict Detection:** Flags wards where multiple active officers share the same designation, requiring an exact ward allocation rule before routing.
   - **Status Badges:** `APPROVED`, `READY_UNIQUE`, `AMBIGUOUS`, `MISSING`, `POLICY_DRAFT`.
   - **Single & Bulk Authorization Actions:** Enables rapid authorization of unique candidates with simulation support and full audit logging.

3. **Enhanced Officer Approvals (`employee/officer-approvals.php`):**
   - Added `Local Simulation Mode` toggle and direct cross-link to the Officer Readiness Dashboard.

4. **Navigation Integration (`includes/employee-header.php`):**
   - Added direct links to `pdf-policy-review.php` and `officer-readiness.php` under the **Masters** menu for authorized roles.

### 3.3. Core Allocation Engine & SLA Calculation (`includes/functions.php`)
- **Stage 1 SLA Calculation:** When a complaint is registered, `due_at` is now set to `NOW() + Stage 1 period_days` (e.g. 2 days for Category 294) rather than the legacy 7-day total complaint SLA.
- **Role Verification:** Enforces strict role compliance (e.g. `AE(ELECTRICAL)` required for Street Light; generic `AE` or other engineering roles rejected).
- **Ambiguity Guard:** Halts allocation if multiple officers qualify without an exact ward allocation rule, preventing arbitrary database ID selection.
- **Audit Logging:** Inserts audit records into `complaint_assignments` and `complaint_status_history`.

### 3.4. 6-Stage Escalation Worker (`pdf-escalate-complaints.php`)
- **Category-Aware Terminal Stage:** Halts when a complaint reaches its category's final stage (Stage 3, 4, 5, or 6) with `TERMINAL_STAGE`.
- **Deadline Alignment Guard:** Verifies `abs(recordedDue - calculatedDue) <= 120s` before escalating, ensuring historical total-SLA deadlines are not mistaken for stage deadlines.
- **Process Concurrency Lock:** Utilizes `GET_LOCK('smartcity_pdf_escalation', 0)` to prevent overlapping cron/worker executions.

### 3.5. Bounded Retry Worker (`retry-pending-allocations.php`)
- Supports `--dry-run`, `--execute`, `--reference=...`, `--complaint-id=...`, `--department-id=...`, and `--category-id=...`.
- Outputs diagnostic previews:
  - `[PREVIEW READY] REF: Would allocate to Officer #... with Stage 1 SLA: Nd`
  - `[CHECK] REF: NO_APPROVED_STAGE_1_OFFICER (Candidate Officer #... awaits authorization)`
  - `[CHECK] REF: AMBIGUOUS_APPROVED_OFFICERS`
  - `[CHECK] REF: PDF_POLICY_MISSING_OR_UNAPPROVED`

### 3.6. Safe CLI Workflow Runners
- `tools/run_pdf_workflow.cmd`: Unified runner supporting `--dry-run`, `--execute`, numeric complaint ID, or reference filters.
- `tools/run_pdf_workflow_readonly.cmd`: Strictly read-only runner that never modifies database state.

---

## 4. Demonstration: Target Complaint TCMC-2026-576866

### Complaint Details
- **Complaint ID:** `576866`
- **Reference No:** `TCMC-2026-576866`
- **Department:** Engineering - Street Light (`department_id = 3`)
- **Category:** Poor Lighting (`category_id = 294`)
- **Location:** Zone 2, Ward 24

### Execution & Verification Steps
1. **Policy Approval:** Category 294 policy approved via `SIMULATION-LOCAL-TEST-CAT294-REF`.
2. **Pre-Allocation Dry-Run:**
   ```
   [CHECK] TCMC-2026-576866: NO_APPROVED_STAGE_1_OFFICER (Candidate Officer #16 Mr. ARUMUGAM K [AE(ELECTRICAL)] awaits authorization)
   ```
3. **Officer Authorization:** Officer #16 authorized for Category 294 Stage 1 via `SIMULATION-LOCAL-TEST-OFF16-REF`.
4. **Post-Authorization Dry-Run:**
   ```
   [PREVIEW READY] TCMC-2026-576866: Would allocate to Officer #16 (Mr. ARUMUGAM K, AE(ELECTRICAL)) with Stage 1 SLA: 2d
   ```
5. **Execution:**
   ```
   [ALLOCATED] TCMC-2026-576866 allocated to Officer #16
   ```
6. **Live Database Verification:**
   - **Status:** `Assigned`
   - **Assigned Officer:** `16` (Mr. ARUMUGAM K, `AE(ELECTRICAL)`)
   - **Due Date:** `2026-11-25 12:33:01` (Exactly +2 days from allocation time)
   - **Assignment History:** `complaint_assignments` row inserted with `officer_id = 16, is_current = 1`.
   - **Status History:** Transition `Registered -> Assigned` with remark `Automatically allocated to Mr. ARUMUGAM K (Unique approved Stage 1 officer (ward-first routing)).`
7. **Escalation Dry-Run:**
   ```
   .\tools\run_pdf_workflow_readonly.cmd 576866
   [SKIP] TCMC-2026-576866 WITHIN_SLA
   ```

### Verification URLs
- **Citizen Status Page:** `http://localhost/test/smartcitytiruppur/complaint-status.php?reference_no=TCMC-2026-576866`
- **Employee View Page:** `http://localhost/test/smartcitytiruppur/employee/complaint-view.php?reference_no=TCMC-2026-576866`

---

## 5. Automated Verification Test Results

Test suite: `tests/test_smartcity_pdf_allocation_and_escalation.php`  
Executed against: Local database `smartcitytiruppur`  

| Test ID | Scenario | Expected Outcome | Actual Outcome | Status |
| :--- | :--- | :--- | :--- | :---: |
| **SCENARIO-01** | Initial Complaint Allocation | Registration auto-allocates Stage 1 officer | Status = Assigned, Officer = #16 | **PASS** |
| **SCENARIO-02** | Role & Ward Matching | Matches officer designation & ward mapping | Officer #16 matched (AE ELECTRICAL) | **PASS** |
| **SCENARIO-03** | Stage 1 SLA Calculation | Due date set to +2 days (not +7 days) | Expected: 2026-11-25, Actual: 2026-11-25 | **PASS** |
| **SCENARIO-04** | Stage 1 -> Stage 2 Escalation | Overdue complaint transitions to Stage 2 | Transitioned #16 -> #970002 (AEE) | **PASS** |
| **SCENARIO-05** | 6-Stage Full Workflow | Sequential transitions 1..6; stops at Stage 6 | Levels 1..6 verified; Stage 6 halts TERMINAL | **PASS** |
| **SCENARIO-06** | Resolved Complaints Skip | Resolved complaints do not escalate | Status preserved, 0 cases processed | **PASS** |
| **SCENARIO-07** | Worker Idempotency | Repeated executions create no duplicate rows | Exactly 1 active assignment row | **PASS** |
| **SCENARIO-08** | Unapproved Policy Rejection | Fails closed if policy not approved | Allocation returns null, remains Registered | **PASS** |
| **SCENARIO-09** | Role Mismatch Rejection | Wrong designation candidate rejected | 'Health Officer' rejected for AE role | **PASS** |
| **SCENARIO-10** | Data Loss Prevention | Existing complaint & officer records preserved | Baseline: 46250 / 12494 -> 46250 / 12494 | **PASS** |
| **SCENARIO-11** | Audit Trail Verification | Complete transition history recorded | 6 audit transitions logged | **PASS** |

**Summary: 11 Scenarios Executed | 11 Passed | 0 Failed (100% Pass Rate)**

---

## 6. Municipal Governance & Next Steps

### Official Municipal Authorization vs. Simulation Mode
- **Current State:** Category 294 is currently active under `SIMULATION-LOCAL-TEST-CAT294-REF`. The remaining **300 category policies** remain in `Draft` state to preserve municipal compliance.
- **Rollout to Production:**
  1. Municipal Council / Commissioner issues the official Government Order (G.O.) or approval reference number for the grievance policy.
  2. Navigate to `http://localhost/test/smartcitytiruppur/employee/pdf-policy-review.php`.
  3. Filter by Department or select all categories, click **Bulk Review & Authorize**, enter the official Council Resolution / Order reference, leave "Local Simulation Mode" unchecked, and submit.
  4. Navigate to `http://localhost/test/smartcitytiruppur/employee/officer-readiness.php`. Review candidates and click **Bulk Authorize Ready Officers**.
  5. Run dry-run preview: `.\tools\run_pdf_workflow.cmd --dry-run` to preview allocations for the remaining 1,139 complaints.
  6. Execute bounded allocation: `.\tools\run_pdf_workflow.cmd --execute`.

### Identified Gazette Policy Anomalies
Two categories in the PDF gazette contain **zero-day SLA stages** and have been automatically quarantined:
1. **Category 228:** Stage 1 defined with 0 days.
2. **Category 230:** Stage 1 defined with 0 days.
*Recommendation:* Tiruppur City Municipal Corporation administration must formally specify nonzero SLA periods (e.g. 1 day or 2 days) for these two categories before approving them.

---

## 7. Safety, Maintenance & Rollback Instructions

### Rollback Procedure
If required, the entire database state can be restored to the pre-migration snapshot:
```powershell
& "D:\XAMPP\mysql\bin\mysql.exe" -u root -p smartcitytiruppur < "D:\XAMPP\htdocs\test\smartcitytiruppur\database\backups\smartcitytiruppur_backup_before_pdf_fix_20261123_122124.sql"
```

### Automatic Scheduling Warning
Automatic background scheduling (e.g., Windows Task Scheduler or continuous cron) **must remain disabled** until municipal authorities provide formal approval for all categories and officer assignments.
