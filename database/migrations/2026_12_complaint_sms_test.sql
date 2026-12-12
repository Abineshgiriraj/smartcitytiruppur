CREATE TABLE IF NOT EXISTS complaint_sms_test_queue (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 complaint_id BIGINT UNSIGNED NOT NULL,
 officer_id BIGINT UNSIGNED NOT NULL,
 recipient_type ENUM('Public','Officer') NOT NULL,
 event_type ENUM('public','allocation','escalation') NOT NULL,
 stage_no TINYINT UNSIGNED NOT NULL,
 destination VARCHAR(15) NOT NULL,
 message TEXT NOT NULL,
 status ENUM('Queued','Blocked','Processing','Simulated','Accepted','Failed','Unknown') NOT NULL DEFAULT 'Queued',
 result_code VARCHAR(100) NULL,
 provider_message_id VARCHAR(100) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 processed_at DATETIME NULL,
 UNIQUE KEY uk_sms_test_event(complaint_id,event_type,stage_no),
 KEY idx_sms_test_status(status,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
