-- ============================================================================
-- Ungalin Nanban (உங்களின் நண்பன்) - Phase 3 Database Migration
-- File: backend/database/migrations/003_phase3_admin_and_modules.sql
-- Purpose: Non-destructive migration for Admin Roles, Staff Permissions,
--          Admin Sessions, Highway Hazards, Market Prices, Veterinary Hospitals,
--          Mechanics, Government Schemes, Vaccination Camps, Marketplace
--          Moderation, User Reports, and Audit Logs.
-- ============================================================================

SET NAMES utf8mb4;
USE `if0_40257526_ungalinnanban`;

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
('super_admin', 'Super Admin', 'தலைமை நிர்வாகி', 'Full access to all modules, staff management, approvals, audit logs, and system settings.'),
('data_entry_staff', 'Data Entry Staff', 'தரவு உள்ளீட்டுப் பணியாளர்', 'Access restricted to assigned modules for viewing, adding, and editing permitted records.');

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
('dashboard', 'Dashboard', 'கட்டுப்பாட்டு அறை'),
('users', 'Users', 'பயனர்கள்'),
('districts', 'Districts', 'மாவட்டங்கள்'),
('highway_hazards', 'Highway Hazards', 'நெடுஞ்சாலை அபாயங்கள்'),
('market_prices', 'Market Prices', 'சந்தை விலைகள்'),
('veterinary_hospitals', 'Veterinary Hospitals', 'கால்நடை மருத்துவமனைகள்'),
('mechanics', 'Mechanics & Puncture Shops', 'வாகன பழுதுபார்ப்போர்'),
('government_schemes', 'Government Schemes', 'அரசு திட்டங்கள்'),
('vaccination_camps', 'Vaccination Camps', 'தடுப்பூசி முகாம்கள்'),
('marketplace', 'Marketplace Moderation', 'கால்நடை சந்தை'),
('user_reports', 'User Reports', 'பயனர் புகார்கள்'),
('staff', 'Staff Management', 'பணியாளர் மேலாண்மை'),
('audit_logs', 'Audit Logs', 'தணிக்கை பதிவுகள்'),
('settings', 'System Settings', 'அமைப்புகள்');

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
