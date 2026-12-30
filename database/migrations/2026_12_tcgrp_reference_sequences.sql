-- Additive, re-runnable migration for TCGRP{ZZ}{WW}{YYYY}{NNNNN} complaint references.
-- Preserves all existing complaints.reference_no values and leaves the legacy
-- complaint_reference_sequence (singular) table untouched.

ALTER TABLE complaints
    MODIFY COLUMN reference_no VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS complaint_reference_sequences (
    year_key SMALLINT UNSIGNED NOT NULL PRIMARY KEY,
    last_seq INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Annual city-wide TCGRP complaint sequence counter; legacy complaint_reference_sequence is untouched.';
