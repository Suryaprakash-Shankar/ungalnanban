-- ============================================================================
-- Ungalin Nanban (உங்களின் நண்பன்) - Phase 7 Database Migration
-- File: backend/database/migrations/007_phase7_ai_assistant_and_greetings.sql
-- Purpose: Non-destructive migration for Gemini AI Assistant conversations &
--          messages, User Greeting & Voice Preferences (including consented DOB),
--          and Admin-configurable Festival Greetings & Shareable Templates.
-- ============================================================================

SET NAMES utf8mb4;
USE `if0_40257526_ungalinnanban`;

-- ----------------------------------------------------------------------------
-- 1. Register `festival_greetings` module in `admin_permissions`
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `admin_permissions` (`module_key`, `module_name_en`, `module_name_ta`) VALUES
('festival_greetings', 'Festival Greetings', 'பண்டிகை வாழ்த்துகள்');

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
  'தைப் பொங்கல் திருநாள்',
  'Thai Pongal Harvest Festival',
  '2027-01-14',
  'இனிய தைப் பொங்கல் நல்வாழ்த்துகள்!',
  'Happy Thai Pongal Wishes!',
  'தை பிறந்தால் வழி பிறக்கும்! உழவர் பெருமக்களுக்கும், கால்நடை வளர்ப்போருக்கும், உங்கள் குடும்பத்தினருக்கும் இனிய பொங்கல் நல்வாழ்த்துகள்.',
  'Wishing abundant harvest, prosperity, and joy to farmers, livestock owners, drivers, and families across Tamil Nadu this Thai Pongal!',
  'வணக்கம் {name}! உங்களின் நண்பன் செயலியின் சார்பாக உங்களுக்கும் உங்கள் குடும்பத்தினருக்கும் இனிய தைப் பொங்கல் மற்றும் மாட்டுப் பொங்கல் நல்வாழ்த்துகள். தை பிறந்தால் வழி பிறக்கும் என்ற முதுமொழிக்கு ஏற்ப, இந்தப் பொங்கல் திருநாள் உங்கள் விவசாயப் பணிகளில் அமோக விளைச்சலையும், கால்நடைச் செல்வங்களின் ஆரோக்கியத்தையும், நெடுஞ்சாலைப் பயணங்களில் முழுப் பாதுகாப்பையும் வழங்கட்டும். உழைக்கும் உழவர்களின் வாழ்வில் மகிழ்ச்சியும், செல்வமும், நிம்மதியும் பொங்கிப் பெருக உங்களின் நண்பன் மனதார வாழ்த்துகிறது. பொங்கலோ பொங்கல்!',
  'Hello {name}! On behalf of Ungalin Nanban, we wish you and your family a joyful Thai Pongal and Mattu Pongal. May this harvest season bring abundant crop yields to your fields, good health to your livestock, and safe journeys across every highway in Tamil Nadu. As the Pongal pot overflows with sweetness, may your home be filled with lasting peace, good health, prosperity, and happiness throughout the year. Happy Pongal from Ungalin Nanban!',
  'orange',
  1
),
(
  'tamil_new_year',
  'தமிழ்ப் புத்தாண்டு',
  'Tamil New Year (Puthandu)',
  '2027-04-14',
  'இனிய தமிழ்ப் புத்தாண்டு நல்வாழ்த்துகள்!',
  'Happy Tamil New Year!',
  'சித்திரை பிறக்கும் இப்புத்தாண்டில் உங்கள் இல்லத்தில் மகிழ்ச்சி, ஆரோக்கியம் மற்றும் வளம் பெருக இனிய தமிழ்ப் புத்தாண்டு நல்வாழ்த்துகள்.',
  'May this Chithirai Tamil New Year bring new beginnings, good health, and prosperity to you and your loved ones.',
  'வணக்கம் {name}! உங்களின் நண்பன் சார்பாக உங்களுக்கு இனிய தமிழ்ப் புத்தாண்டு நல்வாழ்த்துகள். மலரும் இந்தச் சித்திரைப் புத்தாண்டு உங்கள் வாழ்வில் புதிய நம்பிக்கையையும், தொழில் மற்றும் விவசாயத்தில் சிறப்பான முன்னேற்றத்தையும், குடும்பத்தில் நல்ல ஆரோக்கியத்தையும் அளிக்கட்டும். நீங்கள் மேற்கொள்ளும் ஒவ்வொரு பயணமும் பாதுகாப்பாகவும் வெற்றிகரமாகவும் அமைய உங்களின் நண்பன் எப்போதும் உங்களுடன் துணை நிற்கும். இனிய தமிழ்ப் புத்தாண்டு வாழ்த்துகள்!',
  'Hello {name}! Warm Tamil New Year wishes to you and your family from Ungalin Nanban. May this auspicious Chithirai Puthandu open doors to fresh opportunities, bountiful farming seasons, thriving livestock, and safe highway travels across Tamil Nadu. May peace, good health, and success accompany every step you take in the year ahead. Happy Tamil New Year!',
  'green',
  1
),
(
  'deepavali',
  'தீபாவளித் திருநாள்',
  'Deepavali Festival of Lights',
  '2026-11-08',
  'இனிய தீபாவளி நல்வாழ்த்துகள்!',
  'Happy Deepavali Wishes!',
  'ஒளிமயமான எதிர்காலமும், மகிழ்ச்சியும் உங்கள் இல்லத்தில் நிறைய இனிய தீபாவளித் திருநாள் நல்வாழ்த்துகள்.',
  'May the festival of lights brighten your home with happiness, health, safety, and prosperity. Happy Deepavali!',
  'வணக்கம் {name}! உங்களின் நண்பன் சார்பாக உங்களுக்கும் உங்கள் குடும்பத்தினருக்கும் இனிய தீபாவளித் திருநாள் நல்வாழ்த்துகள். தீபங்களின் ஒளி இருளைப் போக்குவது போல, உங்கள் வாழ்வில் உள்ள கவலைகள் அனைத்தும் நீங்கி, மகிழ்ச்சியும், ஆரோக்கியமும், செல்வ வளமும் நிறையட்டும். பண்டிகைக் காலப் பயணங்களின் போது நெடுஞ்சாலைகளில் கவனமாகவும் பாதுகாப்பாகவும் பயணம் செய்யுங்கள். உங்களுக்கும் உங்கள் அன்புக்குரியவர்களுக்கும் பாதுகாப்பான மற்றும் இனிய தீபாவளி நல்வாழ்த்துகள்!',
  'Hello {name}! Wishing you and your family a bright and joyful Deepavali from Ungalin Nanban. Just as rows of lamps dispel darkness, may this festival bring warmth, good health, abundant harvest, and prosperity into your home. If you are driving home for the celebrations, please drive safely on the highways and take adequate rest. Have a safe, blessed, and happy Deepavali!',
  'orange',
  1
),
(
  'ramadan_eid',
  'ரம்ஜான் பெருநாள்',
  'Ramadan / Eid-ul-Fitr',
  '2027-03-10',
  'இனிய ரம்ஜான் நல்வாழ்த்துகள்!',
  'Eid Mubarak & Warm Wishes!',
  'ஈகைத் திருநாளாம் ரம்ஜான் பெருநாளில் அன்பு, அமைதி, சகோதரத்துவம் மற்றும் வளம் பெருக இனிய நல்வாழ்த்துகள்.',
  'Wishing you peace, brotherhood, good health, and blessings on the joyous occasion of Ramadan / Eid. Eid Mubarak!',
  'வணக்கம் {name}! உங்களின் நண்பன் சார்பாக உங்களுக்கும் உங்கள் குடும்பத்தினருக்கும் இனிய ரம்ஜான் பெருநாள் நல்வாழ்த்துகள். அன்பு, கருணை, ஈகை மற்றும் சகோதரத்துவத்தைப் போற்றும் இந்தப் புனிதத் திருநாளில், உங்கள் இல்லத்தில் அமைதியும், நல்ல ஆரோக்கியமும், தொழில் மற்றும் விவசாயத்தில் செழிப்பும் நிறையட்டும். உங்கள் அனைத்து நற்காரியங்களும் வெற்றியடைய உங்களின் நண்பன் மனதார வாழ்த்துகிறது. இனிய ரம்ஜான் நல்வாழ்த்துகள்!',
  'Hello {name}! Warm Eid Mubarak wishes to you and your family from Ungalin Nanban. On this blessed occasion celebrating compassion, generosity, and unity, may your home be graced with lasting peace, good health, and prosperity in your livelihood and farming endeavors. May every journey you take be safe and rewarding. Eid Mubarak!',
  'green',
  1
),
(
  'christmas',
  'கிறிஸ்துமஸ் பெருவிழா',
  'Christmas Festival',
  '2026-12-25',
  'இனிய கிறிஸ்துமஸ் நல்வாழ்த்துகள்!',
  'Merry Christmas Wishes!',
  'அன்பும் அமைதியும் உங்கள் இல்லத்தில் தவழ இனிய கிறிஸ்துமஸ் பெருவிழா நல்வாழ்த்துகள்.',
  'Wishing you peace, joy, good health, and warm blessings this Christmas season. Merry Christmas!',
  'வணக்கம் {name}! உங்களின் நண்பன் சார்பாக உங்களுக்கும் உங்கள் குடும்பத்தினருக்கும் இனிய கிறிஸ்துமஸ் பெருவிழா நல்வாழ்த்துகள். அன்பையும் சமாதானத்தையும் விதைக்கும் இந்த நன்னாளில், உங்கள் வாழ்வில் மகிழ்ச்சியும், நல்ல ஆரோக்கியமும், விவசாயம் மற்றும் தொழிலில் மென்மேலும் வளர்ச்சியும் பெருகட்டும். குளிர்கால மற்றும் பண்டிகைக் கால இரவுப் பயணங்களில் பாதுகாப்பாக வாகனம் ஓட்டுங்கள். இனிய கிறிஸ்துமஸ் நல்வாழ்த்துகள்!',
  'Hello {name}! Wishing you and your loved ones a Merry Christmas from Ungalin Nanban. May this season of hope, kindness, and peace fill your home with good health, joyful moments, and success in all your agricultural and daily endeavors. Stay safe on the roads during your holiday travels. Merry Christmas and warm wishes!',
  'navy',
  1
);
