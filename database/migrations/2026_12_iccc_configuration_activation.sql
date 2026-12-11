-- Additive local activation audit; existing officer handover migration also required.
CREATE TABLE IF NOT EXISTS iccc_configuration_activations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 order_reference VARCHAR(255) NOT NULL,
 approved_by INT UNSIGNED NOT NULL,
 applied_at DATETIME NOT NULL,
 plan_json LONGTEXT NOT NULL,
 KEY idx_iccc_activation_date(applied_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
