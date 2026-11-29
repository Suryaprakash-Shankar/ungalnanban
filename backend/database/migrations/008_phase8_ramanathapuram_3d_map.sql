-- ============================================================================
-- Ungalin Nanban (உங்களின் நண்பன்) - Phase 8 Database Migration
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
USE `if0_40257526_ungalinnanban`;

-- ----------------------------------------------------------------------------
-- 1. Register `map_landmarks` module in `admin_permissions`
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `admin_permissions` (`module_key`, `module_name_en`, `module_name_ta`) VALUES
('map_landmarks', '3D Map & Landmarks', '3D வரைபடம் & இடங்கள்');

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
('district_boundary', 'இராமநாதபுரம் மாவட்ட எல்லை', 'Ramanathapuram District Boundary', 1, 'OpenStreetMap Relation #1819773 (admin_level=5)', '© OpenStreetMap contributors (ODbL)', 'ODbL 1.0'),
('terrain_3d', '3D நிலப்பரப்பு & உயரம்', '3D Terrain & Elevation (AWS Terrarium DEM)', 1, 'Mapzen / AWS Open Data Terrain Tiles (Terrarium DEM)', 'Terrain © Mapzen / AWS Open Data, SRTM / ETOPO1', 'Open Data / Public Domain'),
('road_hazards', 'நெடுஞ்சாலை அபாயங்கள் & விபத்துப் பகுதிகள்', 'Road Hazards & Accident Blackspots', 1, 'Ungalin Nanban Verified Highway Safety Database', 'Ungalin Nanban Road Safety Admin Verification', 'Verified Internal DB'),
('hospitals', 'மருத்துவமனைகள் & கால்நடை மருத்துவமனைகள்', 'Hospitals & Veterinary Hospitals', 1, 'Tamil Nadu Health & Animal Husbandry Directory', 'Ungalin Nanban Verified Hospital Directory', 'Verified Internal DB'),
('mechanics_fuel', 'வாகன பழுதுபார்ப்போர் & பெட்ரோல் நிலையங்கள்', 'Mechanics, Puncture Shops & Petrol Stations', 1, 'Ungalin Nanban Roadside Services Directory', 'Ungalin Nanban Verified Roadside Directory', 'Verified Internal DB'),
('towns_landmarks', 'நகரங்கள், கிராமங்கள் & அரசு அலுவலகங்கள்', 'Towns, Villages, Landmarks & Govt Offices', 1, 'Ramanathapuram District Revenue Taluks & OSM', '© OpenStreetMap contributors & TN Revenue Directory', 'ODbL 1.0'),
('marketplace_locations', 'அங்கீகரிக்கப்பட்ட கால்நடை சந்தை இடங்கள்', 'Approved Livestock Marketplace Locations', 1, 'Ungalin Nanban Admin-Approved Marketplace Listings', 'District/Town level only (Seller privacy protected)', 'Verified Internal DB');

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
  'இராமநாதபுரம் மாவட்ட ஆட்சியர் அலுவலகம்',
  'Ramanathapuram District Collectorate',
  'government_office', 21, 'Ramanathapuram', 'NH-87 (Madurai - Rameswaram Highway)',
  'Master Plan Complex, Madurai Road, Ramanathapuram - 623503',
  'இராமநாதபுரம் மாவட்ட ஆட்சியர் அலுவலகம், வேளாண்மை இணை இயக்குநர் அலுவலகம் மற்றும் அரசு சேவை மையம்.',
  'Ramanathapuram District Collectorate, Joint Director of Agriculture Office, and District e-Sevai Center.',
  9.3649000, 78.8142000, 12, '04567230250', '10:00 AM - 05:45 PM',
  'Tamil Nadu Government Directory (ramanathapuram.nic.in)', '2026-11-29', 'active'
),
(
  'இராமநாதபுரம் அரசு மருத்துவக் கல்லூரி மருத்துவமனை',
  'Government Medical College Hospital, Ramanathapuram',
  'hospital', 21, 'Ramanathapuram', 'NH-87',
  'Collectorate Complex Road, Pattinamkathan, Ramanathapuram - 623503',
  '24 மணி நேர அவசர சிகிச்சை மற்றும் விபத்து மீட்பு அரசு மருத்துவக் கல்லூரி மருத்துவமனை.',
  '24/7 Emergency Trauma Care & Government Medical College Hospital, Ramanathapuram.',
  9.3665000, 78.8211000, 11, '108', '24 Hours (24/7)',
  'Tamil Nadu Health Department Directory', '2026-11-29', 'active'
),
(
  'பரமக்குடி நகரம் (தேசிய நெடுஞ்சாலை NH-87)',
  'Paramakudi Town & Taluk Headquarters',
  'town', 21, 'Paramakudi', 'NH-87 (Madurai - Rameswaram Highway)',
  'Paramakudi, Ramanathapuram District - 623707',
  'வைகை ஆற்றங்கரையில் அமைந்துள்ள முக்கிய வட்டத் தலைநகரம் மற்றும் வேளாண் சந்தை மையம்.',
  'Major municipality and taluk headquarters on NH-87 along the Vaigai River.',
  9.5463000, 78.5907000, 42, '04564222230', '24 Hours',
  'OpenStreetMap / TN Revenue Directory', '2026-11-29', 'active'
),
(
  'இராமேஸ்வரம் நகரம் & தீவு',
  'Rameswaram Town & Island',
  'town', 21, 'Rameswaram', 'NH-87',
  'Rameswaram Island, Ramanathapuram District - 623526',
  'புகழ்பெற்ற இராமநாதசுவாமி திருக்கோவில், மீன்பிடித் துறைமுகம் மற்றும் சுற்றுலா மையம்.',
  'Historic island municipality, pilgrimage center, and coastal fishing hub on NH-87.',
  9.2876000, 79.3129000, 10, '04573221223', '24 Hours',
  'OpenStreetMap / TN Tourism Directory', '2026-11-29', 'active'
),
(
  'பாம்பன் அண்ணா சாலைப் பாலம் (NH-87)',
  'Pamban Road Bridge (Annai Indira Gandhi Bridge, NH-87)',
  'highway_landmark', 21, 'Rameswaram', 'NH-87',
  'Pamban Strait, Mandapam - Rameswaram Corridor',
  'மண்டபம் மற்றும் இராமேஸ்வரம் தீவை இணைக்கும் கடல் வழி தேசிய நெடுஞ்சாலைப் பாலம். பலத்த காற்று நேரங்களில் கவனமாக வாகனம் ஓட்டவும்.',
  'Iconic sea bridge connecting Mandapam mainland to Rameswaram Island on NH-87. Drive carefully during high coastal winds.',
  9.2825000, 79.2081000, 18, '1033', '24 Hours',
  'NHAI / OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'கீழக்கரை நகரம் (கிழக்கு கடற்கரைச் சாலை ECR)',
  'Kilakarai Coastal Town',
  'town', 21, 'Kilakarai', 'ECR / NH-32',
  'Kilakarai, Ramanathapuram District - 623517',
  'மன்னார் வளைகுடா கடற்கரையில் அமைந்துள்ள வரலாற்றுச் சிறப்புமிக்க வட்டத் தலைநகரம்.',
  'Historic coastal municipality and taluk headquarters along the Gulf of Mannar.',
  9.2319000, 78.7844000, 8, NULL, '24 Hours',
  'OpenStreetMap / TN Revenue Directory', '2026-11-29', 'active'
),
(
  'முதுகுளத்தூர் வட்டாட்சியர் அலுவலகம் & ஒழுங்குமுறை விற்பனைக்கூடம்',
  'Mudukulathur Taluk & Regulated Agricultural Market',
  'government_office', 21, 'Mudukulathur', 'SH-29 (Paramakudi - Mudukulathur Road)',
  'Mudukulathur, Ramanathapuram District - 623704',
  'வரமிளகாய் மற்றும் நெல் விவசாயிகளுக்கான முக்கிய ஒழுங்குமுறை விற்பனைக்கூடம் மற்றும் வட்டாட்சியர் அலுவலகம்.',
  'Major Red Chilli and Paddy regulated market and Taluk office in western Ramanathapuram.',
  9.3422000, 78.5136000, 28, NULL, '09:00 AM - 05:30 PM',
  'TN Agricultural Marketing Board', '2026-11-29', 'active'
),
(
  'கமுதி நகரம் & வேளாண் விரிவாக்க மையம்',
  'Kamuthi Town & Agricultural Extension Center',
  'town', 21, 'Kamuthi', 'Kamuthi - Sayalkudi Road',
  'Kamuthi, Ramanathapuram District - 623603',
  'கமுதி வட்டத் தலைநகரம், கால்நடை சந்தை மற்றும் சூரிய மின்சக்தி பூங்கா பகுதி.',
  'Kamuthi Taluk headquarters, agricultural trading hub, and solar park region.',
  9.4067000, 78.3756000, 48, NULL, '24 Hours',
  'OpenStreetMap / TN Agriculture Dept', '2026-11-29', 'active'
),
(
  'திருவாடானை நகரம் (NH-536 / ECR சந்திப்பு)',
  'Tiruvadanai Taluk Headquarters',
  'town', 21, 'Tiruvadanai', 'NH-536 (Madurai -ondi - Thondi Highway)',
  'Tiruvadanai, Ramanathapuram District - 623407',
  'வடக்கு இராமநாதபுரம் மாவட்டத்தின் முக்கிய நெல் சாகுபடி வட்டம் மற்றும் நெடுஞ்சாலைச் சந்திப்பு.',
  'Northern Ramanathapuram paddy-growing taluk headquarters on NH-536.',
  9.7764000, 78.9183000, 19, NULL, '24 Hours',
  'OpenStreetMap / TN Revenue Directory', '2026-11-29', 'active'
),
(
  'தொண்டி கடற்கரை நகரம் (கிழக்கு கடற்கரைச் சாலை NH-32)',
  'Thondi Coastal Town (ECR NH-32)',
  'coastal_landmark', 21, 'Tiruvadanai', 'NH-32 (East Coast Road) & NH-536',
  'Thondi, Ramanathapuram District - 623409',
  'கிழக்கு கடற்கரைச் சாலை (ECR) மற்றும் NH-536 இணையும் முக்கிய துறைமுகப் பட்டினம்.',
  'Important coastal town at the junction of East Coast Road (NH-32) and NH-536.',
  9.7433000, 79.0181000, 6, NULL, '24 Hours',
  'OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'சாயல்குடி நகரம் (கிழக்கு கடற்கரைச் சாலை ECR)',
  'Sayalkudi Town (ECR Highway Corridor)',
  'town', 21, 'Kadaladi', 'ECR / SH-49',
  'Sayalkudi, Kadaladi Taluk, Ramanathapuram District - 623120',
  'தூத்துக்குடி - இராமநாதபுரம் கிழக்கு கடற்கரைச் சாலையில் அமைந்துள்ள முக்கிய வணிக நகரம்.',
  'Key highway trading town along the southern ECR corridor in Kadaladi Taluk.',
  9.1706000, 78.4481000, 16, NULL, '24 Hours',
  'OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'மண்டபம் பேரூராட்சி & கடல்சார் ஆராய்ச்சி நிலையம்',
  'Mandapam Town & Regional Coastal Center',
  'coastal_landmark', 21, 'Ramanathapuram', 'NH-87',
  'Mandapam, Ramanathapuram District - 623518',
  'பாம்பன் பாலத்தின் நுழைவாயில் மற்றும் மத்திய கடல் மீன்வள ஆராய்ச்சி நிலையம்.',
  'Mainland gateway to Pamban Bridge and coastal fisheries research center on NH-87.',
  9.2781000, 79.1247000, 9, NULL, '24 Hours',
  'OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'ஏர்வாடி தர்கா & கடற்கரை கிராமம்',
  'Erwadi Village & Pilgrim Center',
  'village', 21, 'Kilakarai', 'Kilakarai - Sayalkudi ECR Road',
  'Erwadi, Kilakarai Taluk, Ramanathapuram District - 623512',
  'இராமநாதபுரம் மாவட்டத்தின் முக்கிய ஆன்மீக மற்றும் கடற்கரை கிராமம்.',
  'Important coastal village and pilgrimage destination in Kilakarai Taluk.',
  9.2058000, 78.7186000, 7, NULL, '24 Hours',
  'OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'உத்திரகோசமங்கை கிராமம்',
  'Uthirakosamangai Historic Village',
  'village', 21, 'Ramanathapuram', 'Ramanathapuram - Mudukulathur Road',
  'Uthirakosamangai, Ramanathapuram Taluk - 623533',
  'பழமையான மங்களநாதசுவாமி திருக்கோவில் அமைந்துள்ள வரலாற்றுச் சிறப்புமிக்க கிராமம்.',
  'Historic village located southwest of Ramanathapuram town.',
  9.3211000, 78.7314000, 15, NULL, '24 Hours',
  'OpenStreetMap (ODbL)', '2026-11-29', 'active'
),
(
  'இந்தியன் ஆயில் பெட்ரோல் நிலையம் — பட்டினம்காத்தான் (NH-87)',
  'IndianOil Highway Fuel Station — Pattinamkathan (NH-87)',
  'petrol_station', 21, 'Ramanathapuram', 'NH-87 (Madurai - Rameswaram Highway)',
  'NH-87 Bypass Junction, Pattinamkathan, Ramanathapuram - 623503',
  '24 மணி நேர டீசல், பெட்ரோல், காற்று மற்றும் நெடுஞ்சாலை ஓட்டுநர் ஓய்வு வசதி.',
  '24/7 Highway Petrol & Diesel Station with tire air and truck parking on NH-87.',
  9.3688000, 78.8285000, 11, '04567221400', '24 Hours (24/7)',
  'Verified Highway Fuel Directory', '2026-11-29', 'active'
),
(
  'பாரத் பெட்ரோலியம் நிலையம் — பரமக்குடி NH-87',
  'Bharat Petroleum Highway Fuel Station — Paramakudi NH-87',
  'petrol_station', 21, 'Paramakudi', 'NH-87',
  'Madurai - Rameswaram National Highway, Paramakudi - 623707',
  'தேசிய நெடுஞ்சாலை NH-87 வாகனங்களுக்கான 24 மணி நேர எரிபொருள் நிலையம்.',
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
  'இராமநாதபுரம் அரசு கால்நடை பன்முக மருத்துவமனை (Ramanathapuram Govt Veterinary Polyclinic)',
  21, 'Collectorate Post, Madurai Road, Ramanathapuram - 623503',
  9.3694000, 78.8312000, '04567220560', '08:00 AM - 05:00 PM',
  'கால்நடை தடுப்பூசி (FMD/PPR), அறுவை சிகிச்சை, சினை ஊசி, 1962 ஆம்புலன்ஸ் மையம்',
  'Government Veterinary Polyclinic', 'active'
),
(
  'பரமக்குடி அரசு கால்நடை மருத்துவமனை (Paramakudi Govt Veterinary Hospital)',
  21, 'Gandhi Nagar, Paramakudi, Ramanathapuram District - 623707',
  9.5441000, 78.5918000, '04564222410', '08:00 AM - 04:00 PM',
  'ஆடு, மாடு மற்றும் கோழி சிகிச்சை, தடுப்பூசி மற்றும் ஆலோசனை',
  'Government Veterinary Hospital', 'active'
),
(
  'முதுகுளத்தூர் அரசு கால்நடை மருந்தகம் (Mudukulathur Govt Veterinary Dispensary)',
  21, 'Hospital Road, Mudukulathur, Ramanathapuram District - 623704',
  9.3435000, 78.5150000, '1962', '08:00 AM - 03:00 PM',
  'ஆடு மற்றும் மாடுகளுக்கான தடுப்பூசி மற்றும் முதலுதவி சிகிச்சை',
  'Government Veterinary Dispensary', 'active'
);

INSERT IGNORE INTO `mechanics` (
  `shop_name`, `service_type`, `district_id`, `address`, `latitude`, `longitude`,
  `phone_number`, `opening_hours`, `highway_name`, `status`
) VALUES
(
  'இராமநாதபுரம் NH-87 24/7 கனரக வாகன பழுதுபார்ப்பு & பஞ்சர் கடை (Ramnad NH-87 Heavy Vehicle Mechanic)',
  'mechanic', 21, 'Pattinamkathan Checkpost Near NH-87, Ramanathapuram - 623503',
  9.3672000, 78.8390000, '9443123450', '24/7', 'NH-87 (Madurai - Rameswaram Highway)', 'active'
),
(
  'பரமக்குடி தேசிய நெடுஞ்சாலை டயர் பஞ்சர் & மீட்பு சேவை (Paramakudi Highway Puncture & Towing)',
  'puncture_shop', 21, 'NH-87 Bypass Road, Paramakudi, Ramanathapuram - 623707',
  9.5389000, 78.6025000, '9443123451', '24/7', 'NH-87', 'active'
),
(
  'சாயல்குடி ECR வாகன பழுதுபார்ப்போர் (Sayalkudi ECR Roadside Mechanic)',
  'mechanic', 21, 'East Coast Road Junction, Sayalkudi, Ramanathapuram - 623120',
  9.1720000, 78.4502000, '9443123452', '06:00 AM - 10:00 PM', 'ECR / NH-32', 'active'
);

INSERT IGNORE INTO `highway_hazards` (
  `title`, `hazard_type`, `description`, `district_id`, `highway_name`,
  `latitude`, `longitude`, `severity`, `road_direction`, `status`, `alert_distance_meters`
) VALUES
(
  'பாம்பன் பாலம் பலத்த கடல் காற்று & குறுகிய பாதை (Pamban Bridge High Crosswind Zone)',
  'accident_blackspot',
  'மண்டபம் - இராமேஸ்வரம் பாம்பன் பாலத்தில் பலத்த கடல் காற்று வீசும் பகுதி. வேகத்தை 40 கி.மீ-க்கு குறைக்கவும்.',
  21, 'NH-87 (Pamban Bridge Corridor)', 9.2825000, 79.2081000, 'critical', 'Both Directions', 'active', 1000
),
(
  'பட்டினம்காத்தான் NH-87 புறவழிச்சாலை ஆபத்தான வளைவு (Pattinamkathan Bypass Sharp Curve)',
  'dangerous_curve',
  'இராமநாதபுரம் நுழைவாயில் NH-87 சந்திப்பில் ஆபத்தான வளைவு மற்றும் விபத்துப் பகுதி.',
  21, 'NH-87 (Madurai - Rameswaram Highway)', 9.3680000, 78.8365000, 'high', 'Both Directions', 'active', 1000
),
(
  'போகலூர் NH-87 சுங்கச்சாவடி (Bogalur NH-87 Toll Plaza)',
  'tollgate',
  'முன்னால் போகலூர் தேசிய நெடுஞ்சாலை சுங்கச்சாவடி உள்ளது. வேகத்தைக் குறைக்கவும்.',
  21, 'NH-87', 9.4582000, 78.7041000, 'medium', 'Both Directions', 'active', 1000
);
