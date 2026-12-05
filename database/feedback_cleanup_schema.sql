-- Safe Feedback Cleanup Archive and Historical Exclusion Schema
-- Executed only when approved cleanup is applied; raw tables are never deleted or altered.

CREATE TABLE IF NOT EXISTS `feedback_cleanup_archive` (
  `archive_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `batch_id` varchar(64) NOT NULL,
  `original_id` bigint(20) unsigned NOT NULL,
  `name` varchar(250) NOT NULL,
  `mobile_no` varchar(15) NOT NULL,
  `email` varchar(250) DEFAULT NULL,
  `complaint_id` bigint(20) unsigned DEFAULT NULL,
  `rating` tinyint(3) unsigned DEFAULT NULL,
  `feedback_text` longtext NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `classification` varchar(50) NOT NULL,
  `sub_category` varchar(64) DEFAULT NULL,
  `removal_reason` varchar(500) NOT NULL,
  `raw_userfeedback_id` bigint(20) DEFAULT NULL,
  `raw_name_snapshot` longtext DEFAULT NULL,
  `raw_phone_snapshot` longtext DEFAULT NULL,
  `archived_by` varchar(120) DEFAULT 'cli_feedback_audit_tool',
  `archived_at` datetime NOT NULL DEFAULT current_timestamp(),
  `restored_at` datetime DEFAULT NULL,
  PRIMARY KEY (`archive_id`),
  UNIQUE KEY `uk_feedback_archive_batch_orig` (`batch_id`, `original_id`),
  KEY `idx_feedback_archive_orig` (`original_id`),
  KEY `idx_feedback_archive_class` (`classification`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `feedback_historical_exclusions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `source_table` varchar(50) NOT NULL,
  `source_id` bigint(20) NOT NULL,
  `classification` varchar(50) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `batch_id` varchar(64) DEFAULT NULL,
  `excluded_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_feedback_excl_source` (`source_table`, `source_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
