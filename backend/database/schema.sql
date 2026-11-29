-- ============================================================================
-- Ungalin Nanban (உங்களின் நண்பன்) - MySQL Database Schema (Phase 1)
-- Character Set: utf8mb4 (Full Tamil Unicode & Emoji Support)
-- Engine: InnoDB
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE DATABASE IF NOT EXISTS `if0_40257526_ungalinnanban`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `if0_40257526_ungalinnanban`;

-- ----------------------------------------------------------------------------
-- 1. Table: districts (38 Districts of Tamil Nadu)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `districts`;
CREATE TABLE `districts` (
  `id` SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `district_code` VARCHAR(10) NOT NULL,
  `name_en` VARCHAR(100) NOT NULL,
  `name_ta` VARCHAR(150) NOT NULL,
  `headquarters_en` VARCHAR(100) NOT NULL,
  `headquarters_ta` VARCHAR(150) NOT NULL,
  `region` VARCHAR(50) NOT NULL DEFAULT 'Tamil Nadu',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_districts_code` (`district_code`),
  UNIQUE KEY `uk_districts_name_en` (`name_en`),
  KEY `idx_districts_active` (`is_active`),
  KEY `idx_districts_region` (`region`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. Table: users
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `full_name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `email_verified_at` DATETIME DEFAULT NULL,
  `mobile_number` VARCHAR(20) DEFAULT NULL,
  `phone` VARCHAR(20) DEFAULT NULL,
  `password_hash` VARCHAR(255) DEFAULT NULL COMMENT 'Bcrypt/Argon2id hash; never store plain text',
  `user_role` ENUM('driver', 'farmer', 'livestock_owner', 'general') NOT NULL DEFAULT 'general',
  `district_id` SMALLINT UNSIGNED DEFAULT NULL,
  `preferred_language` ENUM('ta', 'en') NOT NULL DEFAULT 'ta',
  `account_status` ENUM('active', 'suspended', 'pending', 'deactivated') NOT NULL DEFAULT 'active',
  `is_email_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_login_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_users_email` (`email`),
  UNIQUE KEY `uk_users_phone` (`phone`),
  KEY `idx_users_district` (`district_id`),
  KEY `idx_users_role_active` (`user_role`, `is_active`),
  KEY `idx_users_account_status` (`account_status`),
  KEY `idx_users_email_verified_at` (`email_verified_at`),
  KEY `idx_users_created_at` (`created_at`),
  CONSTRAINT `fk_users_district`
    FOREIGN KEY (`district_id`) REFERENCES `districts` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. Table: user_settings
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `user_settings`;
CREATE TABLE `user_settings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `preferred_language` ENUM('ta', 'en') NOT NULL DEFAULT 'ta',
  `theme_preference` ENUM('dark', 'light', 'system') NOT NULL DEFAULT 'dark',
  `voice_alerts_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `drowsiness_alerts_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `weather_notifications` TINYINT(1) NOT NULL DEFAULT 1,
  `market_notifications` TINYINT(1) NOT NULL DEFAULT 1,
  `emergency_contact_phone` VARCHAR(20) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_settings_user` (`user_id`),
  CONSTRAINT `fk_user_settings_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. Table: admin_users
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `admin_users`;
CREATE TABLE `admin_users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(60) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `full_name` VARCHAR(120) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL COMMENT 'Hashed using PHP password_hash(PASSWORD_DEFAULT)',
  `role` ENUM('super_admin', 'district_officer', 'content_editor', 'moderator') NOT NULL DEFAULT 'content_editor',
  `assigned_district_id` SMALLINT UNSIGNED DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `last_login_at` DATETIME DEFAULT NULL,
  `last_login_ip` VARCHAR(45) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_admin_users_username` (`username`),
  UNIQUE KEY `uk_admin_users_email` (`email`),
  KEY `idx_admin_users_role_active` (`role`, `is_active`),
  KEY `idx_admin_users_district` (`assigned_district_id`),
  CONSTRAINT `fk_admin_users_district`
    FOREIGN KEY (`assigned_district_id`) REFERENCES `districts` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. Table: audit_logs
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `audit_logs`;
CREATE TABLE `audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_type` ENUM('user', 'admin', 'system') NOT NULL,
  `actor_user_id` BIGINT UNSIGNED DEFAULT NULL,
  `actor_admin_id` INT UNSIGNED DEFAULT NULL,
  `action` VARCHAR(100) NOT NULL,
  `entity_type` VARCHAR(80) DEFAULT NULL,
  `entity_id` VARCHAR(64) DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(255) DEFAULT NULL,
  `details_json` JSON DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_actor_type` (`actor_type`),
  KEY `idx_audit_actor_user` (`actor_user_id`),
  KEY `idx_audit_actor_admin` (`actor_admin_id`),
  KEY `idx_audit_action_created` (`action`, `created_at`),
  KEY `idx_audit_entity` (`entity_type`, `entity_id`),
  CONSTRAINT `fk_audit_logs_user`
    FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_audit_logs_admin`
    FOREIGN KEY (`actor_admin_id`) REFERENCES `admin_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. Table: email_otps (Phase 2 Email OTP Authentication)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `email_otps`;
CREATE TABLE `email_otps` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(191) NOT NULL,
  `otp_hash` VARCHAR(255) NOT NULL COMMENT 'Bcrypt/Argon2id hash of the 6-digit OTP; never store plain text',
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
-- 7. Table: registration_verifications (Single-use temporary registration references)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `registration_verifications`;
CREATE TABLE `registration_verifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(191) NOT NULL,
  `reference_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 hash of single-use verification_reference',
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
-- 8. Table: user_sessions (Hashed bearer session tokens)
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `user_sessions`;
CREATE TABLE `user_sessions` (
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
-- 9. Table: auth_rate_limits
-- ----------------------------------------------------------------------------
DROP TABLE IF EXISTS `auth_rate_limits`;
CREATE TABLE `auth_rate_limits` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `rate_key` VARCHAR(255) NOT NULL,
  `action` VARCHAR(50) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_auth_rate_limits_lookup` (`rate_key`, `action`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================================
-- Seed Data: All 38 Districts of Tamil Nadu
-- ============================================================================
INSERT INTO `districts` (`district_code`, `name_en`, `name_ta`, `headquarters_en`, `headquarters_ta`, `region`) VALUES
('TN-ARI', 'Ariyalur', 'அரியலூர்', 'Ariyalur', 'அரியலூர்', 'Central'),
('TN-CGL', 'Chengalpattu', 'செங்கல்பட்டு', 'Chengalpattu', 'செங்கல்பட்டு', 'North'),
('TN-CHN', 'Chennai', 'சென்னை', 'Chennai', 'சென்னை', 'North'),
('TN-CBE', 'Coimbatore', 'கோயம்புத்தூர்', 'Coimbatore', 'கோயம்புத்தூர்', 'West'),
('TN-CUD', 'Cuddalore', 'கடலூர்', 'Cuddalore', 'கடலூர்', 'North'),
('TN-DPI', 'Dharmapuri', 'தர்மபுரி', 'Dharmapuri', 'தர்மபுரி', 'West'),
('TN-DGL', 'Dindigul', 'திண்டுக்கல்', 'Dindigul', 'திண்டுக்கல்', 'South'),
('TN-ERD', 'Erode', 'ஈரோடு', 'Erode', 'ஈரோடு', 'West'),
('TN-KLK', 'Kallakurichi', 'கள்ளக்குறிச்சி', 'Kallakurichi', 'கள்ளக்குறிச்சி', 'North'),
('TN-KPM', 'Kancheepuram', 'காஞ்சிபுரம்', 'Kancheepuram', 'காஞ்சிபுரம்', 'North'),
('TN-KKI', 'Kanniyakumari', 'கன்னியாகுமரி', 'Nagercoil', 'நாகர்கோவில்', 'South'),
('TN-KAR', 'Karur', 'கரூர்', 'Karur', 'கரூர்', 'Central'),
('TN-KGI', 'Krishnagiri', 'கிருஷ்ணகிரி', 'Krishnagiri', 'கிருஷ்ணகிரி', 'West'),
('TN-MDU', 'Madurai', 'மதுரை', 'Madurai', 'மதுரை', 'South'),
('TN-MYD', 'Mayiladuthurai', 'மயிலாடுதுறை', 'Mayiladuthurai', 'மயிலாடுதுறை', 'Central'),
('TN-NGP', 'Nagapattinam', 'நாகப்பட்டினம்', 'Nagapattinam', 'நாகப்பட்டினம்', 'Central'),
('TN-NMK', 'Namakkal', 'நாமக்கல்', 'Namakkal', 'நாமக்கல்', 'West'),
('TN-NLG', 'Nilgiris', 'நீலகிரி', 'Udhagamandalam', 'உதகமண்டலம்', 'West'),
('TN-PLR', 'Perambalur', 'பெரம்பலூர்', 'Perambalur', 'பெரம்பலூர்', 'Central'),
('TN-PDK', 'Pudukkottai', 'புதுக்கோட்டை', 'Pudukkottai', 'புதுக்கோட்டை', 'Central'),
('TN-RMD', 'Ramanathapuram', 'இராமநாதபுரம்', 'Ramanathapuram', 'இராமநாதபுரம்', 'South'),
('TN-RPT', 'Ranipet', 'இராணிப்பேட்டை', 'Ranipet', 'இராணிப்பேட்டை', 'North'),
('TN-SLM', 'Salem', 'சேலம்', 'Salem', 'சேலம்', 'West'),
('TN-SVG', 'Sivaganga', 'சிவகங்கை', 'Sivaganga', 'சிவகங்கை', 'South'),
('TN-TSI', 'Tenkasi', 'தென்காசி', 'Tenkasi', 'தென்காசி', 'South'),
('TN-TJV', 'Thanjavur', 'தஞ்சாவூர்', 'Thanjavur', 'தஞ்சாவூர்', 'Central'),
('TN-THN', 'Theni', 'தேனி', 'Theni', 'தேனி', 'South'),
('TN-TUT', 'Thoothukudi', 'தூத்துக்குடி', 'Thoothukudi', 'தூத்துக்குடி', 'South'),
('TN-TRY', 'Tiruchirappalli', 'திருச்சிராப்பள்ளி', 'Tiruchirappalli', 'திருச்சிராப்பள்ளி', 'Central'),
('TN-TNV', 'Tirunelveli', 'திருநெல்வேலி', 'Tirunelveli', 'திருநெல்வேலி', 'South'),
('TN-TPT', 'Tirupathur', 'திருப்பத்தூர்', 'Tirupathur', 'திருப்பத்தூர்', 'North'),
('TN-TPR', 'Tiruppur', 'திருப்பூர்', 'Tiruppur', 'திருப்பூர்', 'West'),
('TN-TLR', 'Tiruvallur', 'திருவள்ளூர்', 'Tiruvallur', 'திருவள்ளூர்', 'North'),
('TN-TVM', 'Tiruvannamalai', 'திருவண்ணாமலை', 'Tiruvannamalai', 'திருவண்ணாமலை', 'North'),
('TN-TVR', 'Tiruvarur', 'திருவாரூர்', 'Tiruvarur', 'திருவாரூர்', 'Central'),
('TN-VLR', 'Vellore', 'வேலூர்', 'Vellore', 'வேலூர்', 'North'),
('TN-VPM', 'Viluppuram', 'விழுப்புரம்', 'Viluppuram', 'விழுப்புரம்', 'North'),
('TN-VNR', 'Virudhunagar', 'விருதுநகர்', 'Virudhunagar', 'விருதுநகர்', 'South');
