-- ============================================================================
-- Ungalin Nanban (உங்களின் நண்பன்) - Phase 2 Database Migration
-- File: backend/database/migrations/002_phase2_email_otp_auth.sql
-- Purpose: Safe, non-destructive migration for Email OTP Authentication,
--          User Registration, Verification References, Sessions & Rate Limits
-- ============================================================================

SET NAMES utf8mb4;
USE `if0_40257526_ungalinnanban`;

-- ----------------------------------------------------------------------------
-- 1. Safely update `users` table without deleting existing data
-- ----------------------------------------------------------------------------
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `email_verified_at` DATETIME DEFAULT NULL AFTER `email`,
  ADD COLUMN IF NOT EXISTS `mobile_number` VARCHAR(20) DEFAULT NULL AFTER `email_verified_at`,
  ADD COLUMN IF NOT EXISTS `preferred_language` ENUM('ta', 'en') NOT NULL DEFAULT 'ta' AFTER `district_id`,
  ADD COLUMN IF NOT EXISTS `account_status` ENUM('active', 'suspended', 'pending', 'deactivated') NOT NULL DEFAULT 'active' AFTER `preferred_language`;

-- Migrate any existing phone values into mobile_number if mobile_number is null
UPDATE `users` SET `mobile_number` = `phone` WHERE `mobile_number` IS NULL AND `phone` IS NOT NULL;
UPDATE `users` SET `email_verified_at` = `created_at` WHERE `is_email_verified` = 1 AND `email_verified_at` IS NULL;

-- Ensure index on account_status and created_at for Admin statistics
ALTER TABLE `users`
  ADD INDEX IF NOT EXISTS `idx_users_account_status` (`account_status`),
  ADD INDEX IF NOT EXISTS `idx_users_email_verified_at` (`email_verified_at`),
  ADD INDEX IF NOT EXISTS `idx_users_created_at` (`created_at`);

-- ----------------------------------------------------------------------------
-- 2. Table: `email_otps`
-- Stores ONLY password_hash() of the 6-digit OTP; never plain-text OTP
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `email_otps` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(191) NOT NULL,
  `otp_hash` VARCHAR(255) NOT NULL COMMENT 'Bcrypt/Argon2id hash of the 6-digit OTP',
  `purpose` ENUM('login_or_register', 'login', 'register') NOT NULL DEFAULT 'login_or_register',
  `expires_at` DATETIME NOT NULL,
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 5,
  `is_invalidated` TINYINT(1) NOT NULL DEFAULT 0,
  `verified_at` DATETIME DEFAULT NULL,
  `request_ip` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_email_otps_email_active` (`email`, `is_invalidated`, `verified_at`, `expires_at`),
  KEY `idx_email_otps_created_at` (`email`, `created_at`),
  KEY `idx_email_otps_ip_created` (`request_ip`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Table: `registration_verifications`
-- Short-lived, single-use verification reference after a new user verifies OTP
-- Stores ONLY SHA-256 hash of verification_reference
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `registration_verifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(191) NOT NULL,
  `reference_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 hash of the single-use verification_reference',
  `otp_id` BIGINT UNSIGNED NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `consumed_at` DATETIME DEFAULT NULL,
  `request_ip` VARCHAR(45) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_reg_verifications_ref_hash` (`reference_hash`),
  KEY `idx_reg_verifications_email` (`email`, `consumed_at`, `expires_at`),
  CONSTRAINT `fk_reg_verifications_otp`
    FOREIGN KEY (`otp_id`) REFERENCES `email_otps` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Table: `user_sessions`
-- Stores ONLY SHA-256 hash of bearer session token; raw token returned once
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_sessions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 hash of raw bearer token; raw token is never stored',
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `last_used_at` DATETIME DEFAULT NULL,
  `revoked_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_sessions_token_hash` (`token_hash`),
  KEY `idx_user_sessions_user_active` (`user_id`, `revoked_at`, `expires_at`),
  CONSTRAINT `fk_user_sessions_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. Table: `auth_rate_limits`
-- Tracks rate-limit events by scope (ip, email) and action
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `auth_rate_limits` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `rate_key` VARCHAR(255) NOT NULL COMMENT 'Hashed or normalized scope key e.g. otp_req:ip:127.0.0.1',
  `action` VARCHAR(50) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_auth_rate_limits_lookup` (`rate_key`, `action`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
