<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Services\Response;
use App\Services\Validator;
use PDO;

/**
 * Public / Mobile Client HazardController for synchronizing active highway hazards (`GET /api/hazards/active`).
 * Never exposes admin-only fields (such as created_by or updated_by).
 */
final class HazardController
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/hazards/active
     * Optional query parameters:
     * - district_id (int)
     * - updated_since (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS or ISO-8601)
     * - page (int, default 1)
     * - limit (int, default 200, max 500)
     */
    public function active(): never
    {
        $pagination = Validator::getPaginationParams(200, 500);

        $where = [
            "h.status = 'active'",
            '(h.start_date IS NULL OR h.start_date <= CURDATE())',
            '(h.end_date IS NULL OR h.end_date >= CURDATE())',
        ];
        $params = [];

        if (isset($_GET['district_id']) && $_GET['district_id'] !== '') {
            if (!is_numeric($_GET['district_id']) || (int) $_GET['district_id'] <= 0) {
                Response::error('Invalid district_id parameter.', 422);
            }
            $where[] = 'h.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (isset($_GET['updated_since']) && is_string($_GET['updated_since']) && trim($_GET['updated_since']) !== '') {
            $rawSince = trim($_GET['updated_since']);
            $timestamp = strtotime($rawSince);
            if ($timestamp === false) {
                Response::error('Invalid updated_since timestamp format. Use YYYY-MM-DD HH:MM:SS or ISO-8601.', 422);
            }
            $formattedSince = date('Y-m-d H:i:s', $timestamp);
            $where[] = 'h.updated_at >= :updated_since';
            $params[':updated_since'] = $formattedSince;
        }

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM highway_hazards h {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $maxUpdatedStmt = $this->db->prepare("SELECT MAX(h.updated_at) FROM highway_hazards h {$whereClause}");
        foreach ($params as $k => $v) {
            $maxUpdatedStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $maxUpdatedStmt->execute();
        $lastUpdatedAt = $maxUpdatedStmt->fetchColumn() ?: null;

        $sql = "SELECT h.id AS hazard_id,
                       h.title,
                       h.hazard_type,
                       h.description,
                       h.district_id,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta,
                       h.latitude,
                       h.longitude,
                       h.severity,
                       h.highway_name AS road_name,
                       h.road_direction,
                       h.alert_distance_meters,
                       h.status,
                       h.updated_at
                FROM highway_hazards h
                INNER JOIN districts d ON d.id = h.district_id
                {$whereClause}
                ORDER BY h.updated_at DESC, h.id ASC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll();
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'hazard_id' => (int) $row['hazard_id'],
                'title' => (string) $row['title'],
                'hazard_type' => (string) $row['hazard_type'],
                'description' => $row['description'] !== null ? (string) $row['description'] : '',
                'district_id' => (int) $row['district_id'],
                'district_name_en' => (string) $row['district_name_en'],
                'district_name_ta' => (string) $row['district_name_ta'],
                'latitude' => (float) $row['latitude'],
                'longitude' => (float) $row['longitude'],
                'severity' => (string) $row['severity'],
                'road_name' => (string) $row['road_name'],
                'road_direction' => (string) $row['road_direction'],
                'alert_distance_meters' => (int) $row['alert_distance_meters'],
                'status' => (string) $row['status'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }

        Response::success('Active highway hazards retrieved successfully.', [
            'server_timestamp' => date('Y-m-d H:i:s'),
            'last_updated_at' => $lastUpdatedAt,
            'count' => count($items),
            'items' => $items,
            'pagination' => [
                'page' => $pagination['page'],
                'limit' => $pagination['limit'],
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $pagination['limit'])),
            ],
        ]);
    }
}
