-- FMS mobile app: sign-in tokens table.
--
-- Same table the migration 2026_12_15_000001_create_mobile_api_tokens_table
-- creates. Use ONE of the two, not both:
--   php artisan migrate --path=database/migrations/2026_12_15_000001_create_mobile_api_tokens_table.php
-- or paste this file into phpMyAdmin > SQL.

CREATE TABLE IF NOT EXISTS `mobile_api_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) DEFAULT NULL,
  `token` char(64) NOT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mobile_api_tokens_token_unique` (`token`),
  KEY `mobile_api_tokens_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Record it as run, so a later "php artisan migrate" does not try to create it again.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_15_000001_create_mobile_api_tokens_table',
       (SELECT COALESCE(MAX(`m`.`batch`), 0) + 1 FROM `migrations` AS `m`)
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `migrations` AS `e` WHERE `e`.`migration` = '2026_12_15_000001_create_mobile_api_tokens_table'
);
