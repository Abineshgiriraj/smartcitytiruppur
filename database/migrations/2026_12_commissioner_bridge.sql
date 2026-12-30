-- Additive, re-runnable migration for Commissioner Portal -> SmartCity bridge idempotency.
-- Preserves all existing complaints, uploads, and legacy records.

CREATE TABLE IF NOT EXISTS commissioner_inspection_links (
    inspection_id VARCHAR(64) NOT NULL PRIMARY KEY,
    complaint_id BIGINT UNSIGNED NOT NULL,
    reference_no VARCHAR(32) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_commr_link_complaint (complaint_id),
    KEY idx_commr_link_ref (reference_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Idempotency link mapping unique Commissioner inspection IDs to booked SmartCity complaints.';
