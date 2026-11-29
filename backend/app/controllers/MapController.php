<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AdminAuthMiddleware;
use App\Middleware\AuthMiddleware;
use App\Services\AuditLogger;
use App\Services\Response;
use App\Services\Validator;
use PDO;

/**
 * MapController powers Phase 8 — 3D Ramanathapuram District Map & Location-Based Features:
 *
 * Mobile / Public Endpoints:
 * - GET /api/map/ramanathapuram (Verified boundary metadata, layer settings, landmarks,
 *   hospitals, veterinary hospitals, mechanics, petrol stations, road hazards, accident
 *   blackspots, government offices, and privacy-safe approved livestock marketplace locations)
 * - GET /api/map/ramanathapuram/boundary (Serves the verified OpenStreetMap Ramanathapuram
 *   District administrative boundary GeoJSON)
 * - GET /api/map/ramanathapuram/search (Searches verified local database records + OpenStreetMap
 *   Nominatim geocoding bounded to Ramanathapuram District in Tamil and English)
 * - POST /api/map/reports (Authenticated users submit new road hazard reports or map location
 *   corrections; saved as `pending` for admin moderation and never published automatically)
 *
 * Admin Portal Endpoints:
 * - GET /api/admin/map/landmarks
 * - POST /api/admin/map/landmarks
 * - GET /api/admin/map/landmarks/{id}
 * - PUT /api/admin/map/landmarks/{id}
 * - DELETE /api/admin/map/landmarks/{id}
 * - GET /api/admin/map/layers
 * - PUT /api/admin/map/layers/{id}
 * - POST /api/admin/reports/{id}/approve-map-report
 */
final class MapController
{
    public const RAMANATHAPURAM_DISTRICT_ID = 21;

    /**
     * Bounding box of Ramanathapuram District, Tamil Nadu (lon_min, lat_min, lon_max, lat_max).
     */
    public const RAMNAD_BBOX = [
        'min_lat' => 9.0500,
        'max_lat' => 9.9500,
        'min_lon' => 78.1500,
        'max_lon' => 79.5000,
        'center_lat' => 9.3649,
        'center_lon' => 78.8395,
    ];

    public const ALLOWED_CATEGORIES = [
        'town',
        'village',
        'hospital',
        'veterinary_hospital',
        'mechanic',
        'petrol_station',
        'government_office',
        'highway_landmark',
        'coastal_landmark',
        'other',
    ];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/map/ramanathapuram
     * Aggregates all verified Ramanathapuram District map markers across categories,
     * active layer configurations, data source attribution, and last-updated timestamps.
     */
    public function districtOverview(): never
    {
        $districtId = self::RAMANATHAPURAM_DISTRICT_ID;

        // 1. Load Admin-configured Map Layer Settings & Attribution
        $layerStmt = $this->db->query('SELECT * FROM map_layer_settings ORDER BY id ASC');
        $layerRows = $layerStmt !== false ? $layerStmt->fetchAll() : [];
        $layers = [];
        foreach ($layerRows as $lr) {
            $layers[$lr['layer_key']] = [
                'id' => (int) $lr['id'],
                'layer_key' => (string) $lr['layer_key'],
                'layer_name_ta' => (string) $lr['layer_name_ta'],
                'layer_name_en' => (string) $lr['layer_name_en'],
                'is_enabled' => ((int) $lr['is_enabled'] === 1),
                'data_source_name' => (string) $lr['data_source_name'],
                'attribution_text' => (string) $lr['attribution_text'],
                'license_name' => (string) $lr['license_name'],
                'updated_at' => (string) $lr['updated_at'],
            ];
        }

        $markers = [];

        // 2. Map Landmarks (`map_landmarks`: towns, villages, hospitals, petrol stations, govt offices, landmarks)
        $lmStmt = $this->db->prepare(
            "SELECT * FROM map_landmarks WHERE district_id = :did AND status = 'active' ORDER BY category ASC, id ASC"
        );
        $lmStmt->execute([':did' => $districtId]);
        foreach ($lmStmt->fetchAll() as $lm) {
            $cat = (string) $lm['category'];
            $markers[] = [
                'marker_uid' => 'landmark_' . $lm['id'],
                'record_id' => (int) $lm['id'],
                'source_table' => 'map_landmarks',
                'category' => $cat,
                'title_ta' => (string) $lm['title_ta'],
                'title_en' => (string) $lm['title_en'],
                'subtitle_ta' => (string) ($lm['taluk_name'] ?? 'இராமநாதபுரம்'),
                'subtitle_en' => (string) ($lm['taluk_name'] ?? 'Ramanathapuram'),
                'road_name' => (string) ($lm['road_name'] ?? ''),
                'address' => (string) ($lm['address'] ?? ''),
                'description_ta' => (string) ($lm['description_ta'] ?? ''),
                'description_en' => (string) ($lm['description_en'] ?? ''),
                'latitude' => (float) $lm['latitude'],
                'longitude' => (float) $lm['longitude'],
                'elevation_meters' => (int) ($lm['elevation_meters'] ?? 10),
                'contact_phone' => (string) ($lm['contact_phone'] ?? ''),
                'opening_hours' => (string) ($lm['opening_hours'] ?? ''),
                'source_name' => (string) $lm['source_name'],
                'last_verified_date' => (string) $lm['last_verified_date'],
                'updated_at' => (string) $lm['updated_at'],
            ];
        }

        // 3. Verified Veterinary Hospitals (`veterinary_hospitals`)
        $vhStmt = $this->db->prepare(
            "SELECT * FROM veterinary_hospitals WHERE district_id = :did AND status = 'active' ORDER BY id ASC"
        );
        $vhStmt->execute([':did' => $districtId]);
        foreach ($vhStmt->fetchAll() as $vh) {
            $markers[] = [
                'marker_uid' => 'vet_hospital_' . $vh['id'],
                'record_id' => (int) $vh['id'],
                'source_table' => 'veterinary_hospitals',
                'category' => 'veterinary_hospital',
                'title_ta' => (string) $vh['hospital_name'],
                'title_en' => (string) $vh['hospital_name'],
                'subtitle_ta' => (string) $vh['hospital_type'],
                'subtitle_en' => (string) $vh['hospital_type'],
                'road_name' => '',
                'address' => (string) $vh['address'],
                'description_ta' => (string) ($vh['services'] ?? 'அரசு கால்நடை மருத்துவ சேவை'),
                'description_en' => (string) ($vh['services'] ?? 'Government Veterinary Care Services'),
                'latitude' => (float) $vh['latitude'],
                'longitude' => (float) $vh['longitude'],
                'elevation_meters' => 12,
                'contact_phone' => (string) $vh['phone_number'],
                'opening_hours' => (string) $vh['opening_hours'],
                'source_name' => 'Tamil Nadu Animal Husbandry Department Directory',
                'last_verified_date' => substr((string) $vh['updated_at'], 0, 10),
                'updated_at' => (string) $vh['updated_at'],
            ];
        }

        // 4. Verified Mechanics, Puncture Shops & Fuel Stations (`mechanics`)
        $mcStmt = $this->db->prepare(
            "SELECT * FROM mechanics WHERE district_id = :did AND status = 'active' ORDER BY id ASC"
        );
        $mcStmt->execute([':did' => $districtId]);
        foreach ($mcStmt->fetchAll() as $mc) {
            $sType = (string) $mc['service_type'];
            $cat = ($sType === 'fuel_station') ? 'petrol_station' : 'mechanic';
            $markers[] = [
                'marker_uid' => 'mechanic_' . $mc['id'],
                'record_id' => (int) $mc['id'],
                'source_table' => 'mechanics',
                'category' => $cat,
                'title_ta' => (string) $mc['shop_name'],
                'title_en' => (string) $mc['shop_name'],
                'subtitle_ta' => $sType === 'puncture_shop' ? 'பஞ்சர் கடை' : 'வாகன பழுதுபார்ப்போர்',
                'subtitle_en' => ucfirst(str_replace('_', ' ', $sType)),
                'road_name' => (string) ($mc['highway_name'] ?? ''),
                'address' => (string) $mc['address'],
                'description_ta' => 'நெடுஞ்சாலை வாகன உதவி மற்றும் பழுதுபார்ப்பு (' . ($mc['opening_hours'] ?? '') . ')',
                'description_en' => 'Roadside vehicle repair & assistance (' . ($mc['opening_hours'] ?? '') . ')',
                'latitude' => (float) $mc['latitude'],
                'longitude' => (float) $mc['longitude'],
                'elevation_meters' => 12,
                'contact_phone' => (string) $mc['phone_number'],
                'opening_hours' => (string) $mc['opening_hours'],
                'source_name' => 'Ungalin Nanban Verified Roadside Directory',
                'last_verified_date' => substr((string) $mc['updated_at'], 0, 10),
                'updated_at' => (string) $mc['updated_at'],
            ];
        }

        // 5. Phase 4 Verified Road Safety Hazards & Accident Blackspots (`highway_hazards`)
        $hzStmt = $this->db->prepare(
            "SELECT * FROM highway_hazards
             WHERE district_id = :did
               AND status = 'active'
               AND (start_date IS NULL OR start_date <= CURDATE())
               AND (end_date IS NULL OR end_date >= CURDATE())
             ORDER BY id ASC"
        );
        $hzStmt->execute([':did' => $districtId]);
        foreach ($hzStmt->fetchAll() as $hz) {
            $hType = (string) $hz['hazard_type'];
            $cat = ($hType === 'accident_blackspot') ? 'accident_blackspot' : 'road_hazard';
            $markers[] = [
                'marker_uid' => 'hazard_' . $hz['id'],
                'record_id' => (int) $hz['id'],
                'source_table' => 'highway_hazards',
                'category' => $cat,
                'hazard_type' => $hType,
                'severity' => (string) $hz['severity'],
                'alert_distance_meters' => (int) $hz['alert_distance_meters'],
                'title_ta' => (string) $hz['title'],
                'title_en' => (string) $hz['title'],
                'subtitle_ta' => 'நெடுஞ்சாலை அபாயம் (' . strtoupper((string) $hz['severity']) . ')',
                'subtitle_en' => ucwords(str_replace('_', ' ', $hType)) . ' (' . strtoupper((string) $hz['severity']) . ')',
                'road_name' => (string) $hz['highway_name'],
                'address' => (string) $hz['highway_name'] . ' (' . $hz['road_direction'] . ')',
                'description_ta' => (string) ($hz['description'] ?? ''),
                'description_en' => (string) ($hz['description'] ?? ''),
                'latitude' => (float) $hz['latitude'],
                'longitude' => (float) $hz['longitude'],
                'elevation_meters' => 14,
                'contact_phone' => '1033',
                'opening_hours' => 'Active Road Safety Advisory',
                'source_name' => 'Ungalin Nanban Verified Highway Safety Database',
                'last_verified_date' => substr((string) $hz['updated_at'], 0, 10),
                'updated_at' => (string) $hz['updated_at'],
            ];
        }

        // 6. Approved Livestock Marketplace Locations (`marketplace_listings`)
        //    Privacy rule: Only display approved listings at town/district level; never expose private user account data.
        $mpStmt = $this->db->prepare(
            "SELECT id, title, animal_type, breed, price, location_address, created_at, updated_at
             FROM marketplace_listings
             WHERE district_id = :did AND approval_status = 'approved'
             ORDER BY id DESC
             LIMIT 15"
        );
        $mpStmt->execute([':did' => $districtId]);
        foreach ($mpStmt->fetchAll() as $idx => $mp) {
            // Place at approximate town center in Ramanathapuram without exposing exact private home GPS
            $offsetLat = 9.3649 + (($idx % 5) - 2) * 0.008;
            $offsetLon = 78.8395 + (($idx % 3) - 1) * 0.008;
            $markers[] = [
                'marker_uid' => 'marketplace_' . $mp['id'],
                'record_id' => (int) $mp['id'],
                'source_table' => 'marketplace_listings',
                'category' => 'marketplace_location',
                'title_ta' => (string) $mp['title'] . ' (₹' . number_format((float) $mp['price']) . ')',
                'title_en' => (string) $mp['title'] . ' (₹' . number_format((float) $mp['price']) . ')',
                'subtitle_ta' => 'அங்கீகரிக்கப்பட்ட கால்நடை சந்தை (' . strtoupper((string) $mp['animal_type']) . ')',
                'subtitle_en' => 'Approved Livestock Listing (' . strtoupper((string) $mp['animal_type']) . ')',
                'road_name' => '',
                'address' => (string) ($mp['location_address'] ?: 'இராமநாதபுரம் மாவட்டம்'),
                'description_ta' => 'பகுதி: ' . ($mp['location_address'] ?: 'இராமநாதபுரம்') . ' (விற்பனையாளர் தனியுரிமை பாதுகாக்கப்பட்டது)',
                'description_en' => 'Locality: ' . ($mp['location_address'] ?: 'Ramanathapuram') . ' (Approximate town marker; seller privacy protected)',
                'latitude' => round($offsetLat, 5),
                'longitude' => round($offsetLon, 5),
                'elevation_meters' => 10,
                'contact_phone' => '',
                'opening_hours' => '',
                'source_name' => 'Ungalin Nanban Approved Marketplace',
                'last_verified_date' => substr((string) $mp['updated_at'], 0, 10),
                'updated_at' => (string) $mp['updated_at'],
            ];
        }

        Response::success('Ramanathapuram 3D District Map data retrieved.', [
            'district' => [
                'district_id' => self::RAMANATHAPURAM_DISTRICT_ID,
                'district_code' => 'TN-RMD',
                'name_ta' => 'இராமநாதபுரம் மாவட்டம்',
                'name_en' => 'Ramanathapuram District, Tamil Nadu, India',
                'center' => [
                    'latitude' => self::RAMNAD_BBOX['center_lat'],
                    'longitude' => self::RAMNAD_BBOX['center_lon'],
                ],
                'bounds' => self::RAMNAD_BBOX,
                'boundary_geojson_url' => '/api/map/ramanathapuram/boundary',
            ],
            'layers' => $layers,
            'markers' => $markers,
            'counts' => [
                'total_markers' => count($markers),
            ],
            'distance_disclaimer_ta' => 'குறிப்பு: வரைபடத்தில் காட்டப்படும் தூரம் நேர்க்கோட்டுத் தூரம் (Straight-line distance) மட்டுமே; சாலை வழிப் பயணத் தூரம் வளைவுகள் மற்றும் பாலங்களைப் பொறுத்து மாறுபடும்.',
            'distance_disclaimer_en' => 'Note: Straight-line distance is not road-route distance. Actual driving distance along highways and bridges will vary.',
            'attribution' => [
                'map_library' => 'MapLibre GL JS (BSD-3-Clause Open Source License)',
                'boundary_data' => '© OpenStreetMap contributors (ODbL 1.0) — Relation #1819773',
                'basemap_tiles' => '© OpenStreetMap contributors & CARTO Basemaps',
                'terrain_dem' => 'AWS Open Data / Mapzen Terrarium Elevation Tiles (SRTM / Public Domain)',
            ],
            'server_timestamp' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * GET /api/map/ramanathapuram/boundary
     * Serves the verified OpenStreetMap Ramanathapuram District boundary GeoJSON file.
     */
    public function boundaryGeoJson(): never
    {
        $geojsonPath = dirname(__DIR__, 2) . '/public/data/ramanathapuram_boundary.geojson';
        if (!is_file($geojsonPath)) {
            Response::error('Verified Ramanathapuram district boundary GeoJSON file is missing on server.', 404);
        }

        $raw = file_get_contents($geojsonPath);
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            Response::error('Corrupted district boundary GeoJSON dataset.', 500);
        }

        Response::success('Verified Ramanathapuram district boundary retrieved.', $decoded);
    }

    /**
     * GET /api/map/ramanathapuram/search?q=...&category=...
     * Searches verified Ramanathapuram database markers (towns, villages, roads, hospitals,
     * veterinary hospitals, mechanics, petrol stations, public places) in Tamil and English,
     * and augments with OpenStreetMap Nominatim geocoding bounded to Ramanathapuram District.
     */
    public function search(): never
    {
        $q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        $categoryFilter = isset($_GET['category']) && is_string($_GET['category']) ? trim($_GET['category']) : '';

        if ($q === '' && $categoryFilter === '') {
            Response::error('தேடுவதற்கு ஊர், சாலை அல்லது இடத்தின் பெயரை உள்ளிடவும். (Please enter a place name or select a category to search.)', 422);
        }

        $results = [];
        $like = '%' . $q . '%';
        $did = self::RAMANATHAPURAM_DISTRICT_ID;

        // 1. Search verified `map_landmarks`
        $lmSql = "SELECT * FROM map_landmarks
                  WHERE district_id = :did
                    AND status = 'active'
                    AND (:q_empty = 1 OR title_ta LIKE :s1 OR title_en LIKE :s2 OR taluk_name LIKE :s3 OR road_name LIKE :s4 OR address LIKE :s5 OR description_ta LIKE :s6 OR description_en LIKE :s7)
                  ORDER BY id ASC
                  LIMIT 25";
        $lmStmt = $this->db->prepare($lmSql);
        $lmStmt->execute([
            ':did' => $did,
            ':q_empty' => ($q === '') ? 1 : 0,
            ':s1' => $like,
            ':s2' => $like,
            ':s3' => $like,
            ':s4' => $like,
            ':s5' => $like,
            ':s6' => $like,
            ':s7' => $like,
        ]);
        foreach ($lmStmt->fetchAll() as $row) {
            if ($categoryFilter !== '' && $row['category'] !== $categoryFilter) {
                continue;
            }
            $results[] = [
                'result_id' => 'landmark_' . $row['id'],
                'category' => (string) $row['category'],
                'title_ta' => (string) $row['title_ta'],
                'title_en' => (string) $row['title_en'],
                'address' => (string) ($row['address'] ?: $row['taluk_name']),
                'road_name' => (string) ($row['road_name'] ?? ''),
                'latitude' => (float) $row['latitude'],
                'longitude' => (float) $row['longitude'],
                'contact_phone' => (string) ($row['contact_phone'] ?? ''),
                'source' => 'Verified Ungalin Nanban Database',
            ];
        }

        // 2. Search verified `veterinary_hospitals` in Ramanathapuram
        if ($categoryFilter === '' || $categoryFilter === 'veterinary_hospital' || $categoryFilter === 'hospital') {
            $vhStmt = $this->db->prepare(
                "SELECT * FROM veterinary_hospitals
                 WHERE district_id = :did AND status = 'active'
                   AND (:q_empty = 1 OR hospital_name LIKE :s1 OR address LIKE :s2 OR services LIKE :s3)"
            );
            $vhStmt->execute([
                ':did' => $did,
                ':q_empty' => ($q === '') ? 1 : 0,
                ':s1' => $like,
                ':s2' => $like,
                ':s3' => $like,
            ]);
            foreach ($vhStmt->fetchAll() as $vh) {
                $results[] = [
                    'result_id' => 'vet_hospital_' . $vh['id'],
                    'category' => 'veterinary_hospital',
                    'title_ta' => (string) $vh['hospital_name'],
                    'title_en' => (string) $vh['hospital_name'],
                    'address' => (string) $vh['address'],
                    'road_name' => '',
                    'latitude' => (float) $vh['latitude'],
                    'longitude' => (float) $vh['longitude'],
                    'contact_phone' => (string) $vh['phone_number'],
                    'source' => 'Verified Veterinary Hospital Directory',
                ];
            }
        }

        // 3. Search verified `mechanics` in Ramanathapuram
        if ($categoryFilter === '' || $categoryFilter === 'mechanic' || $categoryFilter === 'petrol_station') {
            $mcStmt = $this->db->prepare(
                "SELECT * FROM mechanics
                 WHERE district_id = :did AND status = 'active'
                   AND (:q_empty = 1 OR shop_name LIKE :s1 OR address LIKE :s2 OR highway_name LIKE :s3)"
            );
            $mcStmt->execute([
                ':did' => $did,
                ':q_empty' => ($q === '') ? 1 : 0,
                ':s1' => $like,
                ':s2' => $like,
                ':s3' => $like,
            ]);
            foreach ($mcStmt->fetchAll() as $mc) {
                $results[] = [
                    'result_id' => 'mechanic_' . $mc['id'],
                    'category' => ($mc['service_type'] === 'fuel_station') ? 'petrol_station' : 'mechanic',
                    'title_ta' => (string) $mc['shop_name'],
                    'title_en' => (string) $mc['shop_name'],
                    'address' => (string) $mc['address'],
                    'road_name' => (string) ($mc['highway_name'] ?? ''),
                    'latitude' => (float) $mc['latitude'],
                    'longitude' => (float) $mc['longitude'],
                    'contact_phone' => (string) $mc['phone_number'],
                    'source' => 'Verified Roadside Services Directory',
                ];
            }
        }

        // 4. Search verified `highway_hazards` in Ramanathapuram
        if ($categoryFilter === '' || $categoryFilter === 'road_hazard' || $categoryFilter === 'accident_blackspot') {
            $hzStmt = $this->db->prepare(
                "SELECT * FROM highway_hazards
                 WHERE district_id = :did AND status = 'active'
                   AND (:q_empty = 1 OR title LIKE :s1 OR highway_name LIKE :s2 OR description LIKE :s3)"
            );
            $hzStmt->execute([
                ':did' => $did,
                ':q_empty' => ($q === '') ? 1 : 0,
                ':s1' => $like,
                ':s2' => $like,
                ':s3' => $like,
            ]);
            foreach ($hzStmt->fetchAll() as $hz) {
                $results[] = [
                    'result_id' => 'hazard_' . $hz['id'],
                    'category' => ($hz['hazard_type'] === 'accident_blackspot') ? 'accident_blackspot' : 'road_hazard',
                    'title_ta' => (string) $hz['title'],
                    'title_en' => (string) $hz['title'],
                    'address' => (string) $hz['highway_name'],
                    'road_name' => (string) $hz['highway_name'],
                    'latitude' => (float) $hz['latitude'],
                    'longitude' => (float) $hz['longitude'],
                    'contact_phone' => '1033',
                    'source' => 'Verified Highway Safety Database',
                ];
            }
        }

        // 5. If user typed a specific place query, also query OpenStreetMap Nominatim bounded to Ramanathapuram District
        if ($q !== '' && mb_strlen($q, 'UTF-8') >= 2 && count($results) < 10) {
            $osmMatches = $this->searchOpenStreetMapNominatim($q);
            foreach ($osmMatches as $osm) {
                $results[] = $osm;
            }
        }

        Response::success('Ramanathapuram map search completed.', [
            'query' => $q,
            'count' => count($results),
            'items' => $results,
        ]);
    }

    /**
     * POST /api/map/reports
     * Allows authenticated users to report a new highway hazard or submit a map location correction.
     * Saved in `user_reports` with `status = 'pending'` awaiting admin review.
     * Never published automatically to public map markers.
     */
    public function submitReport(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $body = Validator::getJsonBody();
        $reportType = isset($body['report_type']) && in_array($body['report_type'], [
            'new_highway_hazard',
            'incorrect_highway_hazard',
            'map_location_correction',
            'incorrect_hospital_info',
            'incorrect_mechanic_info',
        ], true)
            ? (string) $body['report_type']
            : 'new_highway_hazard';

        $reportTitle = isset($body['report_title']) ? Validator::sanitizeString((string) $body['report_title'], 180) : '';
        $hazardSubtype = isset($body['hazard_subtype']) ? Validator::sanitizeString((string) $body['hazard_subtype'], 60) : 'other';
        $roadName = isset($body['road_name']) ? Validator::sanitizeString((string) $body['road_name'], 150) : '';
        $description = isset($body['description']) ? Validator::sanitizeString((string) $body['description'], 2000) : '';
        $latitude = $body['latitude'] ?? null;
        $longitude = $body['longitude'] ?? null;
        $relatedRecordId = !empty($body['related_record_id']) && is_numeric($body['related_record_id'])
            ? (int) $body['related_record_id']
            : null;

        $errors = [];
        if ($reportTitle === '') {
            $errors['report_title'] = 'Title or place name is required.';
        }
        if ($description === '') {
            $errors['description'] = 'Please enter details of the road hazard or map correction.';
        }
        if (!Validator::validateLatitude($latitude) || !Validator::validateLongitude($longitude)) {
            $errors['coordinates'] = 'Valid map coordinates (latitude and longitude) are required.';
        }

        if ($errors !== []) {
            Response::error('தயவுசெய்து அனைத்து விவரங்களையும் சரியாக உள்ளிடவும். (Please fix the report validation errors.)', 422, $errors);
        }

        $sql = "INSERT INTO user_reports (
                    report_type,
                    report_title,
                    hazard_subtype,
                    road_name,
                    description,
                    user_id,
                    related_record_id,
                    district_id,
                    latitude,
                    longitude,
                    status
                ) VALUES (
                    :report_type,
                    :report_title,
                    :hazard_subtype,
                    :road_name,
                    :description,
                    :user_id,
                    :related_record_id,
                    :district_id,
                    :latitude,
                    :longitude,
                    'pending'
                )";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':report_type' => $reportType,
            ':report_title' => $reportTitle,
            ':hazard_subtype' => $hazardSubtype,
            ':road_name' => $roadName !== '' ? $roadName : null,
            ':description' => $description,
            ':user_id' => $userId,
            ':related_record_id' => $relatedRecordId,
            ':district_id' => self::RAMANATHAPURAM_DISTRICT_ID,
            ':latitude' => round((float) $latitude, 7),
            ':longitude' => round((float) $longitude, 7),
        ]);

        $newId = (int) $this->db->lastInsertId();

        AuditLogger::logUserAction($userId, 'submit_map_report', 'user_reports', $newId, [
            'report_type' => $reportType,
            'report_title' => $reportTitle,
            'status' => 'pending',
        ]);

        Response::success(
            'உங்கள் வரைபடத் தகவல் / சாலை அபாயப் புகார் நிர்வாகி சரிபார்ப்பிற்காக அனுப்பப்பட்டுள்ளது. ஒப்புதலுக்குப் பின் வரைபடத்தில் வெளியிடப்படும். (Your report has been submitted for admin review and will appear on the map once verified.)',
            [
                'report_id' => $newId,
                'status' => 'pending',
            ],
            201
        );
    }

    // =========================================================================
    // Admin Panel CRUD for Map Landmarks, Map Layers & Report Approval
    // =========================================================================

    /**
     * GET /api/admin/map/landmarks
     */
    public function adminListLandmarks(): never
    {
        AdminAuthMiddleware::requirePermission('map_landmarks', 'view');
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(m.title_ta LIKE :s1 OR m.title_en LIKE :s2 OR m.taluk_name LIKE :s3 OR m.road_name LIKE :s4)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
        }

        if (!empty($_GET['category']) && is_string($_GET['category']) && in_array($_GET['category'], self::ALLOWED_CATEGORIES, true)) {
            $where[] = 'm.category = :category';
            $params[':category'] = $_GET['category'];
        }

        if (!empty($_GET['status']) && is_string($_GET['status']) && in_array($_GET['status'], ['active', 'inactive'], true)) {
            $where[] = 'm.status = :status';
            $params[':status'] = $_GET['status'];
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM map_landmarks m {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT m.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM map_landmarks m
                INNER JOIN districts d ON d.id = m.district_id
                {$whereClause}
                ORDER BY m.updated_at DESC, m.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        $layerStmt = $this->db->query('SELECT * FROM map_layer_settings ORDER BY id ASC');
        $layers = $layerStmt !== false ? $layerStmt->fetchAll() : [];

        Response::success('Map landmarks retrieved.', [
            'items' => $stmt->fetchAll(),
            'layers' => $layers,
            'pagination' => [
                'page' => $pagination['page'],
                'limit' => $pagination['limit'],
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $pagination['limit'])),
            ],
        ]);
    }

    /**
     * GET /api/admin/map/landmarks/{id}
     */
    public function adminShowLandmark(int $id): never
    {
        AdminAuthMiddleware::requirePermission('map_landmarks', 'view');
        $row = $this->findLandmarkById($id);
        if ($row === null) {
            Response::error('Map landmark not found.', 404);
        }
        Response::success('Map landmark retrieved.', ['landmark' => $row]);
    }

    /**
     * POST /api/admin/map/landmarks
     */
    public function adminStoreLandmark(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('map_landmarks', 'create');
        $body = Validator::getJsonBody();
        $validated = $this->validateLandmarkPayload($body);

        $sql = 'INSERT INTO map_landmarks (
                    title_ta,
                    title_en,
                    category,
                    district_id,
                    taluk_name,
                    road_name,
                    address,
                    description_ta,
                    description_en,
                    latitude,
                    longitude,
                    elevation_meters,
                    contact_phone,
                    opening_hours,
                    source_name,
                    last_verified_date,
                    status,
                    created_by,
                    updated_by
                ) VALUES (
                    :title_ta,
                    :title_en,
                    :category,
                    :district_id,
                    :taluk_name,
                    :road_name,
                    :address,
                    :description_ta,
                    :description_en,
                    :latitude,
                    :longitude,
                    :elevation_meters,
                    :contact_phone,
                    :opening_hours,
                    :source_name,
                    :last_verified_date,
                    :status,
                    :created_by,
                    :updated_by
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':title_ta' => $validated['title_ta'],
            ':title_en' => $validated['title_en'],
            ':category' => $validated['category'],
            ':district_id' => $validated['district_id'],
            ':taluk_name' => $validated['taluk_name'],
            ':road_name' => $validated['road_name'],
            ':address' => $validated['address'],
            ':description_ta' => $validated['description_ta'],
            ':description_en' => $validated['description_en'],
            ':latitude' => $validated['latitude'],
            ':longitude' => $validated['longitude'],
            ':elevation_meters' => $validated['elevation_meters'],
            ':contact_phone' => $validated['contact_phone'],
            ':opening_hours' => $validated['opening_hours'],
            ':source_name' => $validated['source_name'],
            ':last_verified_date' => $validated['last_verified_date'],
            ':status' => $validated['status'],
            ':created_by' => (int) $admin['id'],
            ':updated_by' => (int) $admin['id'],
        ]);

        $newId = (int) $this->db->lastInsertId();
        AuditLogger::logAdminAction((int) $admin['id'], 'create_record', 'map_landmarks', $newId, [
            'title_en' => $validated['title_en'],
            'category' => $validated['category'],
        ]);

        Response::success('Map landmark created successfully.', [
            'landmark' => $this->findLandmarkById($newId),
        ], 201);
    }

    /**
     * PUT /api/admin/map/landmarks/{id}
     */
    public function adminUpdateLandmark(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('map_landmarks', 'edit');
        $existing = $this->findLandmarkById($id);
        if ($existing === null) {
            Response::error('Map landmark not found.', 404);
        }

        $body = Validator::getJsonBody();
        $merged = array_merge($existing, $body);
        $validated = $this->validateLandmarkPayload($merged);

        $sql = 'UPDATE map_landmarks
                SET title_ta = :title_ta,
                    title_en = :title_en,
                    category = :category,
                    district_id = :district_id,
                    taluk_name = :taluk_name,
                    road_name = :road_name,
                    address = :address,
                    description_ta = :description_ta,
                    description_en = :description_en,
                    latitude = :latitude,
                    longitude = :longitude,
                    elevation_meters = :elevation_meters,
                    contact_phone = :contact_phone,
                    opening_hours = :opening_hours,
                    source_name = :source_name,
                    last_verified_date = :last_verified_date,
                    status = :status,
                    updated_by = :updated_by
                WHERE id = :id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':title_ta' => $validated['title_ta'],
            ':title_en' => $validated['title_en'],
            ':category' => $validated['category'],
            ':district_id' => $validated['district_id'],
            ':taluk_name' => $validated['taluk_name'],
            ':road_name' => $validated['road_name'],
            ':address' => $validated['address'],
            ':description_ta' => $validated['description_ta'],
            ':description_en' => $validated['description_en'],
            ':latitude' => $validated['latitude'],
            ':longitude' => $validated['longitude'],
            ':elevation_meters' => $validated['elevation_meters'],
            ':contact_phone' => $validated['contact_phone'],
            ':opening_hours' => $validated['opening_hours'],
            ':source_name' => $validated['source_name'],
            ':last_verified_date' => $validated['last_verified_date'],
            ':status' => $validated['status'],
            ':updated_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction((int) $admin['id'], 'update_record', 'map_landmarks', $id, [
            'title_en' => $validated['title_en'],
            'status' => $validated['status'],
        ]);

        Response::success('Map landmark updated successfully.', [
            'landmark' => $this->findLandmarkById($id),
        ]);
    }

    /**
     * DELETE /api/admin/map/landmarks/{id}
     */
    public function adminDestroyLandmark(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('map_landmarks', 'delete');
        $existing = $this->findLandmarkById($id);
        if ($existing === null) {
            Response::error('Map landmark not found.', 404);
        }

        $this->db->prepare('DELETE FROM map_landmarks WHERE id = :id')->execute([':id' => $id]);

        AuditLogger::logAdminAction((int) $admin['id'], 'delete_record', 'map_landmarks', $id, [
            'title_en' => $existing['title_en'],
        ]);

        Response::success('Map landmark deleted successfully.');
    }

    /**
     * GET /api/admin/map/layers
     */
    public function adminListLayers(): never
    {
        AdminAuthMiddleware::requirePermission('map_landmarks', 'view');
        $stmt = $this->db->query('SELECT * FROM map_layer_settings ORDER BY id ASC');
        Response::success('Map layers retrieved.', [
            'items' => $stmt !== false ? $stmt->fetchAll() : [],
        ]);
    }

    /**
     * PUT /api/admin/map/layers/{id}
     * Allows admin to enable/disable a map layer or update its data source / attribution information.
     */
    public function adminUpdateLayer(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('map_landmarks', 'edit');
        $stmt = $this->db->prepare('SELECT * FROM map_layer_settings WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $existing = $stmt->fetch();
        if ($existing === false) {
            Response::error('Map layer setting not found.', 404);
        }

        $body = Validator::getJsonBody();
        $isEnabled = isset($body['is_enabled']) ? ((int) $body['is_enabled'] === 1 ? 1 : 0) : (int) $existing['is_enabled'];
        $sourceName = isset($body['data_source_name']) && trim((string) $body['data_source_name']) !== ''
            ? Validator::sanitizeString((string) $body['data_source_name'], 220)
            : (string) $existing['data_source_name'];
        $attribution = isset($body['attribution_text']) && trim((string) $body['attribution_text']) !== ''
            ? Validator::sanitizeString((string) $body['attribution_text'], 255)
            : (string) $existing['attribution_text'];

        $upd = $this->db->prepare(
            'UPDATE map_layer_settings
             SET is_enabled = :en,
                 data_source_name = :src,
                 attribution_text = :attr,
                 updated_by = :ub
             WHERE id = :id'
        );
        $upd->execute([
            ':en' => $isEnabled,
            ':src' => $sourceName,
            ':attr' => $attribution,
            ':ub' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction((int) $admin['id'], 'update_map_layer', 'map_landmarks', $id, [
            'layer_key' => $existing['layer_key'],
            'is_enabled' => $isEnabled,
            'data_source_name' => $sourceName,
        ]);

        $stmt->execute([':id' => $id]);
        Response::success('Map layer setting updated.', [
            'layer' => $stmt->fetch(),
        ]);
    }

    /**
     * POST /api/admin/reports/{id}/approve-map-report
     * Approves a user-submitted `new_highway_hazard` or `map_location_correction` report,
     * publishing it into `highway_hazards` or `map_landmarks` and marking the report `resolved`.
     */
    public function adminApproveMapReport(int $reportId): never
    {
        $admin = AdminAuthMiddleware::requirePermission('user_reports', 'edit');

        $stmt = $this->db->prepare('SELECT * FROM user_reports WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $reportId]);
        $report = $stmt->fetch();
        if ($report === false) {
            Response::error('User report not found.', 404);
        }

        $lat = $report['latitude'] !== null ? (float) $report['latitude'] : self::RAMNAD_BBOX['center_lat'];
        $lon = $report['longitude'] !== null ? (float) $report['longitude'] : self::RAMNAD_BBOX['center_lon'];
        $title = !empty($report['report_title']) ? (string) $report['report_title'] : 'Verified Community Report #' . $reportId;
        $road = !empty($report['road_name']) ? (string) $report['road_name'] : 'Ramanathapuram District Road';
        $districtId = !empty($report['district_id']) ? (int) $report['district_id'] : self::RAMANATHAPURAM_DISTRICT_ID;

        $publishedEntity = null;

        if ($report['report_type'] === 'new_highway_hazard' || $report['report_type'] === 'incorrect_highway_hazard') {
            $allowedSubtypes = [
                'dangerous_curve',
                'tollgate',
                'accident_blackspot',
                'pothole',
                'road_construction',
                'flooded_road',
                'speed_breaker',
                'other',
            ];
            $hType = in_array((string) ($report['hazard_subtype'] ?? ''), $allowedSubtypes, true)
                ? (string) $report['hazard_subtype']
                : 'other';

            $ins = $this->db->prepare(
                "INSERT INTO highway_hazards (
                    title, hazard_type, description, district_id, highway_name,
                    latitude, longitude, severity, road_direction, status,
                    alert_distance_meters, created_by, updated_by
                 ) VALUES (
                    :title, :htype, :desc, :did, :hname,
                    :lat, :lon, 'high', 'Both Directions', 'active',
                    1000, :cb, :ub
                 )"
            );
            $ins->execute([
                ':title' => $title,
                ':htype' => $hType,
                ':desc' => (string) $report['description'],
                ':did' => $districtId,
                ':hname' => $road,
                ':lat' => $lat,
                ':lon' => $lon,
                ':cb' => (int) $admin['id'],
                ':ub' => (int) $admin['id'],
            ]);
            $publishedEntity = ['table' => 'highway_hazards', 'id' => (int) $this->db->lastInsertId()];
        } else {
            $ins = $this->db->prepare(
                "INSERT INTO map_landmarks (
                    title_ta, title_en, category, district_id, road_name, address,
                    description_ta, description_en, latitude, longitude,
                    source_name, last_verified_date, status, created_by, updated_by
                 ) VALUES (
                    :tta, :ten, 'highway_landmark', :did, :rname, :addr,
                    :dta, :den, :lat, :lon,
                    'Admin-Verified Community Map Correction', CURDATE(), 'active', :cb, :ub
                 )"
            );
            $ins->execute([
                ':tta' => $title,
                ':ten' => $title,
                ':did' => $districtId,
                ':rname' => $road,
                ':addr' => $road,
                ':dta' => (string) $report['description'],
                ':den' => (string) $report['description'],
                ':lat' => $lat,
                ':lon' => $lon,
                ':cb' => (int) $admin['id'],
                ':ub' => (int) $admin['id'],
            ]);
            $publishedEntity = ['table' => 'map_landmarks', 'id' => (int) $this->db->lastInsertId()];
        }

        $upd = $this->db->prepare(
            "UPDATE user_reports
             SET status = 'resolved',
                 admin_response = 'Approved and published to Ramanathapuram 3D Map.',
                 updated_by = :ub
             WHERE id = :id"
        );
        $upd->execute([
            ':ub' => (int) $admin['id'],
            ':id' => $reportId,
        ]);

        AuditLogger::logAdminAction((int) $admin['id'], 'approve_map_report', 'user_reports', $reportId, $publishedEntity);

        Response::success('Report approved and published to the Ramanathapuram 3D Map.', [
            'report_id' => $reportId,
            'published' => $publishedEntity,
        ]);
    }

    /**
     * Query OpenStreetMap Nominatim strictly bounded to Ramanathapuram District.
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchOpenStreetMapNominatim(string $query): array
    {
        if (!function_exists('curl_init')) {
            return [];
        }

        $viewbox = sprintf(
            '%F,%F,%F,%F',
            self::RAMNAD_BBOX['min_lon'],
            self::RAMNAD_BBOX['max_lat'],
            self::RAMNAD_BBOX['max_lon'],
            self::RAMNAD_BBOX['min_lat']
        );

        $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
            'q' => $query . ', Ramanathapuram, Tamil Nadu, India',
            'format' => 'jsonv2',
            'bounded' => 1,
            'viewbox' => $viewbox,
            'limit' => 5,
            'accept-language' => 'ta,en',
        ]);

        $ch = curl_init($url);
        if ($ch === false) {
            return [];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_USERAGENT => 'UngalinNanban-Ramanathapuram3DMap/1.8',
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $status !== 200) {
            return [];
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $items = [];
        foreach ($decoded as $place) {
            if (!isset($place['lat'], $place['lon'])) {
                continue;
            }
            $name = (string) ($place['name'] ?? ($place['display_name'] ?? 'Place'));
            $items[] = [
                'result_id' => 'osm_' . ($place['place_id'] ?? uniqid()),
                'category' => 'town',
                'title_ta' => $name,
                'title_en' => $name,
                'address' => (string) ($place['display_name'] ?? 'Ramanathapuram District'),
                'road_name' => '',
                'latitude' => (float) $place['lat'],
                'longitude' => (float) $place['lon'],
                'contact_phone' => '',
                'source' => 'OpenStreetMap Nominatim Geocoder (© OpenStreetMap contributors)',
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findLandmarkById(int $id): ?array
    {
        $sql = 'SELECT m.*, d.name_en AS district_name_en, d.name_ta AS district_name_ta
                FROM map_landmarks m
                INNER JOIN districts d ON d.id = m.district_id
                WHERE m.id = :id
                LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function validateLandmarkPayload(array $body): array
    {
        $titleTa = isset($body['title_ta']) ? Validator::sanitizeString((string) $body['title_ta'], 180) : '';
        $titleEn = isset($body['title_en']) ? Validator::sanitizeString((string) $body['title_en'], 180) : '';
        $category = isset($body['category']) ? strtolower(trim((string) $body['category'])) : 'town';
        $districtId = isset($body['district_id']) && is_numeric($body['district_id'])
            ? (int) $body['district_id']
            : self::RAMANATHAPURAM_DISTRICT_ID;
        $talukName = !empty($body['taluk_name']) ? Validator::sanitizeString((string) $body['taluk_name'], 100) : null;
        $roadName = !empty($body['road_name']) ? Validator::sanitizeString((string) $body['road_name'], 150) : null;
        $address = !empty($body['address']) ? Validator::sanitizeString((string) $body['address'], 1000) : null;
        $descTa = !empty($body['description_ta']) ? Validator::sanitizeString((string) $body['description_ta'], 2000) : null;
        $descEn = !empty($body['description_en']) ? Validator::sanitizeString((string) $body['description_en'], 2000) : null;
        $latitude = $body['latitude'] ?? null;
        $longitude = $body['longitude'] ?? null;
        $elevation = isset($body['elevation_meters']) && is_numeric($body['elevation_meters']) ? (int) $body['elevation_meters'] : 10;
        $phone = !empty($body['contact_phone']) ? trim((string) $body['contact_phone']) : null;
        $hours = !empty($body['opening_hours']) ? Validator::sanitizeString((string) $body['opening_hours'], 120) : null;
        $source = !empty($body['source_name'])
            ? Validator::sanitizeString((string) $body['source_name'], 191)
            : 'Tamil Nadu Revenue & Survey / OpenStreetMap (ODbL)';
        $verifiedDate = !empty($body['last_verified_date']) ? trim((string) $body['last_verified_date']) : date('Y-m-d');
        $status = isset($body['status']) && in_array($body['status'], ['active', 'inactive'], true)
            ? (string) $body['status']
            : 'active';

        $errors = [];
        if ($titleTa === '') $errors['title_ta'] = 'Tamil title is required.';
        if ($titleEn === '') $errors['title_en'] = 'English title is required.';
        if (!in_array($category, self::ALLOWED_CATEGORIES, true)) {
            $errors['category'] = 'Invalid landmark category.';
        }
        if (!Validator::validateLatitude($latitude)) {
            $errors['latitude'] = 'Valid latitude is required.';
        }
        if (!Validator::validateLongitude($longitude)) {
            $errors['longitude'] = 'Valid longitude is required.';
        }
        if (!Validator::validateDate($verifiedDate)) {
            $errors['last_verified_date'] = 'Valid verified date (YYYY-MM-DD) is required.';
        }

        if ($errors !== []) {
            Response::error('Please fix the map landmark validation errors.', 422, $errors);
        }

        return [
            'title_ta' => $titleTa,
            'title_en' => $titleEn,
            'category' => $category,
            'district_id' => $districtId,
            'taluk_name' => $talukName,
            'road_name' => $roadName,
            'address' => $address,
            'description_ta' => $descTa,
            'description_en' => $descEn,
            'latitude' => round((float) $latitude, 7),
            'longitude' => round((float) $longitude, 7),
            'elevation_meters' => $elevation,
            'contact_phone' => $phone,
            'opening_hours' => $hours,
            'source_name' => $source,
            'last_verified_date' => $verifiedDate,
            'status' => $status,
        ];
    }
}
