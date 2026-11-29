<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Services\Response;
use App\Services\Validator;
use PDO;

/**
 * RuralServiceController provides public mobile app endpoints for:
 * - GET /api/schemes (Verified published Government Schemes)
 * - GET /api/vaccination-camps (Published & expired Vaccination Camps; excludes cancelled/draft)
 * - GET /api/veterinary-hospitals (Active Veterinary Hospitals with optional Haversine distance)
 * - GET /api/mechanics (Active Mechanics & Roadside Services with optional Haversine distance)
 */
final class RuralServiceController
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/schemes
     * Only published & verified schemes are returned.
     */
    public function schemes(): never
    {
        $pagination = Validator::getPaginationParams(30, 100);

        $where = ["g.status = 'published'"];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(g.scheme_title LIKE :s1 OR g.department LIKE :s2 OR g.description LIKE :s3 OR g.eligibility LIKE :s4 OR g.benefits LIKE :s5)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
            $params[':s5'] = $s;
        }

        if (!empty($_GET['department']) && is_string($_GET['department'])) {
            $where[] = 'g.department LIKE :department';
            $params[':department'] = '%' . trim($_GET['department']) . '%';
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = '(g.district_id = :district_id OR g.district_id IS NULL)';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        // Default or explicit active filter: end_date is null or >= today
        $activeOnly = !isset($_GET['active_only']) || $_GET['active_only'] !== '0';
        if ($activeOnly) {
            $where[] = '(g.end_date IS NULL OR g.end_date >= CURDATE())';
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM government_schemes g {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT g.id,
                       g.scheme_title,
                       g.description,
                       g.department,
                       g.eligibility,
                       g.benefits,
                       g.application_url,
                       g.start_date,
                       g.end_date,
                       g.district_id,
                       g.source_url,
                       g.last_verified_date,
                       g.updated_at,
                       CASE
                           WHEN g.end_date IS NOT NULL AND g.end_date < CURDATE() THEN 'expired'
                           ELSE 'active'
                       END AS scheme_active_state,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM government_schemes g
                LEFT JOIN districts d ON d.id = g.district_id
                {$whereClause}
                ORDER BY g.last_verified_date DESC, g.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        $deptStmt = $this->db->query("SELECT DISTINCT department FROM government_schemes WHERE status = 'published' ORDER BY department ASC");
        $departments = $deptStmt !== false ? $deptStmt->fetchAll(PDO::FETCH_COLUMN) : [];

        Response::success('Verified government schemes retrieved.', [
            'items' => $stmt->fetchAll(),
            'departments' => $departments,
            'pagination' => [
                'page' => $pagination['page'],
                'limit' => $pagination['limit'],
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $pagination['limit'])),
            ],
        ]);
    }

    /**
     * GET /api/vaccination-camps
     * Excludes cancelled and draft camps. Marks past camps as `expired`.
     */
    public function vaccinationCamps(): never
    {
        $pagination = Validator::getPaginationParams(30, 100);

        $where = ["c.status = 'published'"];
        $params = [];

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'c.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (!empty($_GET['animal_type']) && is_string($_GET['animal_type'])) {
            $where[] = 'c.animal_type LIKE :animal_type';
            $params[':animal_type'] = '%' . trim($_GET['animal_type']) . '%';
        }

        if (!empty($_GET['camp_date']) && is_string($_GET['camp_date']) && Validator::validateDate($_GET['camp_date'])) {
            $where[] = 'c.camp_date = :camp_date';
            $params[':camp_date'] = trim($_GET['camp_date']);
        }

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(c.camp_title LIKE :s1 OR c.vaccine_name LIKE :s2 OR c.venue LIKE :s3 OR c.organizer LIKE :s4)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM vaccination_camps c {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT c.id,
                       c.camp_title,
                       c.animal_type,
                       c.vaccine_name,
                       c.district_id,
                       c.venue,
                       c.latitude,
                       c.longitude,
                       c.camp_date,
                       c.start_time,
                       c.end_time,
                       c.contact_number,
                       c.organizer,
                       CASE
                           WHEN c.camp_date < CURDATE() THEN 'expired'
                           WHEN c.camp_date = CURDATE() THEN 'today'
                           ELSE 'upcoming'
                       END AS display_status,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM vaccination_camps c
                INNER JOIN districts d ON d.id = c.district_id
                {$whereClause}
                ORDER BY (c.camp_date >= CURDATE()) DESC, c.camp_date ASC, c.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Vaccination camps retrieved.', [
            'items' => $stmt->fetchAll(),
            'pagination' => [
                'page' => $pagination['page'],
                'limit' => $pagination['limit'],
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $pagination['limit'])),
            ],
        ]);
    }

    /**
     * GET /api/veterinary-hospitals
     * Supports optional `latitude` and `longitude` query params to compute distance in km.
     */
    public function veterinaryHospitals(): never
    {
        $pagination = Validator::getPaginationParams(30, 100);

        $where = ["v.status = 'active'"];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(v.hospital_name LIKE :s1 OR v.address LIKE :s2 OR v.services LIKE :s3 OR d.name_en LIKE :s4 OR d.name_ta LIKE :s5)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
            $params[':s5'] = $s;
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'v.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        $hasCoords = isset($_GET['latitude'], $_GET['longitude'])
            && Validator::validateLatitude($_GET['latitude'])
            && Validator::validateLongitude($_GET['longitude']);

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM veterinary_hospitals v INNER JOIN districts d ON d.id = v.district_id {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        if ($hasCoords) {
            $userLat = (float) $_GET['latitude'];
            $userLng = (float) $_GET['longitude'];
            $distanceSelect = sprintf(
                'ROUND(6371 * ACOS(LEAST(1.0, GREATEST(-1.0, COS(RADIANS(%F)) * COS(RADIANS(v.latitude)) * COS(RADIANS(v.longitude) - RADIANS(%F)) + SIN(RADIANS(%F)) * SIN(RADIANS(v.latitude))))), 2) AS distance_km',
                $userLat,
                $userLng,
                $userLat
            );
            $orderBy = 'distance_km ASC, v.hospital_name ASC';
        } else {
            $distanceSelect = 'NULL AS distance_km';
            $orderBy = 'v.district_id ASC, v.hospital_name ASC';
        }

        $sql = "SELECT v.id,
                       v.hospital_name,
                       v.district_id,
                       v.address,
                       v.latitude,
                       v.longitude,
                       v.phone_number,
                       v.opening_hours,
                       v.services,
                       v.hospital_type,
                       v.updated_at,
                       {$distanceSelect},
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM veterinary_hospitals v
                INNER JOIN districts d ON d.id = v.district_id
                {$whereClause}
                ORDER BY {$orderBy}
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Veterinary hospitals retrieved.', [
            'items' => $stmt->fetchAll(),
            'pagination' => [
                'page' => $pagination['page'],
                'limit' => $pagination['limit'],
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $pagination['limit'])),
            ],
        ]);
    }

    /**
     * GET /api/mechanics
     */
    public function mechanics(): never
    {
        $pagination = Validator::getPaginationParams(30, 100);

        $where = ["m.status = 'active'"];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(m.shop_name LIKE :s1 OR m.address LIKE :s2 OR m.highway_name LIKE :s3)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'm.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (!empty($_GET['service_type']) && is_string($_GET['service_type']) && in_array($_GET['service_type'], AdminMechanicController::ALLOWED_SERVICE_TYPES, true)) {
            $where[] = 'm.service_type = :service_type';
            $params[':service_type'] = $_GET['service_type'];
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $sql = "SELECT m.id,
                       m.shop_name,
                       m.service_type,
                       m.district_id,
                       m.address,
                       m.latitude,
                       m.longitude,
                       m.phone_number,
                       m.opening_hours,
                       m.highway_name,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM mechanics m
                INNER JOIN districts d ON d.id = m.district_id
                {$whereClause}
                ORDER BY m.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Mechanics retrieved.', [
            'items' => $stmt->fetchAll(),
        ]);
    }
}
