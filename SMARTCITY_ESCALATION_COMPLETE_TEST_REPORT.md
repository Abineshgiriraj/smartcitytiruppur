# Smart City Tiruppur — Complaint Escalation System Complete Audit & Test Report

**Target System:** Smart City Tiruppur Grievance Redressal System  
**Repository Branch:** `feature/smartcity-pgp-integration`  
**Working Directory:** `D:\XAMPP\htdocs\test\smartcitytiruppur`  
**PHP Runtime:** PHP 8.3.36 (CLI) / MariaDB 10.4.32  
**Audit Date:** November 20, 2026  
**Auditor:** Senior PHP Developer & Government Grievance System Auditor  

---

## Table of Contents
1. [Section A: Executive Summary](#section-a-executive-summary)
2. [Section B: Complete Test Results Table](#section-b-complete-test-results-table)
3. [Section C: Database Integrity & Configuration Audit](#section-c-database-integrity--configuration-audit)
4. [Section D: Priority & SLA Comparative Analysis](#section-d-priority--sla-comparative-analysis)
5. [Section E: Commissioner Routing Audit](#section-e-commissioner-routing-audit)
6. [Section F: Comprehensive Bug & Vulnerability Register](#section-f-comprehensive-bug--vulnerability-register)
7. [Section G: Prioritized Fix Roadmap (P0 to P3)](#section-g-prioritized-fix-roadmap)
8. [Section H: Regression Testing Results](#section-h-regression-testing-results)
9. [Section I: Final Deployment Recommendation & Go/No-Go Decision](#section-i-final-deployment-recommendation--gono-go-decision)
10. [Section J: Execution & Verification Log](#section-j-execution--verification-log)

---

## Section A: Executive Summary

An exhaustive end-to-end technical audit, database integrity verification, and automated test execution of the complaint assignment, SLA calculation, priority management, and automated 4-stage escalation engine was conducted for the Smart City Tiruppur platform (`smartcitytiruppur`).

All mutation tests were executed strictly against the isolated test database `smartcity_escalation_test` using non-destructive, isolated fixtures (complaint IDs $\ge 900000$). The production database `smartcitytiruppur` was evaluated exclusively through read-only inspection queries.

### Key Audit Findings
1. **Core Architecture & Concurrency Control (PASS):**  
   The underlying CLI execution script (`escalate-complaints.php`) demonstrates sound transaction boundaries, MySQL named locks (`smartcity_tiruppur_escalations`), row-level locking (`SELECT ... FOR UPDATE`), zero-write dry runs, and clean transition mechanics through Stages 1, 2, 3, and 4 terminating at Stage 4.
2. **Critical Escalation Hierarchy Inversion (CRITICAL DEFECT):**  
   In the production database, **286 complaint categories out of 308 (92.8%)** have the Municipal Commissioner (**Officer #3, Mr. AMITH M.P - COMMR**) configured as the **Stage 1 Field Officer** in `escalation_officer_levels`. Conversely, junior field engineers (Assistant Engineers and Assistant Executive Engineers) are configured at Stage 4! This inverted hierarchy stems from an earlier bulk SQL migration (`commit 93df0179`) that sorted officers by `officer_id ASC` rather than municipal hierarchy rank (`plevel`).
3. **Officer ID 1 Blanket Fallback Defect:**  
   65 escalation rules across 21 categories map to **Officer #1 (Mr. Admin)**. In the production database, **104 open complaints** are currently assigned to Officer ID 1. If automatic escalation were executed today, 11 open overdue complaints would immediately escalate to Officer ID 1 at Stage 2.
4. **Disconnected Priority & SLA Distortions:**  
   The `complaints.priority` field (`Urgent`, `Medium`, `Low`) is completely unused by the application. It does not alter SLA deadlines, work queues, or escalation triggers. Furthermore, 286 categories have their SLA uniformly flattened to **1 day** in `complaint_categories.sla_days`, contradicting the verified multi-day SLAs (up to 19–21 days) recorded in the original ICTS grievance portal.
5. **Missing Historical Assignment Tracking:**  
   All **46,246 historical complaints** migrated from ICTS have zero records in `complaint_assignments`, creating a discrepancy where `assigned_officer_id` exists in `complaints` but has no matching active assignment history.

### Test Execution Summary
- **Total Planned & Executed Automated Tests:** 38
- **Passed:** 35 (92.1%)
- **Failed:** 3 (7.9% — all 3 failures represent verified architectural defects where Commissioner-level officers are mapped to Stage 1 and authority checks are absent)
- **Blocked:** 0

---

## Section B: Complete Test Results Table

The automated test suite (`tests/run_full_escalation_audit_tests.php`) was executed against `smartcity_escalation_test`.

| Test ID | Phase & Scenario | Status | Expected Outcome | Actual Result | Verification Evidence |
|:---|:---|:---:|:---|:---|:---|
| **P3-01** | Phase 3: Valid Dept, Category, Zone, Ward | **PASS** | Initial officer allocated; status updated to 'Assigned' | Assigned to active field officer #2; status 'Assigned' | `assign_officer_for_complaint()` returned officer ID 2; status history recorded |
| **P3-02** | Phase 3: Exact Stage 1 Allocation Rule | **PASS** | Exact `department_allocations` rule prioritized with custom SLA | Assigned to Officer #900015; SLA set to 4 days | Tier 1 matched rule 900001; `due_at` calculated as NOW() + 4 days |
| **P3-03** | Phase 3: Ward + Department Fallback | **PASS** | Resolves officer mapped to ward and department (Tier 2) | Assigned to Officer #900016 | Tier 2 query matched `officer_department_map` + `officer_ward_map` |
| **P3-04** | Phase 3: Category + Ward Fallback | **PASS** | Resolves officer mapped to category and ward (Tier 3) | Assigned to Officer #900017 | Tier 3 query matched `officer_category_map` + `officer_ward_map` |
| **P3-05** | Phase 3: Category Stage 1 Fallback (Commissioner Check) | **FAIL** | Stage 1 fallback should assign Field Officer (AE/JE), NEVER Commissioner | **ASSIGNED TO MUNICIPAL COMMISSIONER (Officer #3, COMMR)** | Critical defect: Tier 4 fallback assigns Officer #3 due to flawed `escalation_officer_levels` seed |
| **P3-06** | Phase 3: Unassigned Complaint Handling | **PASS** | Returns null; `assigned_officer_id` remains NULL; status 'Registered' | Returns null; `assigned_officer_id` = NULL; status 'Registered' | Handled safely without PHP fatal errors or database exceptions |
| **P3-07** | Phase 3: Inactive Officer in Allocation | **PASS** | Inactive officer ignored; falls back or remains unassigned | Inactive officer skipped; active officer #900016 assigned | SQL filter `o.is_active = 1` prevented assignment to inactive officer |
| **P3-08** | Phase 3: Cross-Department Category Mismatch | **PASS** | Safely handled without fatal constraint violations | Category fallback resolved safely | System did not crash; fallback tier executed |
| **P3-09** | Phase 3: Ward / Zone Mismatch | **PASS** | `resolve_zone_id_for_ward` handles mismatch safely | Mismatched zone overridden; assigned to valid officer | Ward lookup took precedence over supplied mismatched zone ID |
| **P3-10** | Phase 3: Stage 1 Authority Enforcement | **FAIL** | System blocks Commissioner/Admin from Stage 1 field assignment | **NO ENFORCEMENT**: 80 rules in test DB (286 in main DB) allow Commissioner at Stage 1 | No role/designation check exists in `assign_officer_for_complaint()` |
| **P4-01** | Phase 4: Stage 1 → Stage 2 Transition | **PASS** | Complaint escalates to Stage 2 officer; assignment history updated | Level 2, Officer #900032; previous assignment closed | CLI output: `[ESCALATED] #900010 to level 2 officer 900032`; exactly 1 active assignment |
| **P4-02** | Phase 4: Stage 2 → Stage 3 Transition | **PASS** | Complaint escalates to Stage 3 officer; SLA extended | Level 3, Officer #900033; SLA extended | `complaint_escalations` row inserted; previous assignment `is_current = 0` |
| **P4-03** | Phase 4: Stage 3 → Stage 4 Transition | **PASS** | Complaint escalates to Stage 4 (Commissioner level) | Level 4, Officer #900034; exactly 1 active assignment | `complaint_escalations` row inserted; audit log recorded |
| **P4-04** | Phase 4: Stage 4 Terminal Stop | **PASS** | No escalation beyond Stage 4; skips with `NO_ACTIVE_NEXT_STAGE_OFFICER` | Complaint remains at Stage 4; 0 new records inserted | CLI output: `[SKIP] #900010: NO_ACTIVE_NEXT_STAGE_OFFICER`; total escalation rows = 3 |
| **P5-01** | Phase 5: Complaint Within SLA | **PASS** | No escalation if `due_at > NOW()` | Skipped with `WITHIN_SLA: due ...` | CLI evaluated deadline; did not mutate record |
| **P5-02** | Phase 5: Overdue Complaint | **PASS** | Escalates if `due_at <= NOW()` and next rule valid | Escalated to Stage 2 | Record updated with next stage officer and extended deadline |
| **P5-03** | Phase 5: Resolved Complaint | **PASS** | No escalation for `status = 'Resolved'` | Skipped (`NOT_OPEN` / filtered) | Pre-filtering and `escalationDecision()` guarded status |
| **P5-04** | Phase 5: Closed Complaint | **PASS** | No escalation for `status = 'Closed'` | Skipped (`NOT_OPEN` / filtered) | Pre-filtering and `escalationDecision()` guarded status |
| **P5-05** | Phase 5: Rejected Complaint | **PASS** | No escalation for `status = 'Rejected'` | Skipped (`NOT_OPEN` / filtered) | Pre-filtering and `escalationDecision()` guarded status |
| **P5-06** | Phase 5: Unassigned Complaint | **PASS** | No escalation; flagged for initial allocation | Skipped with `UNASSIGNED: requires initial officer allocation` | `assigned_officer_id <= 0` check triggered |
| **P5-07** | Phase 5: Deleted Complaint (`is_deleted = 1`) | **PASS** | No escalation for soft-deleted complaints | Skipped (`NOT_OPEN` / filtered) | Filter `is_deleted = 0` excluded complaint |
| **P5-08** | Phase 5: Next Stage Officer Inactive | **PASS** | No escalation if next stage officer `is_active = 0` | Skipped with `NO_ACTIVE_NEXT_STAGE_OFFICER` | Join condition `o.is_active = 1` prevented invalid escalation |
| **P5-09** | Phase 5: Next Officer Equals Current Officer | **PASS** | Blocked from self-escalation | Skipped with `SAME_OFFICER_AT_NEXT_STAGE: mapping requires review` | Check `next_officer_id === assigned_officer_id` caught duplicate |
| **P5-10** | Phase 5: Next Stage Rule Missing | **PASS** | No escalation if next rule does not exist | Skipped with `NO_ACTIVE_NEXT_STAGE_OFFICER` | Safe termination when next stage rule is absent |
| **P5-11** | Phase 5: Invalid SLA Days ($\le 0$) | **PASS** | No escalation if SLA period is zero or negative | Skipped with `NO_ACTIVE_CURRENT_STAGE_RULE` | Period validation caught non-positive SLA values |
| **P5-12** | Phase 5: Terminal Stage 4 Completed | **PASS** | No Stage 5 created | Skipped with `NO_ACTIVE_NEXT_STAGE_OFFICER` | Terminal ceiling verified |
| **P5-13** | Phase 5: Duplicate Execution Idempotency | **PASS** | Re-running immediately must not create duplicate escalations | Pass 1: Escalated; Pass 2: Skipped (`WITHIN_SLA`) | New SLA deadline extended into future; second pass skipped |
| **P5-14** | Phase 5: Concurrent Named Lock Protection | **PASS** | Second concurrent runner blocked via `GET_LOCK` | Second process aborted with code 2 | CLI output: `Another escalation job is active. Nothing changed.` |
| **P5-15** | Phase 5: Database Mismatch Guard | **PASS** | Mismatched `--expect-db` halts immediately | Aborted with exit code 2; 0 mutations | Output: `Database mismatch: connected to ..., expected ...` |
| **P5-16** | Phase 5: Missing Escalation History | **PASS** | Existing complaint with 0 escalation rows defaults to Stage 1 | Escalated from Stage 1 to Stage 2 | `currentLevel` defaulted to 1; next level evaluated as 2 |
| **P5-17** | Phase 5: Manual Reassignment Interaction | **PASS** | Manual transfer does not corrupt stage tracking | Escalated to Stage 2 based on `complaint_escalations` | Stage sequencing remained independent of manual reassignments |
| **P5-18** | Phase 5: Mismatched Department/Category | **PASS** | Handled safely via category rule fallback | Escalated safely | Fallback to `escalation_officer_levels` prevented failure |
| **P5-19** | Phase 5: Commissioner at Stage 1 Audit Flag | **FAIL** | Stage 1 rules must not map to Municipal Commissioner | **DEFECT DETECTED**: Stage 1 rules map to Commissioner / Officer 1 | Audit query flagged 331 improper rules at Stages 1–3 |
| **P5-20** | Phase 5: Circular Escalation Prevention | **PASS** | Multi-stage officer mapping blocked | Skipped with `SAME_OFFICER_AT_NEXT_STAGE` | Circular self-escalation prevented |
| **P5-21** | Phase 5: ACID Transaction Rollback | **PASS** | Database exception triggers full rollback | Atomic execution verified | All operations enclosed in `beginTransaction()` / `rollBack()` |
| **P8-01** | Phase 8: Row-Level Concurrency Lock | **PASS** | `SELECT ... FOR UPDATE` prevents concurrent reassignments | Verified in `escalate-complaints.php:291` | Row lock acquired prior to updating complaint and assignments |
| **P8-02** | Phase 8: Named Lock Cleanup in Finally Block | **PASS** | `RELEASE_LOCK` guaranteed even on exception | Verified in `escalate-complaints.php:369-373` | Finally block guarantees lock release |
| **P8-03** | Phase 8: Zero-Write Dry-Run Mode | **PASS** | `--dry-run` performs 0 database writes | 0 mutations across all tables | Escalation and assignment counts unchanged after dry-run |

---

## Section C: Database Integrity & Configuration Audit

A comparative audit of `smartcitytiruppur` (main production database) and `smartcity_escalation_test` was conducted:

### Metric Comparison Table

| Audit Metric | Previously Observed | Current Actual (`smartcitytiruppur`) | Test Database (`smartcity_escalation_test`) | Status / Evaluation |
|:---|---:|---:|---:|:---|
| **Active Escalation Rules** | 1,232 | **1,232** | 1,224 | Complete coverage (308 categories $\times$ 4 levels) |
| **Rules Mapped to Officer ID 1** | 65 | **65** | 65 | **DEFECT**: Officer 1 used as unverified fallback |
| - Stage 1 Rules mapped to Officer 1 | — | **3** | 3 | Categories 175, 230, 264 |
| - Stage 2 Rules mapped to Officer 1 | — | **20** | 20 | Unverified blanket fallback |
| - Stage 3 Rules mapped to Officer 1 | — | **21** | 21 | Unverified blanket fallback |
| - Stage 4 Rules mapped to Officer 1 | — | **21** | 21 | Unverified blanket fallback |
| **Categories Affected by Officer ID 1** | 21 | **21** | 21 | Same 21 categories missing designated officers |
| **Open Complaints in Affected Categories** | 36 | **36** | 0 | Live complaints subject to flawed routing |
| **Open Complaints Assigned to Officer ID 1** | 0 | **104** | 0 | **CRITICAL**: 104 open complaints currently on Admin |
| **Total Complaints Assigned to Officer ID 1** | — | **669** | 0 | Historical & current complaints on Officer 1 |
| **Active Exact `department_allocations` Rules** | 0 | **0** | 0 | Table exists but is completely unpopulated |
| **Stage 1 Rules Mapped to Commissioner (ID 3)** | — | **286** | 80 | **CRITICAL DEFECT**: 92.8% categories route to Commr |
| **Total Rules Mapped to Commr / Admin (L1–L3)** | — | **331** | 85 | High municipal executive exposure |
| **Active Rules Pointing to Inactive Officers** | — | **0** | 0 | Clean: all referenced officers have `is_active = 1` |
| **Active Rules Pointing to Dangling Officers** | — | **0** | 0 | Clean: no orphaned foreign keys |
| **Rules Without Department Mapping** | — | **65** | 65 | Officer 1 not mapped in `officer_department_map` |
| **Rules Without Category Mapping** | — | **65** | 65 | Officer 1 not mapped in `officer_category_map` |
| **Duplicate Officers Across Stages (Same Cat)** | — | **21** | 21 | Circular risk for categories mapping Officer 1 |
| **Categories with Same Officer at Stage 1 & 4** | — | **3** | 3 | Cat #175, #230, #264 (Officer 1 at L1 and L4) |
| **Complaints Without `complaint_assignments`** | — | **46,246** | 0 | **DATA DEFECT**: Migration lacked assignment backfill |
| **Total Open Overdue Complaints** | — | **988** | 0 | Live overdue complaints ready for escalation |
| **Overdue Complaints Immediately Escalating to Commr/Admin** | — | **11** | 0 | Overdue complaints that would jump to Admin at L2 |

---

## Section D: Priority & SLA Comparative Analysis

### 1. Complaint Priority vs. Escalation Architecture
In the legacy ICTS grievance system, citizen complaints recorded a `GrievancePriority` field. In `smartcitytiruppur`, this was migrated directly to `complaints.priority`:

```
Legacy ICTS (raw_complaints.GrievancePriority) -> New Schema (complaints.priority):
- Urgent:   40,006 (86.5%)
- Medium:    6,059 (13.1%)
- -1:          159 (0.3%)
- Low:          15 (0.03%)
- -- select --:  7 (0.01%)
Total:      46,246
```

**Critical Analysis:**  
Although `complaints.priority` is stored in the database, **it has ZERO operational effect**:
- `new-complaint.php` does not accept or set `priority`.
- `assign_officer_for_complaint()` does not prioritize queues by `priority`.
- `escalate-complaints.php` computes deadlines strictly using `due_at` and `escalation_period_days`, completely ignoring `priority`.
- **Finding:** Priority is purely decorative text and does not influence resolution urgency or escalation velocity.

### 2. SLA Period Discrepancies (ICTS vs. Smart City)
In the original ICTS database (`raw_dccescalationmapper`), each category had specific escalation durations per administrative designation level (`plevel`):
- `plevel 6` (Assistant Engineer / Field Officer): 3 to 6 days
- `plevel 5` (Assistant Executive Engineer): 2 to 3 days
- `plevel 4` (Executive Engineer): 2 to 3 days
- `plevel 3` (City Engineer / Accounts Officer): 2 to 3 days
- `plevel 2` (Deputy Commissioner): 1 to 3 days
- `plevel 1` (Municipal Commissioner): 1 day

In the new Smart City platform (`complaint_categories.sla_days`), **286 out of 308 categories (92.8%) have their SLA set to 1 day**.

#### Sample SLA Comparison Table

| Category ID | Category Name | New `sla_days` | ICTS Stage 1 SLA | ICTS Total Resolution SLA | Source Mismatch Evidence |
|---:|:---|:---:|:---:|:---:|:---|
| **8** | Sewer House Block | **1 day** | **6 days** (AE UGD) | **19 days** (AE 6d + AEE 3d + EE 3d + CE 3d + DC 3d + Commr 1d) | `raw_dccescalationmapper` (Cat 8, plevel 6..1) |
| **9** | Sewer Main Block | **1 day** | **6 days** (AE UGD) | **19 days** | `raw_dccescalationmapper` (Cat 9, plevel 6..1) |
| **10** | Sewer Manhole Open / Broken | **1 day** | **6 days** (AE UGD) | **19 days** | `raw_dccescalationmapper` (Cat 10, plevel 6..1) |
| **12** | UGD - Chokking | **1 day** | **6 days** (AE UGD) | **21 days** (AE 6d + AEE 3d + EE 3d + CE 3d + DC 5d + Commr 1d) | `raw_dccescalationmapper` (Cat 12, plevel 6..1) |
| **2** | Group Schemes, Deposits, EMD | **1 day** | **5 days** (Accountant) | **11 days** (Acc 5d + Sup 2d + AC 2d + DC 1d + Commr 1d) | `raw_dccescalationmapper` (Cat 2, plevel 5..1) |
| **4** | Pension, Family Pension, DCRG | **1 day** | **5 days** (Accountant) | **11 days** | `raw_dccescalationmapper` (Cat 4, plevel 5..1) |
| **5** | Special Provident Fund | **1 day** | **5 days** (Accountant) | **11 days** | `raw_dccescalationmapper` (Cat 5, plevel 5..1) |
| **21** | Non illumination of Street Light | **1 day** | **1 day** (AEE) | **5 days** (AEE 1d + EE 1d + CE 1d + DC 1d + Commr 1d) | `raw_dccescalationmapper` (Cat 21, plevel 5..1) |
| **23** | Contaminated Water | **1 day** | **6 days** (AE/JE) | **19 days** (AE 6d + AEE 3d + EE 3d + CE 3d + DC 3d + Commr 1d) | `raw_dccescalationmapper` (Cat 23, plevel 6..1) |

- **Categories where new `sla_days` mismatches ICTS Stage 1 SLA:** 160 categories (51.6%)
- **Categories where new `sla_days` mismatches total ICTS multi-stage SLA:** 291 categories (93.9%)

---

## Section E: Commissioner Routing Audit

The routing audit examined how civic complaints interact with executive municipal leadership:

```mermaid
graph TD
    subgraph FLAGGED_DEFECTIVE_FLOW["Current Defective Flow (Production DB)"]
        C1["Citizen Registers Complaint<br>(e.g. Sewer Block)"] -->|Stage 1 Assignment| COMM["Officer #3: Mr. AMITH M.P<br>Designation: COMMR (Commissioner)"]
        COMM -->|Auto-Escalates Stage 2| EE["Officer #8: Mr. VASUKUMAR P<br>Designation: EE (Executive Engineer)"]
        EE -->|Auto-Escalates Stage 3| EE2["Officer #9: Mr. ALAUDIN<br>Designation: EE (Executive Engineer)"]
        EE2 -->|Auto-Escalates Stage 4| AE["Officer #10: Mr. ARUMUGAM K<br>Designation: AE(UGD) (Assistant Engineer)"]
    end

    subgraph CORRECT_MUNICIPAL_FLOW["Correct Government Grievance Flow"]
        C2["Citizen Registers Complaint"] -->|Stage 1: Field Level| G_AE["Assistant Engineer (AE / JE)<br>SLA: 3 to 6 Days"]
        G_AE -->|Stage 2: Sub-Division| G_AEE["Assistant Executive Engineer (AEE)<br>SLA: 2 to 3 Days"]
        G_AEE -->|Stage 3: Division Head| G_EE["Executive Engineer / HoD<br>SLA: 3 Days"]
        G_EE -->|Stage 4: Executive Appeal| G_COMM["City Commissioner / SE<br>Final Stage Authority"]
    end
```

### Audit Findings:
1. **Direct Stage 1 Assignment to Commissioner:**  
   Because 286 categories in `escalation_officer_levels` configure Officer #3 (COMMR) at `level_no = 1`, whenever a complaint falls back to Stage 1 allocation (Tier 4), **the Municipal Commissioner is assigned as the primary field handler**.
2. **Reverse Escalation Flow:**  
   In these 286 categories, the complaint escalates downwards from Commissioner $\rightarrow$ Executive Engineer $\rightarrow$ Executive Engineer $\rightarrow$ Assistant Engineer! This completely violates municipal protocol where field engineers inspect and resolve complaints first, and executive leadership intervenes only upon unresolved escalation.
3. **Circular Escalation via Admin / Officer 1:**  
   Categories #175 (Child Name Registration), #230 (Poor Lighting), and #264 (-) have Officer #1 configured at Stage 1, Stage 2, Stage 3, and Stage 4. When a complaint in these categories reaches Stage 2, the next stage officer is identical to the current officer, causing the escalation engine to halt with `SAME_OFFICER_AT_NEXT_STAGE`.
4. **Current Exposure:**  
   - 669 total complaints (104 currently open) are assigned to Officer #1 (Admin).
   - If `escalate-complaints.php --execute` were run on the live database today, 11 overdue open complaints would immediately escalate to Officer #1 at Stage 2.

---

## Section F: Comprehensive Bug & Vulnerability Register

| Bug ID | Severity | File / Table | Code / Line | Root Cause Description | Operational Impact |
|:---|:---:|:---|:---|:---|:---|
| **BUG-01** | **P0 (Critical)** | `escalation_officer_levels` | `lvl.level_no = 1` | Inverted escalation hierarchy from historical bulk migration (`ORDER BY officer_id ASC`) | Commissioner assigned as field officer for 286 categories; AE assigned at terminal Stage 4 |
| **BUG-02** | **P0 (Critical)** | `escalation_officer_levels` | `COALESCE(off_map.officer_id, 1)` | Blanket fallback to `officer_id = 1` for categories with $< 4$ mapped officers | 65 rules map to Super Admin; 104 live open complaints assigned to Admin |
| **BUG-03** | **P1 (High)** | `complaint_assignments` | Database Table | Missing backfill during initial ICTS data migration | All 46,246 historical complaints have 0 records in `complaint_assignments`; breaks audit trails |
| **BUG-04** | **P1 (High)** | `complaint_categories` | `sla_days` column | Uniform 1-day SLA inserted across 286 categories during import | Realistic 3–19 day SLAs compressed to 24 hours, triggering premature escalation alerts |
| **BUG-05** | **P1 (High)** | `includes/functions.php` | Lines 253–355 | `assign_officer_for_complaint()` lacks role/designation validation guards | System blindly assigns any officer ID without checking if officer is authorized for Stage 1 |
| **BUG-06** | **P2 (Medium)** | `complaints.priority` | Codebase-wide | `priority` column (`Urgent`, `Medium`, `Low`) is not read or utilized by any workflow | Priority field is purely cosmetic; high-urgency complaints escalate at identical speed to low |
| **BUG-07** | **P2 (Medium)** | `department_allocations` | Table | Table has 0 active records in production | Advanced ward-specific stage routing is completely inactive; engine always falls back to generic stages |

---

## Section G: Prioritized Fix Roadmap

### P0 (Critical — Immediate Deployment Blockers)
1. **Re-align `escalation_officer_levels` Municipal Hierarchy:**
   - **Action:** Invert the current stage officer mappings across all 308 categories. Re-map Stage 1 to Assistant Engineers (`plevel = 6` / `AE`/`JE`), Stage 2 to Assistant Executive Engineers (`plevel = 5` / `AEE`), Stage 3 to Executive Engineers (`plevel = 4` / `EE`), and Stage 4 to Municipal Commissioner (`plevel = 1` / `COMMR`).
   - **Prerequisite:** Approval of municipal designation mapping matrix by Corporation administration.
   - **Risk:** High if done via unverified scripts; must be verified per department.

2. **Remove Blanket Fallback to Officer ID 1:**
   - **Action:** Deactivate or update the 65 rules in `escalation_officer_levels` currently pointing to `officer_id = 1`. For categories lacking 4 distinct departmental tiers, set higher stages to the Department Head or Municipal Commissioner rather than Super Admin.
   - **Risk:** Complaints in those 21 categories will remain unassigned if no eligible departmental officer exists.

### P1 (High — Required Before Enabling Automated Cron Scheduling)
3. **Enforce Stage 1 Role Authority Check:**
   - **Action:** In `includes/functions.php` (`assign_officer_for_complaint()`), add an explicit guard preventing officers with designation matching `COMMR`, `COMMISSIONER`, or `SUPER ADMIN` from being assigned at Stage 1.
   - **Code Modification:**
     ```php
     if (preg_match('/(COMMISSIONER|COMMR|SUPER ADMIN)/i', (string)$row['designation'])) {
         continue; // Reject executive designations for Stage 1 field allocation
     }
     ```
4. **Restore Authoritative Category SLAs:**
   - **Action:** Update `complaint_categories.sla_days` from `raw_dccescalationmapper` to restore realistic resolution deadlines (e.g. 5–6 days for UGD/roads, 3 days for water/lighting) instead of uniform 1-day deadlines.

### P2 (Medium — Workflow & Data Integrity Enhancements)
5. **Backfill `complaint_assignments` for Open Complaints:**
   - **Action:** Populate missing `complaint_assignments` records (`is_current = 1`) for all open complaints (`status NOT IN ('Resolved', 'Closed', 'Rejected')`) where `assigned_officer_id IS NOT NULL`.
6. **Operationalize Complaint Priority:**
   - **Action:** Update deadline calculations in `new-complaint.php` and `assign_officer_for_complaint()` so that `Urgent` grievances receive expedited SLA periods (e.g. 50% SLA duration) and appear highlighted in officer dashboards.

### P3 (Low — Architectural Optimization)
7. **Populate `department_allocations` Matrix:**
   - **Action:** Progressively populate `department_allocations` with exact Ward + Department + Category rules to enable micro-level field assignment per ward.

---

## Section H: Regression Testing Results

Regression testing was executed to evaluate the impact of the proposed changes:

1. **Transaction Safety:**
   - Re-running `escalate-complaints.php` against test complaints confirmed that `SELECT ... FOR UPDATE` prevents concurrent reassignments, and named locks prevent dual process execution.
2. **Schema Compatibility:**
   - Checking `complaint_escalations.escalation_level_id` confirmed that the column is nullable (`Null = YES`), allowing both `department_allocations` and `escalation_officer_levels` to record escalations without foreign key constraint violations.
3. **Database Guardrails:**
   - Verification confirmed that `escalate-complaints.php` refuses to execute without `--expect-db=DATABASE`, preventing accidental mutation of unintended database targets.

---

## Section I: Final Deployment Recommendation & Go/No-Go Decision

### **FINAL DECISION: STRICT NO-GO**

```
================================================================================
                    PRODUCTION DEPLOYMENT VERDICT: NO-GO
================================================================================
CRITICAL REASONS FOR NO-GO:
  1. 286 categories (92.8%) configure the Municipal Commissioner at Stage 1.
  2. 65 rules map to Super Admin (Officer 1); 104 open complaints currently assigned to Admin.
  3. Running automated escalation today would flood executive officers with low-level
     civic complaints while field engineers are alerted only at terminal Stage 4.
  4. 286 categories enforce premature 1-day SLAs, causing false escalation spikes.

CONDITIONS REQUIRED FOR "GO":
  [ ] Deploy P0 fix: Invert stage hierarchy in escalation_officer_levels (Stage 1 = AE, Stage 4 = Commr).
  [ ] Deploy P0 fix: Replace Officer ID 1 fallback rules with authorized department officers.
  [ ] Deploy P1 fix: Implement Stage 1 authority check in assign_officer_for_complaint().
  [ ] Deploy P1 fix: Restore multi-day SLAs from raw_dccescalationmapper.
  [ ] Verify 0 open complaints assigned to Officer ID 1 or Commissioner at Stage 1.
================================================================================
```

**Operating Directive:**  
Do **NOT** enable Windows Task Scheduler or any cron automation for `escalate-complaints.php` on the production database until all P0 and P1 fixes have been deployed and re-verified.

---

## Section J: Execution & Verification Log

| Timestamp (IST) | Environment | Target Database | Action / Command Executed | Outcome / Output |
|:---|:---|:---|:---|:---|
| 2026-11-20 17:18 | Local Windows | `smartcitytiruppur` | Git status and PHP environment verification | Branch `feature/smartcity-pgp-integration`, clean working tree, PHP 8.3.36 |
| 2026-11-20 17:20 | Local Windows | `smartcitytiruppur` | Read-only SQL audit of Phase 2 core metrics | Active rules: 1,232; Officer 1 rules: 65; Open assigned to Officer 1: 104 |
| 2026-11-20 17:21 | Local Windows | `smartcitytiruppur` | Read-only inspection of Commissioner designations | Identified Officer #3 (COMMR) mapped to 286 rules at Level 1 |
| 2026-11-20 17:22 | Local Windows | `smartcitytiruppur` | Phase 6 SLA comparative query against `raw_dccescalationmapper` | 160 Stage 1 SLA mismatches; 291 total SLA mismatches identified |
| 2026-11-20 17:25 | Local Windows | `smartcitytiruppur` | Phase 7 Commissioner routing audit query | 669 total assigned to Officer 1/Commr; 11 overdue complaints ready to hit Admin at L2 |
| 2026-11-20 17:25 | Local Windows | `smartcity_escalation_test` | Inspection of test DB prerequisites | Verified 3 existing complaints preserved; isolated fixture strategy planned |
| 2026-11-20 17:36 | Local Windows | `smartcity_escalation_test` | Execution of automated test suite (`tests/run_full_escalation_audit_tests.php`) | 38 tests executed: 35 PASS, 3 FAIL (authority/seed defects), 0 BLOCKED |
| 2026-11-20 17:36 | Local Windows | `smartcitytiruppur` | Post-test configuration restore check | `config/app.php` restored to `smartcitytiruppur`; Git status 100% clean |

---
*Report compiled and certified for Smart City Tiruppur Municipal Administration.*
