-- ============================================================================
-- Ungalin Nanban (உங்களின் நண்பன்) - Phase 6 Database Migration
-- File: backend/database/migrations/006_phase6_agriculture_livestock.sql
-- Purpose: Non-destructive migration for Phase 6 Agriculture, Livestock,
--          Weather Alert Logs, User Notification Preferences, and Marketplace
--          extensions (location_address, sold status).
-- ============================================================================

SET NAMES utf8mb4;
USE `if0_40257526_ungalinnanban`;

-- ----------------------------------------------------------------------------
-- 1. Extend `marketplace_listings` to support `sold` status and `location_address`
-- ----------------------------------------------------------------------------
ALTER TABLE `marketplace_listings`
  MODIFY COLUMN `approval_status` ENUM('pending', 'approved', 'rejected', 'inactive', 'correction_requested', 'sold') NOT NULL DEFAULT 'pending',
  ADD COLUMN IF NOT EXISTS `location_address` VARCHAR(255) DEFAULT NULL AFTER `district_id`;

-- ----------------------------------------------------------------------------
-- 2. Table: `user_livestock` (Personal Livestock Records)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_livestock` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `animal_name` VARCHAR(120) NOT NULL COMMENT 'Animal name or identifier tag',
  `animal_type` VARCHAR(80) NOT NULL COMMENT 'goat, cow, chicken, or other',
  `date_of_birth` DATE DEFAULT NULL,
  `breed` VARCHAR(120) DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_livestock_user` (`user_id`, `animal_type`),
  CONSTRAINT `fk_user_livestock_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Table: `livestock_reminders` (Personal Livestock Vaccination & Care Reminders)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `livestock_reminders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `animal_id` BIGINT UNSIGNED NOT NULL,
  `reminder_name` VARCHAR(180) NOT NULL COMMENT 'Vaccine or veterinarian instruction name',
  `due_date` DATE NOT NULL,
  `reminder_time` TIME NOT NULL DEFAULT '08:00:00',
  `notes` TEXT DEFAULT NULL,
  `status` ENUM('pending', 'completed', 'cancelled') NOT NULL DEFAULT 'pending',
  `completed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_livestock_reminders_user_due` (`user_id`, `status`, `due_date`),
  KEY `idx_livestock_reminders_animal` (`animal_id`),
  CONSTRAINT `fk_livestock_reminders_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_livestock_reminders_animal`
    FOREIGN KEY (`animal_id`) REFERENCES `user_livestock` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Table: `user_notification_preferences`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_notification_preferences` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `rain_alerts` TINYINT(1) NOT NULL DEFAULT 1,
  `lightning_alerts` TINYINT(1) NOT NULL DEFAULT 1,
  `market_price_alerts` TINYINT(1) NOT NULL DEFAULT 1,
  `daily_spoken_market_prices` TINYINT(1) NOT NULL DEFAULT 1,
  `scheme_deadline_alerts` TINYINT(1) NOT NULL DEFAULT 1,
  `vaccination_camp_alerts` TINYINT(1) NOT NULL DEFAULT 1,
  `livestock_reminder_alerts` TINYINT(1) NOT NULL DEFAULT 1,
  `marketplace_status_alerts` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_notif_prefs_user` (`user_id`),
  CONSTRAINT `fk_user_notif_prefs_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. Table: `weather_alert_logs`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `weather_alert_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `district_id` SMALLINT UNSIGNED DEFAULT NULL,
  `latitude` DECIMAL(10,7) NOT NULL,
  `longitude` DECIMAL(10,7) NOT NULL,
  `provider_name` VARCHAR(80) NOT NULL,
  `weather_condition` VARCHAR(120) NOT NULL,
  `temperature_c` DECIMAL(5,2) DEFAULT NULL,
  `humidity_percent` TINYINT UNSIGNED DEFAULT NULL,
  `rain_probability_percent` TINYINT UNSIGNED DEFAULT NULL,
  `wind_speed_kmh` DECIMAL(6,2) DEFAULT NULL,
  `rain_alert_active` TINYINT(1) NOT NULL DEFAULT 0,
  `lightning_alert_active` TINYINT(1) NOT NULL DEFAULT 0,
  `alert_summary_en` VARCHAR(500) DEFAULT NULL,
  `alert_summary_ta` VARCHAR(500) DEFAULT NULL,
  `forecast_time` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_weather_logs_district_created` (`district_id`, `created_at`),
  CONSTRAINT `fk_weather_logs_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
