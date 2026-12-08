-- Additive only. Select the intended local database and back it up first.
CREATE TABLE IF NOT EXISTS officer_transfers (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 source_officer_id INT UNSIGNED NOT NULL,
 reason VARCHAR(60) NOT NULL,
 remarks VARCHAR(500) NOT NULL DEFAULT '',
 method VARCHAR(20) NOT NULL,
 selection_scope VARCHAR(20) NOT NULL,
 disposition VARCHAR(20) NOT NULL,
 approved_by INT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL,
 routing_changes LONGTEXT NOT NULL,
 KEY idx_transfer_source (source_officer_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS officer_transfer_complaints (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 transfer_id BIGINT UNSIGNED NOT NULL,
 complaint_id BIGINT UNSIGNED NOT NULL,
 previous_officer_id INT UNSIGNED NOT NULL,
 new_officer_id INT UNSIGNED NOT NULL,
 previous_assignment_id BIGINT UNSIGNED NOT NULL,
 new_assignment_id BIGINT UNSIGNED NOT NULL,
 original_status VARCHAR(50) NOT NULL,
 escalation_stage TINYINT UNSIGNED NOT NULL,
 original_stage_started_at DATETIME NOT NULL,
 original_due_at DATETIME NULL,
 transferred_at DATETIME NOT NULL,
 UNIQUE KEY uk_handover_assignment (new_assignment_id),
 KEY idx_handover_complaint (complaint_id,transferred_at),
 CONSTRAINT fk_handover_batch FOREIGN KEY (transfer_id) REFERENCES officer_transfers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
