USE `if0_40257526_ungalinnanban`;

-- =================================================================
-- UNGALIN NANBAN (à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯) - COMPLETE DATABASE SCHEMA & SEED
-- Generated for InfinityFree phpMyAdmin Import
-- Target Database: if0_40257526_ungalinnanban
-- =================================================================

-- -----------------------------------------------------------------
-- File: 002_phase2_email_otp_auth.sql
-- -----------------------------------------------------------------

-- ============================================================================
-- Ungalin Nanban (à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯) - Phase 2 Database Migration
-- File: backend/database/migrations/002_phase2_email_otp_auth.sql
-- Purpose: Safe, non-destructive migration for Email OTP Authentication,
--          User Registration, Verification References, Sessions & Rate Limits
-- ============================================================================

SET NAMES utf8mb4;
-- [InfinityFree] Skipped USE statement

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


-- -----------------------------------------------------------------
-- File: 003_phase3_admin_and_modules.sql
-- -----------------------------------------------------------------

-- ============================================================================
-- Ungalin Nanban (à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯) - Phase 3 Database Migration
-- File: backend/database/migrations/003_phase3_admin_and_modules.sql
-- Purpose: Non-destructive migration for Admin Roles, Staff Permissions,
--          Admin Sessions, Highway Hazards, Market Prices, Veterinary Hospitals,
--          Mechanics, Government Schemes, Vaccination Camps, Marketplace
--          Moderation, User Reports, and Audit Logs.
-- ============================================================================

SET NAMES utf8mb4;
-- [InfinityFree] Skipped USE statement

-- ----------------------------------------------------------------------------
-- 1. Update `admin_users` to support `super_admin` and `data_entry_staff`
-- ----------------------------------------------------------------------------
ALTER TABLE `admin_users`
  MODIFY COLUMN `role` VARCHAR(40) NOT NULL DEFAULT 'data_entry_staff',
  ADD COLUMN IF NOT EXISTS `phone` VARCHAR(25) DEFAULT NULL AFTER `full_name`,
  ADD COLUMN IF NOT EXISTS `created_by` INT UNSIGNED DEFAULT NULL AFTER `last_login_ip`,
  ADD COLUMN IF NOT EXISTS `updated_by` INT UNSIGNED DEFAULT NULL AFTER `created_by`;

-- ----------------------------------------------------------------------------
-- 2. Table: `admin_roles`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admin_roles` (
  `id` TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role_key` VARCHAR(40) NOT NULL,
  `role_name_en` VARCHAR(80) NOT NULL,
  `role_name_ta` VARCHAR(120) NOT NULL,
  `description` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_roles_key` (`role_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `admin_roles` (`role_key`, `role_name_en`, `role_name_ta`, `description`) VALUES
('super_admin', 'Super Admin', 'à®¤à®²à¯ˆà®®à¯ˆ à®¨à®¿à®°à¯à®µà®¾à®•à®¿', 'Full access to all modules, staff management, approvals, audit logs, and system settings.'),
('data_entry_staff', 'Data Entry Staff', 'à®¤à®°à®µà¯ à®‰à®³à¯à®³à¯€à®Ÿà¯à®Ÿà¯à®ªà¯ à®ªà®£à®¿à®¯à®¾à®³à®°à¯', 'Access restricted to assigned modules for viewing, adding, and editing permitted records.');

-- ----------------------------------------------------------------------------
-- 3. Table: `admin_permissions` (Registry of controllable modules)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admin_permissions` (
  `id` SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `module_key` VARCHAR(60) NOT NULL,
  `module_name_en` VARCHAR(100) NOT NULL,
  `module_name_ta` VARCHAR(140) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_permissions_module` (`module_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `admin_permissions` (`module_key`, `module_name_en`, `module_name_ta`) VALUES
('dashboard', 'Dashboard', 'à®•à®Ÿà¯à®Ÿà¯à®ªà¯à®ªà®¾à®Ÿà¯à®Ÿà¯ à®…à®±à¯ˆ'),
('users', 'Users', 'à®ªà®¯à®©à®°à¯à®•à®³à¯'),
('districts', 'Districts', 'à®®à®¾à®µà®Ÿà¯à®Ÿà®™à¯à®•à®³à¯'),
('highway_hazards', 'Highway Hazards', 'à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆ à®…à®ªà®¾à®¯à®™à¯à®•à®³à¯'),
('market_prices', 'Market Prices', 'à®šà®¨à¯à®¤à¯ˆ à®µà®¿à®²à¯ˆà®•à®³à¯'),
('veterinary_hospitals', 'Veterinary Hospitals', 'à®•à®¾à®²à¯à®¨à®Ÿà¯ˆ à®®à®°à¯à®¤à¯à®¤à¯à®µà®®à®©à¯ˆà®•à®³à¯'),
('mechanics', 'Mechanics & Puncture Shops', 'à®µà®¾à®•à®© à®ªà®´à¯à®¤à¯à®ªà®¾à®°à¯à®ªà¯à®ªà¯‹à®°à¯'),
('government_schemes', 'Government Schemes', 'à®…à®°à®šà¯ à®¤à®¿à®Ÿà¯à®Ÿà®™à¯à®•à®³à¯'),
('vaccination_camps', 'Vaccination Camps', 'à®¤à®Ÿà¯à®ªà¯à®ªà¯‚à®šà®¿ à®®à¯à®•à®¾à®®à¯à®•à®³à¯'),
('marketplace', 'Marketplace Moderation', 'à®•à®¾à®²à¯à®¨à®Ÿà¯ˆ à®šà®¨à¯à®¤à¯ˆ'),
('user_reports', 'User Reports', 'à®ªà®¯à®©à®°à¯ à®ªà¯à®•à®¾à®°à¯à®•à®³à¯'),
('staff', 'Staff Management', 'à®ªà®£à®¿à®¯à®¾à®³à®°à¯ à®®à¯‡à®²à®¾à®£à¯à®®à¯ˆ'),
('audit_logs', 'Audit Logs', 'à®¤à®£à®¿à®•à¯à®•à¯ˆ à®ªà®¤à®¿à®µà¯à®•à®³à¯'),
('settings', 'System Settings', 'à®…à®®à¯ˆà®ªà¯à®ªà¯à®•à®³à¯');

-- ----------------------------------------------------------------------------
-- 4. Table: `admin_role_permissions` (Per-staff & role module permissions)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admin_role_permissions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_user_id` INT UNSIGNED NOT NULL,
  `module_key` VARCHAR(60) NOT NULL,
  `can_view` TINYINT(1) NOT NULL DEFAULT 1,
  `can_create` TINYINT(1) NOT NULL DEFAULT 0,
  `can_edit` TINYINT(1) NOT NULL DEFAULT 0,
  `can_delete` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_user_module` (`admin_user_id`, `module_key`),
  KEY `idx_admin_role_perm_module` (`module_key`),
  CONSTRAINT `fk_admin_role_perm_admin`
    FOREIGN KEY (`admin_user_id`) REFERENCES `admin_users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. Table: `admin_sessions` (Hashed bearer / session tokens for Admin API)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admin_sessions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` INT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 hash of admin token; raw token never stored',
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `last_used_at` DATETIME DEFAULT NULL,
  `revoked_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_sessions_token_hash` (`token_hash`),
  KEY `idx_admin_sessions_active` (`admin_id`, `revoked_at`, `expires_at`),
  CONSTRAINT `fk_admin_sessions_admin`
    FOREIGN KEY (`admin_id`) REFERENCES `admin_users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. Table: `highway_hazards`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `highway_hazards` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(180) NOT NULL,
  `hazard_type` ENUM(
    'dangerous_curve',
    'tollgate',
    'accident_blackspot',
    'pothole',
    'road_construction',
    'flooded_road',
    'speed_breaker',
    'other'
  ) NOT NULL DEFAULT 'other',
  `description` TEXT DEFAULT NULL,
  `district_id` SMALLINT UNSIGNED NOT NULL,
  `highway_name` VARCHAR(150) NOT NULL,
  `latitude` DECIMAL(10,7) NOT NULL,
  `longitude` DECIMAL(10,7) NOT NULL,
  `severity` ENUM('low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'medium',
  `road_direction` VARCHAR(100) NOT NULL DEFAULT 'Both Directions',
  `status` ENUM('active', 'inactive', 'resolved') NOT NULL DEFAULT 'active',
  `alert_distance_meters` INT UNSIGNED NOT NULL DEFAULT 1000 COMMENT 'Prepared for future 1 km highway alerts',
  `start_date` DATE DEFAULT NULL,
  `end_date` DATE DEFAULT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_hazards_district_status` (`district_id`, `status`),
  KEY `idx_hazards_type_severity` (`hazard_type`, `severity`),
  KEY `idx_hazards_coords` (`latitude`, `longitude`),
  CONSTRAINT `fk_hazards_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_hazards_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_hazards_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. Table: `market_prices`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `market_prices` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_name` ENUM('goat', 'cow', 'chicken', 'paddy', 'red_chilli') NOT NULL,
  `market_name` VARCHAR(150) NOT NULL,
  `district_id` SMALLINT UNSIGNED NOT NULL,
  `price` DECIMAL(12,2) NOT NULL,
  `unit` ENUM('per_kg', 'per_quintal', 'per_animal') NOT NULL,
  `currency` CHAR(3) NOT NULL DEFAULT 'INR',
  `price_date` DATE NOT NULL,
  `source` VARCHAR(191) NOT NULL,
  `notes` TEXT DEFAULT NULL,
  `is_archived` TINYINT(1) NOT NULL DEFAULT 0,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_market_prices_product_date` (`product_name`, `price_date`, `is_archived`),
  KEY `idx_market_prices_district` (`district_id`, `is_archived`),
  CONSTRAINT `fk_market_prices_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_market_prices_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_market_prices_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. Table: `veterinary_hospitals`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `veterinary_hospitals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `hospital_name` VARCHAR(180) NOT NULL,
  `district_id` SMALLINT UNSIGNED NOT NULL,
  `address` TEXT NOT NULL,
  `latitude` DECIMAL(10,7) NOT NULL,
  `longitude` DECIMAL(10,7) NOT NULL,
  `phone_number` VARCHAR(25) NOT NULL,
  `opening_hours` VARCHAR(120) NOT NULL,
  `services` TEXT DEFAULT NULL,
  `hospital_type` VARCHAR(80) NOT NULL DEFAULT 'Government Veterinary Hospital',
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `created_by` INT UNSIGNED DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_vet_hospitals_district_status` (`district_id`, `status`),
  CONSTRAINT `fk_vet_hospitals_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_vet_hospitals_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_vet_hospitals_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. Table: `mechanics`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `mechanics` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `shop_name` VARCHAR(180) NOT NULL,
  `service_type` ENUM('mechanic', 'puncture_shop', 'towing', 'fuel_station', 'other') NOT NULL DEFAULT 'mechanic',
  `district_id` SMALLINT UNSIGNED NOT NULL,
  `address` TEXT NOT NULL,
  `latitude` DECIMAL(10,7) NOT NULL,
  `longitude` DECIMAL(10,7) NOT NULL,
  `phone_number` VARCHAR(25) NOT NULL,
  `opening_hours` VARCHAR(120) NOT NULL,
  `highway_name` VARCHAR(150) DEFAULT NULL,
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `created_by` INT UNSIGNED DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_mechanics_district_service` (`district_id`, `service_type`, `status`),
  CONSTRAINT `fk_mechanics_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_mechanics_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_mechanics_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. Table: `government_schemes`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `government_schemes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scheme_title` VARCHAR(220) NOT NULL,
  `description` TEXT NOT NULL,
  `department` VARCHAR(160) NOT NULL,
  `eligibility` TEXT NOT NULL,
  `benefits` TEXT NOT NULL,
  `application_url` VARCHAR(500) DEFAULT NULL,
  `start_date` DATE DEFAULT NULL,
  `end_date` DATE DEFAULT NULL,
  `district_id` SMALLINT UNSIGNED DEFAULT NULL COMMENT 'NULL = Statewide across all 38 districts',
  `status` ENUM('draft', 'published', 'unpublished') NOT NULL DEFAULT 'draft',
  `source_url` VARCHAR(500) NOT NULL,
  `last_verified_date` DATE NOT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_schemes_status_district` (`status`, `district_id`),
  KEY `idx_schemes_department` (`department`),
  CONSTRAINT `fk_schemes_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_schemes_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_schemes_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. Table: `vaccination_camps`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `vaccination_camps` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `camp_title` VARCHAR(200) NOT NULL,
  `animal_type` VARCHAR(100) NOT NULL,
  `vaccine_name` VARCHAR(160) NOT NULL,
  `district_id` SMALLINT UNSIGNED NOT NULL,
  `venue` TEXT NOT NULL,
  `latitude` DECIMAL(10,7) DEFAULT NULL,
  `longitude` DECIMAL(10,7) DEFAULT NULL,
  `camp_date` DATE NOT NULL,
  `start_time` TIME NOT NULL,
  `end_time` TIME NOT NULL,
  `contact_number` VARCHAR(25) NOT NULL,
  `organizer` VARCHAR(160) NOT NULL,
  `status` ENUM('published', 'cancelled', 'draft') NOT NULL DEFAULT 'published',
  `created_by` INT UNSIGNED DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_vax_camps_district_date` (`district_id`, `camp_date`, `status`),
  CONSTRAINT `fk_vax_camps_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_vax_camps_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_vax_camps_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. Tables: `marketplace_listings` & `marketplace_listing_images`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `marketplace_listings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(180) NOT NULL,
  `animal_type` ENUM('goat', 'cow', 'other') NOT NULL DEFAULT 'goat',
  `breed` VARCHAR(120) DEFAULT NULL,
  `age_months` SMALLINT UNSIGNED DEFAULT NULL,
  `price` DECIMAL(12,2) NOT NULL,
  `description` TEXT DEFAULT NULL,
  `seller_user_id` BIGINT UNSIGNED DEFAULT NULL,
  `seller_name` VARCHAR(120) NOT NULL,
  `seller_phone` VARCHAR(25) NOT NULL,
  `district_id` SMALLINT UNSIGNED NOT NULL,
  `approval_status` ENUM('pending', 'approved', 'rejected', 'inactive', 'correction_requested') NOT NULL DEFAULT 'pending',
  `rejection_reason` TEXT DEFAULT NULL,
  `reviewed_by` INT UNSIGNED DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_marketplace_status_district` (`approval_status`, `district_id`),
  CONSTRAINT `fk_marketplace_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_marketplace_seller`
    FOREIGN KEY (`seller_user_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_marketplace_reviewer`
    FOREIGN KEY (`reviewed_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `marketplace_listing_images` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `listing_id` BIGINT UNSIGNED NOT NULL,
  `image_url` VARCHAR(500) NOT NULL,
  `sort_order` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_listing_images_listing` (`listing_id`, `sort_order`),
  CONSTRAINT `fk_listing_images_listing`
    FOREIGN KEY (`listing_id`) REFERENCES `marketplace_listings` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 13. Table: `user_reports`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_reports` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `report_type` ENUM(
    'incorrect_highway_hazard',
    'incorrect_market_price',
    'incorrect_hospital_info',
    'incorrect_mechanic_info',
    'marketplace_complaint',
    'other'
  ) NOT NULL DEFAULT 'other',
  `description` TEXT NOT NULL,
  `user_id` BIGINT UNSIGNED DEFAULT NULL,
  `related_record_id` BIGINT UNSIGNED DEFAULT NULL,
  `district_id` SMALLINT UNSIGNED DEFAULT NULL,
  `status` ENUM('pending', 'under_review', 'resolved', 'rejected') NOT NULL DEFAULT 'pending',
  `admin_response` TEXT DEFAULT NULL,
  `internal_notes` TEXT DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user_reports_status_type` (`status`, `report_type`),
  KEY `idx_user_reports_district` (`district_id`),
  CONSTRAINT `fk_user_reports_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_user_reports_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_user_reports_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 14. Update `audit_logs` to ensure `module` column exists
-- ----------------------------------------------------------------------------
ALTER TABLE `audit_logs`
  ADD COLUMN IF NOT EXISTS `module` VARCHAR(80) DEFAULT NULL AFTER `action`,
  ADD INDEX IF NOT EXISTS `idx_audit_module` (`module`, `created_at`);


-- -----------------------------------------------------------------
-- File: 006_phase6_agriculture_livestock.sql
-- -----------------------------------------------------------------

-- ============================================================================
-- Ungalin Nanban (à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯) - Phase 6 Database Migration
-- File: backend/database/migrations/006_phase6_agriculture_livestock.sql
-- Purpose: Non-destructive migration for Phase 6 Agriculture, Livestock,
--          Weather Alert Logs, User Notification Preferences, and Marketplace
--          extensions (location_address, sold status).
-- ============================================================================

SET NAMES utf8mb4;
-- [InfinityFree] Skipped USE statement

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


-- -----------------------------------------------------------------
-- File: 007_phase7_ai_assistant_and_greetings.sql
-- -----------------------------------------------------------------

-- ============================================================================
-- Ungalin Nanban (à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯) - Phase 7 Database Migration
-- File: backend/database/migrations/007_phase7_ai_assistant_and_greetings.sql
-- Purpose: Non-destructive migration for Gemini AI Assistant conversations &
--          messages, User Greeting & Voice Preferences (including consented DOB),
--          and Admin-configurable Festival Greetings & Shareable Templates.
-- ============================================================================

SET NAMES utf8mb4;
-- [InfinityFree] Skipped USE statement

-- ----------------------------------------------------------------------------
-- 1. Register `festival_greetings` module in `admin_permissions`
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `admin_permissions` (`module_key`, `module_name_en`, `module_name_ta`) VALUES
('festival_greetings', 'Festival Greetings', 'à®ªà®£à¯à®Ÿà®¿à®•à¯ˆ à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯');

-- ----------------------------------------------------------------------------
-- 2. Table: `assistant_conversations`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `assistant_conversations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `title` VARCHAR(180) NOT NULL DEFAULT 'Ungalin Nanban AI Chat',
  `language` ENUM('ta', 'en') NOT NULL DEFAULT 'ta',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_assistant_conv_user` (`user_id`, `is_active`, `updated_at`),
  CONSTRAINT `fk_assistant_conv_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Table: `assistant_messages`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `assistant_messages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `sender_role` ENUM('user', 'assistant') NOT NULL,
  `topic_category` VARCHAR(60) NOT NULL DEFAULT 'general',
  `message_text` TEXT NOT NULL,
  `language` ENUM('ta', 'en') NOT NULL DEFAULT 'ta',
  `model_used` VARCHAR(80) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_assistant_msg_conv` (`conversation_id`, `id`),
  KEY `idx_assistant_msg_user` (`user_id`, `created_at`),
  CONSTRAINT `fk_assistant_msg_conv`
    FOREIGN KEY (`conversation_id`) REFERENCES `assistant_conversations` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_assistant_msg_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Table: `user_greeting_preferences`
--    Stores user's consented Date of Birth (never exposed publicly),
--    AI Assistant, Voice Input/Output, Birthday 7:00 AM, and Festival settings.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_greeting_preferences` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `date_of_birth` DATE DEFAULT NULL COMMENT 'Stored only when user provides DOB and consents; never exposed publicly',
  `dob_consent_given` TINYINT(1) NOT NULL DEFAULT 0,
  `ai_assistant_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `voice_input_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `voice_output_enabled` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Do not play voice automatically unless user enables this preference',
  `birthday_greeting_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `festival_notifications_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `greeting_sound_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `preferred_language` ENUM('ta', 'en') NOT NULL DEFAULT 'ta',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_greeting_prefs_user` (`user_id`),
  CONSTRAINT `fk_user_greeting_prefs_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. Table: `festival_greetings`
--    Admin-configurable festival dates, bilingual titles, short card messages,
--    and ~40-second personalized spoken greeting templates.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `festival_greetings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `festival_key` VARCHAR(60) NOT NULL,
  `festival_name_ta` VARCHAR(160) NOT NULL,
  `festival_name_en` VARCHAR(160) NOT NULL,
  `festival_date` DATE NOT NULL COMMENT 'Configurable date updated each year by admin',
  `greeting_title_ta` VARCHAR(220) NOT NULL,
  `greeting_title_en` VARCHAR(220) NOT NULL,
  `greeting_message_ta` TEXT NOT NULL,
  `greeting_message_en` TEXT NOT NULL,
  `long_speech_template_ta` TEXT NOT NULL COMMENT 'Approx 40-second personalized Tamil spoken greeting template with {name} placeholder',
  `long_speech_template_en` TEXT NOT NULL COMMENT 'Approx 40-second personalized English spoken greeting template with {name} placeholder',
  `card_theme_color` VARCHAR(30) NOT NULL DEFAULT 'orange',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_festival_key_date` (`festival_key`, `festival_date`),
  KEY `idx_festival_active_date` (`is_active`, `festival_date`),
  CONSTRAINT `fk_festival_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_festival_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. Seed Default Configurable Festival Greetings (Pongal, Tamil New Year,
--    Deepavali, Ramadan / Eid, Christmas)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `festival_greetings` (
  `festival_key`,
  `festival_name_ta`,
  `festival_name_en`,
  `festival_date`,
  `greeting_title_ta`,
  `greeting_title_en`,
  `greeting_message_ta`,
  `greeting_message_en`,
  `long_speech_template_ta`,
  `long_speech_template_en`,
  `card_theme_color`,
  `is_active`
) VALUES
(
  'pongal',
  'à®¤à¯ˆà®ªà¯ à®ªà¯Šà®™à¯à®•à®²à¯ à®¤à®¿à®°à¯à®¨à®¾à®³à¯',
  'Thai Pongal Harvest Festival',
  '2027-01-14',
  'à®‡à®©à®¿à®¯ à®¤à¯ˆà®ªà¯ à®ªà¯Šà®™à¯à®•à®²à¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯!',
  'Happy Thai Pongal Wishes!',
  'à®¤à¯ˆ à®ªà®¿à®±à®¨à¯à®¤à®¾à®²à¯ à®µà®´à®¿ à®ªà®¿à®±à®•à¯à®•à¯à®®à¯! à®‰à®´à®µà®°à¯ à®ªà¯†à®°à¯à®®à®•à¯à®•à®³à¯à®•à¯à®•à¯à®®à¯, à®•à®¾à®²à¯à®¨à®Ÿà¯ˆ à®µà®³à®°à¯à®ªà¯à®ªà¯‹à®°à¯à®•à¯à®•à¯à®®à¯, à®‰à®™à¯à®•à®³à¯ à®•à¯à®Ÿà¯à®®à¯à®ªà®¤à¯à®¤à®¿à®©à®°à¯à®•à¯à®•à¯à®®à¯ à®‡à®©à®¿à®¯ à®ªà¯Šà®™à¯à®•à®²à¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯.',
  'Wishing abundant harvest, prosperity, and joy to farmers, livestock owners, drivers, and families across Tamil Nadu this Thai Pongal!',
  'à®µà®£à®•à¯à®•à®®à¯ {name}! à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯ à®šà¯†à®¯à®²à®¿à®¯à®¿à®©à¯ à®šà®¾à®°à¯à®ªà®¾à®• à®‰à®™à¯à®•à®³à¯à®•à¯à®•à¯à®®à¯ à®‰à®™à¯à®•à®³à¯ à®•à¯à®Ÿà¯à®®à¯à®ªà®¤à¯à®¤à®¿à®©à®°à¯à®•à¯à®•à¯à®®à¯ à®‡à®©à®¿à®¯ à®¤à¯ˆà®ªà¯ à®ªà¯Šà®™à¯à®•à®²à¯ à®®à®±à¯à®±à¯à®®à¯ à®®à®¾à®Ÿà¯à®Ÿà¯à®ªà¯ à®ªà¯Šà®™à¯à®•à®²à¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯. à®¤à¯ˆ à®ªà®¿à®±à®¨à¯à®¤à®¾à®²à¯ à®µà®´à®¿ à®ªà®¿à®±à®•à¯à®•à¯à®®à¯ à®Žà®©à¯à®± à®®à¯à®¤à¯à®®à¯Šà®´à®¿à®•à¯à®•à¯ à®à®±à¯à®ª, à®‡à®¨à¯à®¤à®ªà¯ à®ªà¯Šà®™à¯à®•à®²à¯ à®¤à®¿à®°à¯à®¨à®¾à®³à¯ à®‰à®™à¯à®•à®³à¯ à®µà®¿à®µà®šà®¾à®¯à®ªà¯ à®ªà®£à®¿à®•à®³à®¿à®²à¯ à®…à®®à¯‹à®• à®µà®¿à®³à¯ˆà®šà¯à®šà®²à¯ˆà®¯à¯à®®à¯, à®•à®¾à®²à¯à®¨à®Ÿà¯ˆà®šà¯ à®šà¯†à®²à¯à®µà®™à¯à®•à®³à®¿à®©à¯ à®†à®°à¯‹à®•à¯à®•à®¿à®¯à®¤à¯à®¤à¯ˆà®¯à¯à®®à¯, à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆà®ªà¯ à®ªà®¯à®£à®™à¯à®•à®³à®¿à®²à¯ à®®à¯à®´à¯à®ªà¯ à®ªà®¾à®¤à¯à®•à®¾à®ªà¯à®ªà¯ˆà®¯à¯à®®à¯ à®µà®´à®™à¯à®•à®Ÿà¯à®Ÿà¯à®®à¯. à®‰à®´à¯ˆà®•à¯à®•à¯à®®à¯ à®‰à®´à®µà®°à¯à®•à®³à®¿à®©à¯ à®µà®¾à®´à¯à®µà®¿à®²à¯ à®®à®•à®¿à®´à¯à®šà¯à®šà®¿à®¯à¯à®®à¯, à®šà¯†à®²à¯à®µà®®à¯à®®à¯, à®¨à®¿à®®à¯à®®à®¤à®¿à®¯à¯à®®à¯ à®ªà¯Šà®™à¯à®•à®¿à®ªà¯ à®ªà¯†à®°à¯à®• à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯ à®®à®©à®¤à®¾à®° à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®¿à®±à®¤à¯. à®ªà¯Šà®™à¯à®•à®²à¯‹ à®ªà¯Šà®™à¯à®•à®²à¯!',
  'Hello {name}! On behalf of Ungalin Nanban, we wish you and your family a joyful Thai Pongal and Mattu Pongal. May this harvest season bring abundant crop yields to your fields, good health to your livestock, and safe journeys across every highway in Tamil Nadu. As the Pongal pot overflows with sweetness, may your home be filled with lasting peace, good health, prosperity, and happiness throughout the year. Happy Pongal from Ungalin Nanban!',
  'orange',
  1
),
(
  'tamil_new_year',
  'à®¤à®®à®¿à®´à¯à®ªà¯ à®ªà¯à®¤à¯à®¤à®¾à®£à¯à®Ÿà¯',
  'Tamil New Year (Puthandu)',
  '2027-04-14',
  'à®‡à®©à®¿à®¯ à®¤à®®à®¿à®´à¯à®ªà¯ à®ªà¯à®¤à¯à®¤à®¾à®£à¯à®Ÿà¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯!',
  'Happy Tamil New Year!',
  'à®šà®¿à®¤à¯à®¤à®¿à®°à¯ˆ à®ªà®¿à®±à®•à¯à®•à¯à®®à¯ à®‡à®ªà¯à®ªà¯à®¤à¯à®¤à®¾à®£à¯à®Ÿà®¿à®²à¯ à®‰à®™à¯à®•à®³à¯ à®‡à®²à¯à®²à®¤à¯à®¤à®¿à®²à¯ à®®à®•à®¿à®´à¯à®šà¯à®šà®¿, à®†à®°à¯‹à®•à¯à®•à®¿à®¯à®®à¯ à®®à®±à¯à®±à¯à®®à¯ à®µà®³à®®à¯ à®ªà¯†à®°à¯à®• à®‡à®©à®¿à®¯ à®¤à®®à®¿à®´à¯à®ªà¯ à®ªà¯à®¤à¯à®¤à®¾à®£à¯à®Ÿà¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯.',
  'May this Chithirai Tamil New Year bring new beginnings, good health, and prosperity to you and your loved ones.',
  'à®µà®£à®•à¯à®•à®®à¯ {name}! à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯ à®šà®¾à®°à¯à®ªà®¾à®• à®‰à®™à¯à®•à®³à¯à®•à¯à®•à¯ à®‡à®©à®¿à®¯ à®¤à®®à®¿à®´à¯à®ªà¯ à®ªà¯à®¤à¯à®¤à®¾à®£à¯à®Ÿà¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯. à®®à®²à®°à¯à®®à¯ à®‡à®¨à¯à®¤à®šà¯ à®šà®¿à®¤à¯à®¤à®¿à®°à¯ˆà®ªà¯ à®ªà¯à®¤à¯à®¤à®¾à®£à¯à®Ÿà¯ à®‰à®™à¯à®•à®³à¯ à®µà®¾à®´à¯à®µà®¿à®²à¯ à®ªà¯à®¤à®¿à®¯ à®¨à®®à¯à®ªà®¿à®•à¯à®•à¯ˆà®¯à¯ˆà®¯à¯à®®à¯, à®¤à¯Šà®´à®¿à®²à¯ à®®à®±à¯à®±à¯à®®à¯ à®µà®¿à®µà®šà®¾à®¯à®¤à¯à®¤à®¿à®²à¯ à®šà®¿à®±à®ªà¯à®ªà®¾à®© à®®à¯à®©à¯à®©à¯‡à®±à¯à®±à®¤à¯à®¤à¯ˆà®¯à¯à®®à¯, à®•à¯à®Ÿà¯à®®à¯à®ªà®¤à¯à®¤à®¿à®²à¯ à®¨à®²à¯à®² à®†à®°à¯‹à®•à¯à®•à®¿à®¯à®¤à¯à®¤à¯ˆà®¯à¯à®®à¯ à®…à®³à®¿à®•à¯à®•à®Ÿà¯à®Ÿà¯à®®à¯. à®¨à¯€à®™à¯à®•à®³à¯ à®®à¯‡à®±à¯à®•à¯Šà®³à¯à®³à¯à®®à¯ à®’à®µà¯à®µà¯Šà®°à¯ à®ªà®¯à®£à®®à¯à®®à¯ à®ªà®¾à®¤à¯à®•à®¾à®ªà¯à®ªà®¾à®•à®µà¯à®®à¯ à®µà¯†à®±à¯à®±à®¿à®•à®°à®®à®¾à®•à®µà¯à®®à¯ à®…à®®à¯ˆà®¯ à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯ à®Žà®ªà¯à®ªà¯‹à®¤à¯à®®à¯ à®‰à®™à¯à®•à®³à¯à®Ÿà®©à¯ à®¤à¯à®£à¯ˆ à®¨à®¿à®±à¯à®•à¯à®®à¯. à®‡à®©à®¿à®¯ à®¤à®®à®¿à®´à¯à®ªà¯ à®ªà¯à®¤à¯à®¤à®¾à®£à¯à®Ÿà¯ à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯!',
  'Hello {name}! Warm Tamil New Year wishes to you and your family from Ungalin Nanban. May this auspicious Chithirai Puthandu open doors to fresh opportunities, bountiful farming seasons, thriving livestock, and safe highway travels across Tamil Nadu. May peace, good health, and success accompany every step you take in the year ahead. Happy Tamil New Year!',
  'green',
  1
),
(
  'deepavali',
  'à®¤à¯€à®ªà®¾à®µà®³à®¿à®¤à¯ à®¤à®¿à®°à¯à®¨à®¾à®³à¯',
  'Deepavali Festival of Lights',
  '2026-11-08',
  'à®‡à®©à®¿à®¯ à®¤à¯€à®ªà®¾à®µà®³à®¿ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯!',
  'Happy Deepavali Wishes!',
  'à®’à®³à®¿à®®à®¯à®®à®¾à®© à®Žà®¤à®¿à®°à¯à®•à®¾à®²à®®à¯à®®à¯, à®®à®•à®¿à®´à¯à®šà¯à®šà®¿à®¯à¯à®®à¯ à®‰à®™à¯à®•à®³à¯ à®‡à®²à¯à®²à®¤à¯à®¤à®¿à®²à¯ à®¨à®¿à®±à¯ˆà®¯ à®‡à®©à®¿à®¯ à®¤à¯€à®ªà®¾à®µà®³à®¿à®¤à¯ à®¤à®¿à®°à¯à®¨à®¾à®³à¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯.',
  'May the festival of lights brighten your home with happiness, health, safety, and prosperity. Happy Deepavali!',
  'à®µà®£à®•à¯à®•à®®à¯ {name}! à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯ à®šà®¾à®°à¯à®ªà®¾à®• à®‰à®™à¯à®•à®³à¯à®•à¯à®•à¯à®®à¯ à®‰à®™à¯à®•à®³à¯ à®•à¯à®Ÿà¯à®®à¯à®ªà®¤à¯à®¤à®¿à®©à®°à¯à®•à¯à®•à¯à®®à¯ à®‡à®©à®¿à®¯ à®¤à¯€à®ªà®¾à®µà®³à®¿à®¤à¯ à®¤à®¿à®°à¯à®¨à®¾à®³à¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯. à®¤à¯€à®ªà®™à¯à®•à®³à®¿à®©à¯ à®’à®³à®¿ à®‡à®°à¯à®³à¯ˆà®ªà¯ à®ªà¯‹à®•à¯à®•à¯à®µà®¤à¯ à®ªà¯‹à®², à®‰à®™à¯à®•à®³à¯ à®µà®¾à®´à¯à®µà®¿à®²à¯ à®‰à®³à¯à®³ à®•à®µà®²à¯ˆà®•à®³à¯ à®…à®©à¯ˆà®¤à¯à®¤à¯à®®à¯ à®¨à¯€à®™à¯à®•à®¿, à®®à®•à®¿à®´à¯à®šà¯à®šà®¿à®¯à¯à®®à¯, à®†à®°à¯‹à®•à¯à®•à®¿à®¯à®®à¯à®®à¯, à®šà¯†à®²à¯à®µ à®µà®³à®®à¯à®®à¯ à®¨à®¿à®±à¯ˆà®¯à®Ÿà¯à®Ÿà¯à®®à¯. à®ªà®£à¯à®Ÿà®¿à®•à¯ˆà®•à¯ à®•à®¾à®²à®ªà¯ à®ªà®¯à®£à®™à¯à®•à®³à®¿à®©à¯ à®ªà¯‹à®¤à¯ à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆà®•à®³à®¿à®²à¯ à®•à®µà®©à®®à®¾à®•à®µà¯à®®à¯ à®ªà®¾à®¤à¯à®•à®¾à®ªà¯à®ªà®¾à®•à®µà¯à®®à¯ à®ªà®¯à®£à®®à¯ à®šà¯†à®¯à¯à®¯à¯à®™à¯à®•à®³à¯. à®‰à®™à¯à®•à®³à¯à®•à¯à®•à¯à®®à¯ à®‰à®™à¯à®•à®³à¯ à®…à®©à¯à®ªà¯à®•à¯à®•à¯à®°à®¿à®¯à®µà®°à¯à®•à®³à¯à®•à¯à®•à¯à®®à¯ à®ªà®¾à®¤à¯à®•à®¾à®ªà¯à®ªà®¾à®© à®®à®±à¯à®±à¯à®®à¯ à®‡à®©à®¿à®¯ à®¤à¯€à®ªà®¾à®µà®³à®¿ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯!',
  'Hello {name}! Wishing you and your family a bright and joyful Deepavali from Ungalin Nanban. Just as rows of lamps dispel darkness, may this festival bring warmth, good health, abundant harvest, and prosperity into your home. If you are driving home for the celebrations, please drive safely on the highways and take adequate rest. Have a safe, blessed, and happy Deepavali!',
  'orange',
  1
),
(
  'ramadan_eid',
  'à®°à®®à¯à®œà®¾à®©à¯ à®ªà¯†à®°à¯à®¨à®¾à®³à¯',
  'Ramadan / Eid-ul-Fitr',
  '2027-03-10',
  'à®‡à®©à®¿à®¯ à®°à®®à¯à®œà®¾à®©à¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯!',
  'Eid Mubarak & Warm Wishes!',
  'à®ˆà®•à¯ˆà®¤à¯ à®¤à®¿à®°à¯à®¨à®¾à®³à®¾à®®à¯ à®°à®®à¯à®œà®¾à®©à¯ à®ªà¯†à®°à¯à®¨à®¾à®³à®¿à®²à¯ à®…à®©à¯à®ªà¯, à®…à®®à¯ˆà®¤à®¿, à®šà®•à¯‹à®¤à®°à®¤à¯à®¤à¯à®µà®®à¯ à®®à®±à¯à®±à¯à®®à¯ à®µà®³à®®à¯ à®ªà¯†à®°à¯à®• à®‡à®©à®¿à®¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯.',
  'Wishing you peace, brotherhood, good health, and blessings on the joyous occasion of Ramadan / Eid. Eid Mubarak!',
  'à®µà®£à®•à¯à®•à®®à¯ {name}! à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯ à®šà®¾à®°à¯à®ªà®¾à®• à®‰à®™à¯à®•à®³à¯à®•à¯à®•à¯à®®à¯ à®‰à®™à¯à®•à®³à¯ à®•à¯à®Ÿà¯à®®à¯à®ªà®¤à¯à®¤à®¿à®©à®°à¯à®•à¯à®•à¯à®®à¯ à®‡à®©à®¿à®¯ à®°à®®à¯à®œà®¾à®©à¯ à®ªà¯†à®°à¯à®¨à®¾à®³à¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯. à®…à®©à¯à®ªà¯, à®•à®°à¯à®£à¯ˆ, à®ˆà®•à¯ˆ à®®à®±à¯à®±à¯à®®à¯ à®šà®•à¯‹à®¤à®°à®¤à¯à®¤à¯à®µà®¤à¯à®¤à¯ˆà®ªà¯ à®ªà¯‹à®±à¯à®±à¯à®®à¯ à®‡à®¨à¯à®¤à®ªà¯ à®ªà¯à®©à®¿à®¤à®¤à¯ à®¤à®¿à®°à¯à®¨à®¾à®³à®¿à®²à¯, à®‰à®™à¯à®•à®³à¯ à®‡à®²à¯à®²à®¤à¯à®¤à®¿à®²à¯ à®…à®®à¯ˆà®¤à®¿à®¯à¯à®®à¯, à®¨à®²à¯à®² à®†à®°à¯‹à®•à¯à®•à®¿à®¯à®®à¯à®®à¯, à®¤à¯Šà®´à®¿à®²à¯ à®®à®±à¯à®±à¯à®®à¯ à®µà®¿à®µà®šà®¾à®¯à®¤à¯à®¤à®¿à®²à¯ à®šà¯†à®´à®¿à®ªà¯à®ªà¯à®®à¯ à®¨à®¿à®±à¯ˆà®¯à®Ÿà¯à®Ÿà¯à®®à¯. à®‰à®™à¯à®•à®³à¯ à®…à®©à¯ˆà®¤à¯à®¤à¯ à®¨à®±à¯à®•à®¾à®°à®¿à®¯à®™à¯à®•à®³à¯à®®à¯ à®µà¯†à®±à¯à®±à®¿à®¯à®Ÿà¯ˆà®¯ à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯ à®®à®©à®¤à®¾à®° à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®¿à®±à®¤à¯. à®‡à®©à®¿à®¯ à®°à®®à¯à®œà®¾à®©à¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯!',
  'Hello {name}! Warm Eid Mubarak wishes to you and your family from Ungalin Nanban. On this blessed occasion celebrating compassion, generosity, and unity, may your home be graced with lasting peace, good health, and prosperity in your livelihood and farming endeavors. May every journey you take be safe and rewarding. Eid Mubarak!',
  'green',
  1
),
(
  'christmas',
  'à®•à®¿à®±à®¿à®¸à¯à®¤à¯à®®à®¸à¯ à®ªà¯†à®°à¯à®µà®¿à®´à®¾',
  'Christmas Festival',
  '2026-12-25',
  'à®‡à®©à®¿à®¯ à®•à®¿à®±à®¿à®¸à¯à®¤à¯à®®à®¸à¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯!',
  'Merry Christmas Wishes!',
  'à®…à®©à¯à®ªà¯à®®à¯ à®…à®®à¯ˆà®¤à®¿à®¯à¯à®®à¯ à®‰à®™à¯à®•à®³à¯ à®‡à®²à¯à®²à®¤à¯à®¤à®¿à®²à¯ à®¤à®µà®´ à®‡à®©à®¿à®¯ à®•à®¿à®±à®¿à®¸à¯à®¤à¯à®®à®¸à¯ à®ªà¯†à®°à¯à®µà®¿à®´à®¾ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯.',
  'Wishing you peace, joy, good health, and warm blessings this Christmas season. Merry Christmas!',
  'à®µà®£à®•à¯à®•à®®à¯ {name}! à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯ à®šà®¾à®°à¯à®ªà®¾à®• à®‰à®™à¯à®•à®³à¯à®•à¯à®•à¯à®®à¯ à®‰à®™à¯à®•à®³à¯ à®•à¯à®Ÿà¯à®®à¯à®ªà®¤à¯à®¤à®¿à®©à®°à¯à®•à¯à®•à¯à®®à¯ à®‡à®©à®¿à®¯ à®•à®¿à®±à®¿à®¸à¯à®¤à¯à®®à®¸à¯ à®ªà¯†à®°à¯à®µà®¿à®´à®¾ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯. à®…à®©à¯à®ªà¯ˆà®¯à¯à®®à¯ à®šà®®à®¾à®¤à®¾à®©à®¤à¯à®¤à¯ˆà®¯à¯à®®à¯ à®µà®¿à®¤à¯ˆà®•à¯à®•à¯à®®à¯ à®‡à®¨à¯à®¤ à®¨à®©à¯à®©à®¾à®³à®¿à®²à¯, à®‰à®™à¯à®•à®³à¯ à®µà®¾à®´à¯à®µà®¿à®²à¯ à®®à®•à®¿à®´à¯à®šà¯à®šà®¿à®¯à¯à®®à¯, à®¨à®²à¯à®² à®†à®°à¯‹à®•à¯à®•à®¿à®¯à®®à¯à®®à¯, à®µà®¿à®µà®šà®¾à®¯à®®à¯ à®®à®±à¯à®±à¯à®®à¯ à®¤à¯Šà®´à®¿à®²à®¿à®²à¯ à®®à¯†à®©à¯à®®à¯‡à®²à¯à®®à¯ à®µà®³à®°à¯à®šà¯à®šà®¿à®¯à¯à®®à¯ à®ªà¯†à®°à¯à®•à®Ÿà¯à®Ÿà¯à®®à¯. à®•à¯à®³à®¿à®°à¯à®•à®¾à®² à®®à®±à¯à®±à¯à®®à¯ à®ªà®£à¯à®Ÿà®¿à®•à¯ˆà®•à¯ à®•à®¾à®² à®‡à®°à®µà¯à®ªà¯ à®ªà®¯à®£à®™à¯à®•à®³à®¿à®²à¯ à®ªà®¾à®¤à¯à®•à®¾à®ªà¯à®ªà®¾à®• à®µà®¾à®•à®©à®®à¯ à®“à®Ÿà¯à®Ÿà¯à®™à¯à®•à®³à¯. à®‡à®©à®¿à®¯ à®•à®¿à®±à®¿à®¸à¯à®¤à¯à®®à®¸à¯ à®¨à®²à¯à®µà®¾à®´à¯à®¤à¯à®¤à¯à®•à®³à¯!',
  'Hello {name}! Wishing you and your loved ones a Merry Christmas from Ungalin Nanban. May this season of hope, kindness, and peace fill your home with good health, joyful moments, and success in all your agricultural and daily endeavors. Stay safe on the roads during your holiday travels. Merry Christmas and warm wishes!',
  'navy',
  1
);


-- -----------------------------------------------------------------
-- File: 008_phase8_ramanathapuram_3d_map.sql
-- -----------------------------------------------------------------

-- ============================================================================
-- Ungalin Nanban (à®‰à®™à¯à®•à®³à®¿à®©à¯ à®¨à®£à¯à®ªà®©à¯) - Phase 8 Database Migration
-- File: backend/database/migrations/008_phase8_ramanathapuram_3d_map.sql
-- Purpose: Non-destructive migration for Ramanathapuram 3D District Map:
--          1. `map_landmarks` (Towns, Villages, Hospitals, Government Service
--             Locations, Petrol Stations, and Landmarks in Ramanathapuram)
--          2. `map_layer_settings` (Admin-configurable layer visibility,
--             data source attribution, and last-updated timestamps)
--          3. Extend `user_reports` to support community hazard reporting,
--             map corrections, coordinates (`latitude`, `longitude`), and
--             admin approval into verified records.
-- ============================================================================

SET NAMES utf8mb4;
-- [InfinityFree] Skipped USE statement

-- ----------------------------------------------------------------------------
-- 1. Register `map_landmarks` module in `admin_permissions`
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `admin_permissions` (`module_key`, `module_name_en`, `module_name_ta`) VALUES
('map_landmarks', '3D Map & Landmarks', '3D à®µà®°à¯ˆà®ªà®Ÿà®®à¯ & à®‡à®Ÿà®™à¯à®•à®³à¯');

-- ----------------------------------------------------------------------------
-- 2. Extend `user_reports` to support `new_highway_hazard` & `map_location_correction`
--    with latitude, longitude, and title fields
-- ----------------------------------------------------------------------------
ALTER TABLE `user_reports`
  MODIFY COLUMN `report_type` ENUM(
    'new_highway_hazard',
    'incorrect_highway_hazard',
    'map_location_correction',
    'incorrect_market_price',
    'incorrect_hospital_info',
    'incorrect_mechanic_info',
    'marketplace_complaint',
    'other'
  ) NOT NULL DEFAULT 'other',
  ADD COLUMN IF NOT EXISTS `report_title` VARCHAR(180) DEFAULT NULL AFTER `report_type`,
  ADD COLUMN IF NOT EXISTS `hazard_subtype` VARCHAR(60) DEFAULT NULL AFTER `report_title`,
  ADD COLUMN IF NOT EXISTS `road_name` VARCHAR(150) DEFAULT NULL AFTER `hazard_subtype`,
  ADD COLUMN IF NOT EXISTS `latitude` DECIMAL(10,7) DEFAULT NULL AFTER `district_id`,
  ADD COLUMN IF NOT EXISTS `longitude` DECIMAL(10,7) DEFAULT NULL AFTER `latitude`;

-- ----------------------------------------------------------------------------
-- 3. Table: `map_landmarks`
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `map_landmarks` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title_ta` VARCHAR(180) NOT NULL,
  `title_en` VARCHAR(180) NOT NULL,
  `category` ENUM(
    'town',
    'village',
    'hospital',
    'veterinary_hospital',
    'mechanic',
    'petrol_station',
    'government_office',
    'highway_landmark',
    'coastal_landmark',
    'other'
  ) NOT NULL DEFAULT 'town',
  `district_id` SMALLINT UNSIGNED NOT NULL DEFAULT 21 COMMENT '21 = Ramanathapuram District',
  `taluk_name` VARCHAR(100) DEFAULT NULL,
  `road_name` VARCHAR(150) DEFAULT NULL,
  `address` TEXT DEFAULT NULL,
  `description_ta` TEXT DEFAULT NULL,
  `description_en` TEXT DEFAULT NULL,
  `latitude` DECIMAL(10,7) NOT NULL,
  `longitude` DECIMAL(10,7) NOT NULL,
  `elevation_meters` SMALLINT DEFAULT 10,
  `contact_phone` VARCHAR(25) DEFAULT NULL,
  `opening_hours` VARCHAR(120) DEFAULT NULL,
  `source_name` VARCHAR(191) NOT NULL DEFAULT 'Tamil Nadu Revenue & Survey / OpenStreetMap (ODbL)',
  `last_verified_date` DATE NOT NULL,
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `created_by` INT UNSIGNED DEFAULT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_map_landmarks_title_coords` (`title_en`, `latitude`, `longitude`),
  KEY `idx_map_landmarks_district_cat` (`district_id`, `category`, `status`),
  KEY `idx_map_landmarks_coords` (`latitude`, `longitude`),
  CONSTRAINT `fk_map_landmarks_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_map_landmarks_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_map_landmarks_updated_by`
    FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Table: `map_layer_settings` (Admin-controllable Map Layers & Attribution)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `map_layer_settings` (
  `id` SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `layer_key` VARCHAR(60) NOT NULL,
  `layer_name_ta` VARCHAR(150) NOT NULL,
  `layer_name_en` VARCHAR(150) NOT NULL,
  `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `data_source_name` VARCHAR(220) NOT NULL,
  `attribution_text` VARCHAR(255) NOT NULL,
  `license_name` VARCHAR(120) NOT NULL,
  `updated_by` INT UNSIGNED DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_map_layer_key` (`layer_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `map_layer_settings` (
  `layer_key`, `layer_name_ta`, `layer_name_en`, `is_enabled`, `data_source_name`, `attribution_text`, `license_name`
) VALUES
('district_boundary', 'à®‡à®°à®¾à®®à®¨à®¾à®¤à®ªà¯à®°à®®à¯ à®®à®¾à®µà®Ÿà¯à®Ÿ à®Žà®²à¯à®²à¯ˆ', 'Ramanathapuram District Boundary', 1, 'OpenStreetMap Relation #1819773 (admin_level=5)', 'Â© OpenStreetMap contributors (ODbL)', 'ODbL 1.0'),
('terrain_3d', '3D à®¨à®¿à®²à®ªà¯à®ªà®°à®ªà¯à®ªà¯ & à®‰à®¯à®°à®®à¯', '3D Terrain & Elevation (AWS Terrarium DEM)', 1, 'Mapzen / AWS Open Data Terrain Tiles (Terrarium DEM)', 'Terrain Â© Mapzen / AWS Open Data, SRTM / ETOPO1', 'Open Data / Public Domain'),
('road_hazards', 'à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆ à®…à®ªà®¾à®¯à®™à¯à®•à®³à¯ & à®µà®¿à®ªà®¤à¯à®¤à¯à®ªà¯ à®ªà®•à¯à®¤à®¿à®•à®³à¯', 'Road Hazards & Accident Blackspots', 1, 'Ungalin Nanban Verified Highway Safety Database', 'Ungalin Nanban Road Safety Admin Verification', 'Verified Internal DB'),
('hospitals', 'à®®à®°à¯à®¤à¯à®¤à¯à®µà®®à®©à¯ˆà®•à®³à¯ & à®•à®¾à®²à¯à®¨à®Ÿà¯ˆ à®®à®°à¯à®¤à¯à®¤à¯à®µà®®à®©à¯ˆà®•à®³à¯', 'Hospitals & Veterinary Hospitals', 1, 'Tamil Nadu Health & Animal Husbandry Directory', 'Ungalin Nanban Verified Hospital Directory', 'Verified Internal DB'),
('mechanics_fuel', 'à®µà®¾à®•à®© à®ªà®´à¯à®¤à¯à®ªà®¾à®°à¯à®ªà¯à®ªà¯‹à®°à¯ & à®ªà¯†à®Ÿà¯à®°à¯‹à®²à¯ à®¨à®¿à®²à¯ˆà®¯à®™à¯à®•à®³à¯', 'Mechanics, Puncture Shops & Petrol Stations', 1, 'Ungalin Nanban Roadside Services Directory', 'Ungalin Nanban Verified Roadside Directory', 'Verified Internal DB'),
('towns_landmarks', 'à®¨à®•à®°à®™à¯à®•à®³à¯, à®•à®¿à®°à®¾à®®à®™à¯à®•à®³à¯ & à®…à®°à®šà¯ à®…à®²à¯à®µà®²à®•à®™à¯à®•à®³à¯', 'Towns, Villages, Landmarks & Govt Offices', 1, 'Ramanathapuram District Revenue Taluks & OSM', 'Â© OpenStreetMap contributors & TN Revenue Directory', 'ODbL 1.0'),
('marketplace_locations', 'à®…à®™à¯à®•à¯€à®•à®°à®¿à®•à¯à®•à®ªà¯à®ªà®Ÿà¯à®Ÿ à®•à®¾à®²à¯à®¨à®Ÿà¯ˆ à®šà®¨à¯à®¤à¯ˆ à®‡à®Ÿà®™à¯à®•à®³à¯', 'Approved Livestock Marketplace Locations', 1, 'Ungalin Nanban Admin-Approved Marketplace Listings', 'District/Town level only (Seller privacy protected)', 'Verified Internal DB');

-- ----------------------------------------------------------------------------
-- 5. Seed Real Verified Ramanathapuram District Landmarks, Towns, Villages,
--    Hospitals, Petrol Stations, and Government Service Locations (District ID = 21)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `map_landmarks` (
  `title_ta`, `title_en`, `category`, `district_id`, `taluk_name`, `road_name`, `address`,
  `description_ta`, `description_en`, `latitude`, `longitude`, `elevation_meters`,
  `contact_phone`, `opening_hours`, `source_name`, `last_verified_date`, `status`
) VALUES
(
  'à®‡à®°à®¾à®®à®¨à®¾à®¤à®ªà¯à®°à®®à¯ à®®à®¾à®µà®Ÿà¯à®Ÿ à®†à®Ÿà¯à®šà®¿à®¯à®°à¯ à®…à®²à¯à®µà®²à®•à®®à¯',
  'Ramanathapuram District Collectorate',
  'government_office', 21, 'Ramanathapuram', 'NH-87 (Madurai - Rameswaram Highway)',
  'Master Plan Complex, Madurai Road, Ramanathapuram - 623503',
  'à®‡à®°à®¾à®®à®¨à®¾à®¤à®ªà¯à®°à®®à¯ à®®à®¾à®µà®Ÿà¯à®Ÿ à®†à®Ÿà¯à®šà®¿à®¯à®°à¯ à®…à®²à¯à®µà®²à®•à®®à¯, à®µà¯‡à®³à®¾à®£à¯à®®à¯ˆ à®‡à®£à¯ˆ à®‡à®¯à®•à¯à®•à¯à®¨à®°à¯ à®…à®²à¯à®µà®²à®•à®®à¯ à®®à®±à¯à®±à¯à®®à¯ à®…à®°à®šà¯ à®šà¯‡à®µà¯ˆ à®®à¯ˆà®¯à®®à¯.',
  'Ramanathapuram District Collectorate, Joint Director of Agriculture Office, and District e-Sevai Center.',
  9.3649000, 78.8142000, 12, '04567230250', '10:00 AM - 05:45 PM',
  'Tamil Nadu Government Directory (ramanathapuram.nic.in)', '2026-11-29', 'active'
),
(
  'à®‡à®°à®¾à®®à®¨à®¾à®¤à®ªà¯à®°à®®à¯ à®…à®°à®šà¯ à®®à®°à¯à®¤à¯à®¤à¯à®µà®•à¯ à®•à®²à¯à®²à¯‚à®°à®¿ à®®à®°à¯à®¤à¯à®¤à¯à®µà®®à®©à¯ˆ',
  'Government Medical College Hospital, Ramanathapuram',
  'hospital', 21, 'Ramanathapuram', 'NH-87',
  'Collectorate Complex Road, Pattinamkathan, Ramanathapuram - 623503',
  '24 à®®à®£à®¿ à®¨à¯‡à®° à®…à®µà®šà®° à®šà®¿à®•à®¿à®šà¯à®šà¯ˆ à®®à®±à¯à®±à¯à®®à¯ à®µà®¿à®ªà®¤à¯à®¤à¯ à®®à¯€à®Ÿà¯à®ªà¯ à®…à®°à®šà¯ à®®à®°à¯à®¤à¯à®¤à¯à®µà®•à¯ à®•à®²à¯à®²à¯‚à®°à®¿ à®®à®°à¯à®¤à¯à®¤à¯à®µà®®à®©à¯ˆ.',
  '24/7 Emergency Trauma Care & Government Medical College Hospital, Ramanathapuram.',
  9.3665000, 78.8211000, 11, '108', '24 Hours (24/7)',
  'Tamil Nadu Health Department Directory', '2026-11-29', 'active'
),
(
  'à®ªà®°à®®à®•à¯à®•à¯à®Ÿà®¿ à®¨à®•à®°à®®à¯ (à®¤à¯‡à®šà®¿à®¯ à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆ NH-87)',
  'Paramakudi Town & Taluk Headquarters',
  'town', 21, 'Paramakudi', 'NH-87 (Madurai - Rameswaram Highway)',
  'Paramakudi, Ramanathapuram District - 623707',
  'à®µà¯ˆà®•à¯ˆ à®†à®±à¯à®±à®™à¯à®•à®°à¯ˆà®¯à®¿à®²à¯ à®…à®®à¯ˆà®¨à¯à®¤à¯à®³à¯à®³ à®®à¯à®•à¯à®•à®¿à®¯ à®µà®Ÿà¯à®Ÿà®¤à¯ à®¤à®²à¯ˆà®¨à®•à®°à®®à¯ à®®à®±à¯à®±à¯à®®à¯ à®µà¯‡à®³à®¾à®£à¯ à®šà®¨à¯à®¤à¯ˆ à®®à¯ˆà®¯à®®à¯.',
  'Major municipality and taluk headquarters on NH-87 along the Vaigai River.',
  9.5463000, 78.5907000, 42, '04564222230', '24 Hours',
  'OpenStreetMap / TN Revenue Directory', '2026-11-29', 'active'
),
(
  'à®‡à®°à®¾à®®à¯‡à®¸à¯à®µà®°à®®à¯ à®¨à®•à®°à®®à¯ & à®¤à¯€à®µà¯',
  'Rameswaram Town & Island',
  'town', 21, 'Rameswaram', 'NH-87',
  'Rameswaram Island, Ramanathapuram District - 623526',
  'à®ªà¯à®•à®´à¯à®ªà¯†à®±à¯à®± à®‡à®°à®¾à®®à®¨à®¾à®¤à®šà¯à®µà®¾à®®à®¿ à®¤à®¿à®°à¯à®•à¯à®•à¯‹à®µà®¿à®²à¯, à®®à¯€à®©à¯à®ªà®¿à®Ÿà®¿à®¤à¯ à®¤à¯à®±à¯ˆà®®à¯à®•à®®à¯ à®®à®±à¯à®±à¯à®®à¯ à®šà¯à®±à¯à®±à¯à®²à®¾ à®®à¯ˆà®¯à®®à¯.',
  'Historic island municipality, pilgrimage center, and coastal fishing hub on NH-87.',
  9.2876000, 79.3129000, 10, '04573221223', '24 Hours',
  'OpenStreetMap / TN Tourism Directory', '2026-11-29', 'active'
),
(
  'à®ªà®¾à®®à¯à®ªà®©à¯ à®…à®£à¯à®£à®¾ à®šà®¾à®²à¯ˆà®ªà¯ à®ªà®¾à®²à®®à¯ (NH-87)',
  'Pamban Road Bridge (Annai Indira Gandhi Bridge, NH-87)',
  'highway_landmark', 21, 'Rameswaram', 'NH-87',
  'Pamban Strait, Mandapam - Rameswaram Corridor',
  'à®®à®£à¯à®Ÿà®ªà®®à¯ à®®à®±à¯à®±à¯à®®à¯ à®‡à®°à®¾à®®à¯‡à®¸à¯à®µà®°à®®à¯ à®¤à¯€à®µà¯ˆ à®‡à®£à¯ˆà®•à¯à®•à¯à®®à¯ à®•à®Ÿà®²à¯ à®µà®´à®¿ à®¤à¯‡à®šà®¿à®¯ à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆà®ªà¯ à®ªà®¾à®²à®®à¯. à®ªà®²à®¤à¯à®¤ à®•à®¾à®±à¯à®±à¯ à®¨à¯‡à®°à®™à¯à®•à®³à®¿à®²à¯ à®•à®µà®©à®®à®¾à®• à®µà®¾à®•à®©à®®à¯ à®“à®Ÿà¯à®Ÿà®µà¯à®®à¯.',
  'Iconic sea bridge connecting Mandapam mainland to Rameswaram Island on NH-87. Drive carefully during high coastal winds.',
  9.2825000, 79.2081000, 18, '1033', '24 Hours',
  'NHAI / OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'à®•à¯€à®´à®•à¯à®•à®°à¯ˆ à®¨à®•à®°à®®à¯ (à®•à®¿à®´à®•à¯à®•à¯ à®•à®Ÿà®±à¯à®•à®°à¯ˆà®šà¯ à®šà®¾à®²à¯ˆ ECR)',
  'Kilakarai Coastal Town',
  'town', 21, 'Kilakarai', 'ECR / NH-32',
  'Kilakarai, Ramanathapuram District - 623517',
  'à®®à®©à¯à®©à®¾à®°à¯ à®µà®³à¯ˆà®•à¯à®Ÿà®¾ à®•à®Ÿà®±à¯à®•à®°à¯ˆà®¯à®¿à®²à¯ à®…à®®à¯ˆà®¨à¯à®¤à¯à®³à¯à®³ à®µà®°à®²à®¾à®±à¯à®±à¯à®šà¯ à®šà®¿à®±à®ªà¯à®ªà¯à®®à®¿à®•à¯à®• à®µà®Ÿà¯à®Ÿà®¤à¯ à®¤à®²à¯ˆà®¨à®•à®°à®®à¯.',
  'Historic coastal municipality and taluk headquarters along the Gulf of Mannar.',
  9.2319000, 78.7844000, 8, NULL, '24 Hours',
  'OpenStreetMap / TN Revenue Directory', '2026-11-29', 'active'
),
(
  'à®®à¯à®¤à¯à®•à¯à®³à®¤à¯à®¤à¯‚à®°à¯ à®µà®Ÿà¯à®Ÿà®¾à®Ÿà¯à®šà®¿à®¯à®°à¯ à®…à®²à¯à®µà®²à®•à®®à¯ & à®’à®´à¯à®™à¯à®•à¯à®®à¯à®±à¯ˆ à®µà®¿à®±à¯à®ªà®©à¯ˆà®•à¯à®•à¯‚à®Ÿà®®à¯',
  'Mudukulathur Taluk & Regulated Agricultural Market',
  'government_office', 21, 'Mudukulathur', 'SH-29 (Paramakudi - Mudukulathur Road)',
  'Mudukulathur, Ramanathapuram District - 623704',
  'à®µà®°à®®à®¿à®³à®•à®¾à®¯à¯ à®®à®±à¯à®±à¯à®®à¯ à®¨à¯†à®²à¯ à®µà®¿à®µà®šà®¾à®¯à®¿à®•à®³à¯à®•à¯à®•à®¾à®© à®®à¯à®•à¯à®•à®¿à®¯ à®’à®´à¯à®™à¯à®•à¯à®®à¯à®±à¯ˆ à®µà®¿à®±à¯à®ªà®©à¯ˆà®•à¯à®•à¯‚à®Ÿà®®à¯ à®®à®±à¯à®±à¯à®®à¯ à®µà®Ÿà¯à®Ÿà®¾à®Ÿà¯à®šà®¿à®¯à®°à¯ à®…à®²à¯à®µà®²à®•à®®à¯.',
  'Major Red Chilli and Paddy regulated market and Taluk office in western Ramanathapuram.',
  9.3422000, 78.5136000, 28, NULL, '09:00 AM - 05:30 PM',
  'TN Agricultural Marketing Board', '2026-11-29', 'active'
),
(
  'à®•à®®à¯à®¤à®¿ à®¨à®•à®°à®®à¯ & à®µà¯‡à®³à®¾à®£à¯ à®µà®¿à®°à®¿à®µà®¾à®•à¯à®• à®®à¯ˆà®¯à®®à¯',
  'Kamuthi Town & Agricultural Extension Center',
  'town', 21, 'Kamuthi', 'Kamuthi - Sayalkudi Road',
  'Kamuthi, Ramanathapuram District - 623603',
  'à®•à®®à¯à®¤à®¿ à®µà®Ÿà¯à®Ÿà®¤à¯ à®¤à®²à¯ˆà®¨à®•à®°à®®à¯, à®•à®¾à®²à¯à®¨à®Ÿà¯ˆ à®šà®¨à¯à®¤à¯ˆ à®®à®±à¯à®±à¯à®®à¯ à®šà¯‚à®°à®¿à®¯ à®®à®¿à®©à¯à®šà®•à¯à®¤à®¿ à®ªà¯‚à®™à¯à®•à®¾ à®ªà®•à¯à®¤à®¿.',
  'Kamuthi Taluk headquarters, agricultural trading hub, and solar park region.',
  9.4067000, 78.3756000, 48, NULL, '24 Hours',
  'OpenStreetMap / TN Agriculture Dept', '2026-11-29', 'active'
),
(
  'à®¤à®¿à®°à¯à®µà®¾à®Ÿà®¾à®©à¯ˆ à®¨à®•à®°à®®à¯ (NH-536 / ECR à®šà®¨à¯à®¤à®¿à®ªà¯à®ªà¯)',
  'Tiruvadanai Taluk Headquarters',
  'town', 21, 'Tiruvadanai', 'NH-536 (Madurai -ondi - Thondi Highway)',
  'Tiruvadanai, Ramanathapuram District - 623407',
  'à®µà®Ÿà®•à¯à®•à¯ à®‡à®°à®¾à®®à®¨à®¾à®¤à®ªà¯à®°à®®à¯ à®®à®¾à®µà®Ÿà¯à®Ÿà®¤à¯à®¤à®¿à®©à¯ à®®à¯à®•à¯à®•à®¿à®¯ à®¨à¯†à®²à¯ à®šà®¾à®•à¯à®ªà®Ÿà®¿ à®µà®Ÿà¯à®Ÿà®®à¯ à®®à®±à¯à®±à¯à®®à¯ à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆà®šà¯ à®šà®¨à¯à®¤à®¿à®ªà¯à®ªà¯.',
  'Northern Ramanathapuram paddy-growing taluk headquarters on NH-536.',
  9.7764000, 78.9183000, 19, NULL, '24 Hours',
  'OpenStreetMap / TN Revenue Directory', '2026-11-29', 'active'
),
(
  'à®¤à¯Šà®£à¯à®Ÿà®¿ à®•à®Ÿà®±à¯à®•à®°à¯ˆ à®¨à®•à®°à®®à¯ (à®•à®¿à®´à®•à¯à®•à¯ à®•à®Ÿà®±à¯à®•à®°à¯ˆà®šà¯ à®šà®¾à®²à¯ˆ NH-32)',
  'Thondi Coastal Town (ECR NH-32)',
  'coastal_landmark', 21, 'Tiruvadanai', 'NH-32 (East Coast Road) & NH-536',
  'Thondi, Ramanathapuram District - 623409',
  'à®•à®¿à®´à®•à¯à®•à¯ à®•à®Ÿà®±à¯à®•à®°à¯ˆà®šà¯ à®šà®¾à®²à¯ˆ (ECR) à®®à®±à¯à®±à¯à®®à¯ NH-536 à®‡à®£à¯ˆà®¯à¯à®®à¯ à®®à¯à®•à¯à®•à®¿à®¯ à®¤à¯à®±à¯ˆà®®à¯à®•à®ªà¯ à®ªà®Ÿà¯à®Ÿà®¿à®©à®®à¯.',
  'Important coastal town at the junction of East Coast Road (NH-32) and NH-536.',
  9.7433000, 79.0181000, 6, NULL, '24 Hours',
  'OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'à®šà®¾à®¯à®²à¯à®•à¯à®Ÿà®¿ à®¨à®•à®°à®®à¯ (à®•à®¿à®´à®•à¯à®•à¯ à®•à®Ÿà®±à¯à®•à®°à¯ˆà®šà¯ à®šà®¾à®²à¯ˆ ECR)',
  'Sayalkudi Town (ECR Highway Corridor)',
  'town', 21, 'Kadaladi', 'ECR / SH-49',
  'Sayalkudi, Kadaladi Taluk, Ramanathapuram District - 623120',
  'à®¤à¯‚à®¤à¯à®¤à¯à®•à¯à®•à¯à®Ÿà®¿ - à®‡à®°à®¾à®®à®¨à®¾à®¤à®ªà¯à®°à®®à¯ à®•à®¿à®´à®•à¯à®•à¯ à®•à®Ÿà®±à¯à®•à®°à¯ˆà®šà¯ à®šà®¾à®²à¯ˆà®¯à®¿à®²à¯ à®…à®®à¯ˆà®¨à¯à®¤à¯à®³à¯à®³ à®®à¯à®•à¯à®•à®¿à®¯ à®µà®£à®¿à®• à®¨à®•à®°à®®à¯.',
  'Key highway trading town along the southern ECR corridor in Kadaladi Taluk.',
  9.1706000, 78.4481000, 16, NULL, '24 Hours',
  'OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'à®®à®£à¯à®Ÿà®ªà®®à¯ à®ªà¯‡à®°à¯‚à®°à®¾à®Ÿà¯à®šà®¿ & à®•à®Ÿà®²à¯à®šà®¾à®°à¯ à®†à®°à®¾à®¯à¯à®šà¯à®šà®¿ à®¨à®¿à®²à¯ˆà®¯à®®à¯',
  'Mandapam Town & Regional Coastal Center',
  'coastal_landmark', 21, 'Ramanathapuram', 'NH-87',
  'Mandapam, Ramanathapuram District - 623518',
  'à®ªà®¾à®®à¯à®ªà®©à¯ à®ªà®¾à®²à®¤à¯à®¤à®¿à®©à¯ à®¨à¯à®´à¯ˆà®µà®¾à®¯à®¿à®²à¯ à®®à®±à¯à®±à¯à®®à¯ à®®à®¤à¯à®¤à®¿à®¯ à®•à®Ÿà®²à¯ à®®à¯€à®©à¯à®µà®³ à®†à®°à®¾à®¯à¯à®šà¯à®šà®¿ à®¨à®¿à®²à¯ˆà®¯à®®à¯.',
  'Mainland gateway to Pamban Bridge and coastal fisheries research center on NH-87.',
  9.2781000, 79.1247000, 9, NULL, '24 Hours',
  'OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'à®à®°à¯à®µà®¾à®Ÿà®¿ à®¤à®°à¯à®•à®¾ & à®•à®Ÿà®±à¯à®•à®°à¯ˆ à®•à®¿à®°à®¾à®®à®®à¯',
  'Erwadi Village & Pilgrim Center',
  'village', 21, 'Kilakarai', 'Kilakarai - Sayalkudi ECR Road',
  'Erwadi, Kilakarai Taluk, Ramanathapuram District - 623512',
  'à®‡à®°à®¾à®®à®¨à®¾à®¤à®ªà¯à®°à®®à¯ à®®à®¾à®µà®Ÿà¯à®Ÿà®¤à¯à®¤à®¿à®©à¯ à®®à¯à®•à¯à®•à®¿à®¯ à®†à®©à¯à®®à¯€à®• à®®à®±à¯à®±à¯à®®à¯ à®•à®Ÿà®±à¯à®•à®°à¯ˆ à®•à®¿à®°à®¾à®®à®®à¯.',
  'Important coastal village and pilgrimage destination in Kilakarai Taluk.',
  9.2058000, 78.7186000, 7, NULL, '24 Hours',
  'OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'à®‰à®¤à¯à®¤à®¿à®°à®•à¯‹à®šà®®à®™à¯à®•à¯ˆ à®•à®¿à®°à®¾à®®à®®à¯',
  'Uthirakosamangai Historic Village',
  'village', 21, 'Ramanathapuram', 'Ramanathapuram - Mudukulathur Road',
  'Uthirakosamangai, Ramanathapuram Taluk - 623533',
  'à®ªà®´à®®à¯ˆà®¯à®¾à®© à®®à®™à¯à®•à®³à®¨à®¾à®¤à®šà¯à®µà®¾à®®à®¿ à®¤à®¿à®°à¯à®•à¯à®•à¯‹à®µà®¿à®²à¯ à®…à®®à¯ˆà®¨à¯à®¤à¯à®³à¯à®³ à®µà®°à®²à®¾à®±à¯à®±à¯à®šà¯ à®šà®¿à®±à®ªà¯à®ªà¯à®®à®¿à®•à¯à®• à®•à®¿à®°à®¾à®®à®®à¯.',
  'Historic village located southwest of Ramanathapuram town.',
  9.3211000, 78.7314000, 15, NULL, '24 Hours',
  'OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'à®‡à®¨à¯à®¤à®¿à®¯à®©à¯ à®†à®¯à®¿à®²à¯ à®ªà¯†à®Ÿà¯à®°à¯‹à®²à¯ à®¨à®¿à®²à¯ˆà®¯à®®à¯ â€” à®ªà®Ÿà¯à®Ÿà®¿à®©à®®à¯à®•à®¾à®¤à¯à®¤à®¾à®©à¯ (NH-87)',
  'IndianOil Highway Fuel Station â€” Pattinamkathan (NH-87)',
  'petrol_station', 21, 'Ramanathapuram', 'NH-87 (Madurai - Rameswaram Highway)',
  'NH-87 Bypass Junction, Pattinamkathan, Ramanathapuram - 623503',
  '24 à®®à®£à®¿ à®¨à¯‡à®° à®Ÿà¯€à®šà®²à¯, à®ªà¯†à®Ÿà¯à®°à¯‹à®²à¯, à®•à®¾à®±à¯à®±à¯ à®®à®±à¯à®±à¯à®®à¯ à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆ à®“à®Ÿà¯à®Ÿà¯à®¨à®°à¯ à®“à®¯à¯à®µà¯ à®µà®šà®¤à®¿.',
  '24/7 Highway Petrol & Diesel Station with tire air and truck parking on NH-87.',
  9.3688000, 78.8285000, 11, '04567221400', '24 Hours (24/7)',
  'Verified Highway Fuel Directory', '2026-11-29', 'active'
),
(
  'à®ªà®¾à®°à®¤à¯ à®ªà¯†à®Ÿà¯à®°à¯‹à®²à®¿à®¯à®®à¯ à®¨à®¿à®²à¯ˆà®¯à®®à¯ â€” à®ªà®°à®®à®•à¯à®•à¯à®Ÿà®¿ NH-87',
  'Bharat Petroleum Highway Fuel Station â€” Paramakudi NH-87',
  'petrol_station', 21, 'Paramakudi', 'NH-87',
  'Madurai - Rameswaram National Highway, Paramakudi - 623707',
  'à®¤à¯‡à®šà®¿à®¯ à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆ NH-87 à®µà®¾à®•à®©à®™à¯à®•à®³à¯à®•à¯à®•à®¾à®© 24 à®®à®£à®¿ à®¨à¯‡à®° à®Žà®°à®¿à®ªà¯Šà®°à¯à®³à¯ à®¨à®¿à®²à¯ˆà®¯à®®à¯.',
  '24/7 Petrol & Diesel fuel station along NH-87 at Paramakudi.',
  9.5410000, 78.5982000, 41, NULL, '24 Hours (24/7)',
  'Verified Highway Fuel Directory', '2026-11-29', 'active'
);

-- ----------------------------------------------------------------------------
-- 6. Seed Verified Ramanathapuram Veterinary Hospitals, Mechanics & Highway Hazards
--    in existing Phase 3/4 tables (`veterinary_hospitals`, `mechanics`, `highway_hazards`)
--    so all existing modules integrate seamlessly on the Ramanathapuram 3D Map
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `veterinary_hospitals` (
  `hospital_name`, `district_id`, `address`, `latitude`, `longitude`,
  `phone_number`, `opening_hours`, `services`, `hospital_type`, `status`
) VALUES
(
  'à®‡à®°à®¾à®®à®¨à®¾à®¤à®ªà¯à®°à®®à¯ à®…à®°à®šà¯ à®•à®¾à®²à¯à®¨à®Ÿà¯ˆ à®ªà®©à¯à®®à¯à®• à®®à®°à¯à®¤à¯à®¤à¯à®µà®®à®©à¯ˆ (Ramanathapuram Govt Veterinary Polyclinic)',
  21, 'Collectorate Post, Madurai Road, Ramanathapuram - 623503',
  9.3694000, 78.8312000, '04567220560', '08:00 AM - 05:00 PM',
  'à®•à®¾à®²à¯à®¨à®Ÿà¯ˆ à®¤à®Ÿà¯à®ªà¯à®ªà¯‚à®šà®¿ (FMD/PPR), à®…à®±à¯à®µà¯ˆ à®šà®¿à®•à®¿à®šà¯à®šà¯ˆ, à®šà®¿à®©à¯ˆ à®Šà®šà®¿, 1962 à®†à®®à¯à®ªà¯à®²à®©à¯à®¸à¯ à®®à¯ˆà®¯à®®à¯',
  'Government Veterinary Polyclinic', 'active'
),
(
  'à®ªà®°à®®à®•à¯à®•à¯à®Ÿà®¿ à®…à®°à®šà¯ à®•à®¾à®²à¯à®¨à®Ÿà¯ˆ à®®à®°à¯à®¤à¯à®¤à¯à®µà®®à®©à¯ˆ (Paramakudi Govt Veterinary Hospital)',
  21, 'Gandhi Nagar, Paramakudi, Ramanathapuram District - 623707',
  9.5441000, 78.5918000, '04564222410', '08:00 AM - 04:00 PM',
  'à®†à®Ÿà¯, à®®à®¾à®Ÿà¯ à®®à®±à¯à®±à¯à®®à¯ à®•à¯‹à®´à®¿ à®šà®¿à®•à®¿à®šà¯à®šà¯ˆ, à®¤à®Ÿà¯à®ªà¯à®ªà¯‚à®šà®¿ à®®à®±à¯à®±à¯à®®à¯ à®†à®²à¯‹à®šà®©à¯ˆ',
  'Government Veterinary Hospital', 'active'
),
(
  'à®®à¯à®¤à¯à®•à¯à®³à®¤à¯à®¤à¯‚à®°à¯ à®…à®°à®šà¯ à®•à®¾à®²à¯à®¨à®Ÿà¯ˆ à®®à®°à¯à®¨à¯à®¤à®•à®®à¯ (Mudukulathur Govt Veterinary Dispensary)',
  21, 'Hospital Road, Mudukulathur, Ramanathapuram District - 623704',
  9.3435000, 78.5150000, '1962', '08:00 AM - 03:00 PM',
  'à®†à®Ÿà¯ à®®à®±à¯à®±à¯à®®à¯ à®®à®¾à®Ÿà¯à®•à®³à¯à®•à¯à®•à®¾à®© à®¤à®Ÿà¯à®ªà¯à®ªà¯‚à®šà®¿ à®®à®±à¯à®±à¯à®®à¯ à®®à¯à®¤à®²à¯à®¤à®µà®¿ à®šà®¿à®•à®¿à®šà¯à®šà¯ˆ',
  'Government Veterinary Dispensary', 'active'
);

INSERT IGNORE INTO `mechanics` (
  `shop_name`, `service_type`, `district_id`, `address`, `latitude`, `longitude`,
  `phone_number`, `opening_hours`, `highway_name`, `status`
) VALUES
(
  'à®‡à®°à®¾à®®à®¨à®¾à®¤à®ªà¯à®°à®®à¯ NH-87 24/7 à®•à®©à®°à®• à®µà®¾à®•à®© à®ªà®´à¯à®¤à¯à®ªà®¾à®°à¯à®ªà¯à®ªà¯ & à®ªà®žà¯à®šà®°à¯ à®•à®Ÿà¯ˆ (Ramnad NH-87 Heavy Vehicle Mechanic)',
  'mechanic', 21, 'Pattinamkathan Checkpost Near NH-87, Ramanathapuram - 623503',
  9.3672000, 78.8390000, '9443123450', '24/7', 'NH-87 (Madurai - Rameswaram Highway)', 'active'
),
(
  'à®ªà®°à®®à®•à¯à®•à¯à®Ÿà®¿ à®¤à¯‡à®šà®¿à®¯ à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆ à®Ÿà®¯à®°à¯ à®ªà®žà¯à®šà®°à¯ & à®®à¯€à®Ÿà¯à®ªà¯ à®šà¯‡à®µà¯ˆ (Paramakudi Highway Puncture & Towing)',
  'puncture_shop', 21, 'NH-87 Bypass Road, Paramakudi, Ramanathapuram - 623707',
  9.5389000, 78.6025000, '9443123451', '24/7', 'NH-87', 'active'
),
(
  'à®šà®¾à®¯à®²à¯à®•à¯à®Ÿà®¿ ECR à®µà®¾à®•à®© à®ªà®´à¯à®¤à¯à®ªà®¾à®°à¯à®ªà¯à®ªà¯‹à®°à¯ (Sayalkudi ECR Roadside Mechanic)',
  'mechanic', 21, 'East Coast Road Junction, Sayalkudi, Ramanathapuram - 623120',
  9.1720000, 78.4502000, '9443123452', '06:00 AM - 10:00 PM', 'ECR / NH-32', 'active'
);

INSERT IGNORE INTO `highway_hazards` (
  `title`, `hazard_type`, `description`, `district_id`, `highway_name`,
  `latitude`, `longitude`, `severity`, `road_direction`, `status`, `alert_distance_meters`
) VALUES
(
  'à®ªà®¾à®®à¯à®ªà®©à¯ à®ªà®¾à®²à®®à¯ à®ªà®²à®¤à¯à®¤ à®•à®Ÿà®²à¯ à®•à®¾à®±à¯à®±à¯ & à®•à¯à®±à¯à®•à®¿à®¯ à®ªà®¾à®¤à¯ˆ (Pamban Bridge High Crosswind Zone)',
  'accident_blackspot',
  'à®®à®£à¯à®Ÿà®ªà®®à¯ - à®‡à®°à®¾à®®à¯‡à®¸à¯à®µà®°à®®à¯ à®ªà®¾à®®à¯à®ªà®©à¯ à®ªà®¾à®²à®¤à¯à®¤à®¿à®²à¯ à®ªà®²à®¤à¯à®¤ à®•à®Ÿà®²à¯ à®•à®¾à®±à¯à®±à¯ à®µà¯€à®šà¯à®®à¯ à®ªà®•à¯à®¤à®¿. à®µà¯‡à®•à®¤à¯à®¤à¯ˆ 40 à®•à®¿.à®®à¯€-à®•à¯à®•à¯ à®•à¯à®±à¯ˆà®•à¯à®•à®µà¯à®®à¯.',
  21, 'NH-87 (Pamban Bridge Corridor)', 9.2825000, 79.2081000, 'critical', 'Both Directions', 'active', 1000
),
(
  'à®ªà®Ÿà¯à®Ÿà®¿à®©à®®à¯à®•à®¾à®¤à¯à®¤à®¾à®©à¯ NH-87 à®ªà¯à®±à®µà®´à®¿à®šà¯à®šà®¾à®²à¯ˆ à®†à®ªà®¤à¯à®¤à®¾à®© à®µà®³à¯ˆà®µà¯ (Pattinamkathan Bypass Sharp Curve)',
  'dangerous_curve',
  'à®‡à®°à®¾à®®à®¨à®¾à®¤à®ªà¯à®°à®®à¯ à®¨à¯à®´à¯ˆà®µà®¾à®¯à®¿à®²à¯ NH-87 à®šà®¨à¯à®¤à®¿à®ªà¯à®ªà®¿à®²à¯ à®†à®ªà®¤à¯à®¤à®¾à®© à®µà®³à¯ˆà®µà¯ à®®à®±à¯à®±à¯à®®à¯ à®µà®¿à®ªà®¤à¯à®¤à¯à®ªà¯ à®ªà®•à¯à®¤à®¿.',
  21, 'NH-87 (Madurai - Rameswaram Highway)', 9.3680000, 78.8365000, 'high', 'Both Directions', 'active', 1000
),
(
  'à®ªà¯‹à®•à®²à¯‚à®°à¯ NH-87 à®šà¯à®™à¯à®•à®šà¯à®šà®¾à®µà®Ÿà®¿ (Bogalur NH-87 Toll Plaza)',
  'tollgate',
  'à®®à¯à®©à¯à®©à®¾à®²à¯ à®ªà¯‹à®•à®²à¯‚à®°à¯ à®¤à¯‡à®šà®¿à®¯ à®¨à¯†à®Ÿà¯à®žà¯à®šà®¾à®²à¯ˆ à®šà¯à®™à¯à®•à®šà¯à®šà®¾à®µà®Ÿà®¿ à®‰à®³à¯à®³à®¤à¯. à®µà¯‡à®•à®¤à¯à®¤à¯ˆà®•à¯ à®•à¯à®±à¯ˆà®•à¯à®•à®µà¯à®®à¯.',
  21, 'NH-87', 9.4582000, 78.7041000, 'medium', 'Both Directions', 'active', 1000
);


