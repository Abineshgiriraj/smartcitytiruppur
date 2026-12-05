
-- Run once on the intended smartcitytiruppur database, before deploying the PHP.
-- Additive tables only. Existing complaints and their status/history are untouched.
CREATE TABLE IF NOT EXISTS complaint_view_rollout (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  baseline_complaint_id BIGINT UNSIGNED NOT NULL,
  enabled_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS complaint_first_views (
  complaint_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  first_viewed_by BIGINT UNSIGNED NOT NULL,
  first_viewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_first_view_actor (first_viewed_by, first_viewed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Run during a controlled deployment, with registration quiescent.
-- Re-running does not change the baseline.
INSERT INTO complaint_view_rollout (id, baseline_complaint_id, enabled_at)
SELECT 1, COALESCE(MAX(id),0), NOW() FROM complaints
ON DUPLICATE KEY UPDATE id=complaint_view_rollout.id;
