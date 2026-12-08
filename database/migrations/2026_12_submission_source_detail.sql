-- Additive migration for MariaDB. Select the intended database first.
ALTER TABLE complaints ADD COLUMN IF NOT EXISTS submission_source_detail VARCHAR(255) NULL DEFAULT NULL AFTER source;
