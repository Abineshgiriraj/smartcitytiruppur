-- Additive draft-only configuration workspace. No existing table is changed.
-- Does not install routing triggers, publish versions, or bind complaints.
CREATE TABLE IF NOT EXISTS routing_configuration_drafts (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 source_type VARCHAR(12) NOT NULL,
 order_reference VARCHAR(255) NOT NULL,
 effective_date DATE NOT NULL,
 source_sha256 CHAR(64) NOT NULL,
 created_by INT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id), KEY idx_rcd_created(created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS routing_configuration_draft_rows (
 draft_id BIGINT UNSIGNED NOT NULL,
 row_no INT UNSIGNED NOT NULL,
 department_id INT UNSIGNED NOT NULL,
 category_id INT UNSIGNED NOT NULL,
 zone_id INT UNSIGNED NOT NULL,
 ward_id INT UNSIGNED NOT NULL,
 stage_no TINYINT UNSIGNED NOT NULL,
 new_officer_id INT UNSIGNED NOT NULL,
 previous_officer_id INT UNSIGNED NULL,
 previous_rule_id BIGINT UNSIGNED NULL,
 period_days INT UNSIGNED NOT NULL,
 eligibility_now TINYINT UNSIGNED NOT NULL,
 PRIMARY KEY(draft_id,row_no),
 UNIQUE KEY uq_rcdr_slot(draft_id,department_id,category_id,zone_id,ward_id,stage_no),
 CONSTRAINT fk_rcdr_draft FOREIGN KEY(draft_id) REFERENCES routing_configuration_drafts(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
