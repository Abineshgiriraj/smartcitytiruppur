-- Additive migration. Run on the selected smartcitytiruppur database BEFORE deploying the updated complaint form.
-- No changes to existing complaint or officer records.
CREATE TABLE IF NOT EXISTS complaint_registration_activity (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    complaint_id BIGINT UNSIGNED NOT NULL,
    registered_by_user_id INT UNSIGNED NULL,
    registered_by_name VARCHAR(150) NULL,
    registered_by_role VARCHAR(50) NULL,
    registration_channel VARCHAR(30) NOT NULL,
    submission_source VARCHAR(50) NOT NULL DEFAULT 'Website',
    registered_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_registration_complaint (complaint_id),
    KEY idx_registration_date (registration_channel, registered_at),
    KEY idx_registration_staff (registered_by_user_id, registered_at),
    KEY idx_registration_role (registered_by_role, registered_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Deliberately preserve original actor ID and name/role snapshots even if a login is later deleted.
