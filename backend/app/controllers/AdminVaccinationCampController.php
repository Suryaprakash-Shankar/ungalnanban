<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AdminAuthMiddleware;
use App\Services\AuditLogger;
use App\Services\Response;
use App\Services\Validator;
use PDO;

/**
 * AdminVaccinationCampController provides full CRUD for Vaccination Camps (`vaccination_camps`).
 */
final class AdminVaccinationCampController
{
    public const ALLOWED_STATUSES = ['published', 'cancelled', 'draft'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/admin/vaccination-camps
     */
    public function index(): never
    {
        AdminAuthMiddleware::requirePermission('vaccination_camps', 'view');
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(c.camp_title LIKE :s1 OR c.vaccine_name LIKE :s2 OR c.venue LIKE :s3 OR c.organizer LIKE :s4)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'c.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (!empty($_GET['camp_date']) && is_string($_GET['camp_date']) && Validator::validateDate($_GET['camp_date'])) {
            $where[] = 'c.camp_date = :camp_date';
            $params[':camp_date'] = trim($_GET['camp_date']);
        }

        if (!empty($_GET['animal_type']) && is_string($_GET['animal_type'])) {
            $where[] = 'c.animal_type LIKE :animal_type';
            $params[':animal_type'] = '%' . trim($_GET['animal_type']) . '%';
        }

        if (!empty($_GET['status']) && is_string($_GET['status'])) {
            if ($_GET['status'] === 'expired') {
                $where[] = "c.camp_date < CURDATE() AND c.status != 'cancelled'";
            } elseif (in_array($_GET['status'], self::ALLOWED_STATUSES, true)) {
                $where[] = 'c.status = :status';
                $params[':status'] = $_GET['status'];
            }
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM vaccination_camps c {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT c.*,
                       CASE
                           WHEN c.status = 'cancelled' THEN 'cancelled'
                           WHEN c.camp_date < CURDATE() THEN 'expired'
                           ELSE c.status
                       END AS display_status,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM vaccination_camps c
                INNER JOIN districts d ON d.id = c.district_id
                {$whereClause}
                ORDER BY c.camp_date DESC, c.id DESC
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
     * GET /api/admin/vaccination-camps/{id}
     */
    public function show(int $id): never
    {
        AdminAuthMiddleware::requirePermission('vaccination_camps', 'view');
        $camp = $this->findById($id);
        if ($camp === null) {
            Response::error('Vaccination camp not found.', 404);
        }
        Response::success('Vaccination camp retrieved.', ['camp' => $camp]);
    }

    /**
     * POST /api/admin/vaccination-camps
     */
    public function store(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('vaccination_camps', 'create');
        $body = Validator::getJsonBody();
        $validated = $this->validatePayload($body);

        $sql = 'INSERT INTO vaccination_camps (
                    camp_title,
                    animal_type,
                    vaccine_name,
                    district_id,
                    venue,
                    latitude,
                    longitude,
                    camp_date,
                    start_time,
                    end_time,
                    contact_number,
                    organizer,
                    status,
                    created_by,
                    updated_by
                ) VALUES (
                    :camp_title,
                    :animal_type,
                    :vaccine_name,
                    :district_id,
                    :venue,
                    :latitude,
                    :longitude,
                    :camp_date,
                    :start_time,
                    :end_time,
                    :contact_number,
                    :organizer,
                    :status,
                    :created_by,
                    :updated_by
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':camp_title' => $validated['camp_title'],
            ':animal_type' => $validated['animal_type'],
            ':vaccine_name' => $validated['vaccine_name'],
            ':district_id' => $validated['district_id'],
            ':venue' => $validated['venue'],
            ':latitude' => $validated['latitude'],
            ':longitude' => $validated['longitude'],
            ':camp_date' => $validated['camp_date'],
            ':start_time' => $validated['start_time'],
            ':end_time' => $validated['end_time'],
            ':contact_number' => $validated['contact_number'],
            ':organizer' => $validated['organizer'],
            ':status' => $validated['status'],
            ':created_by' => (int) $admin['id'],
            ':updated_by' => (int) $admin['id'],
        ]);

        $newId = (int) $this->db->lastInsertId();

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'create_record',
            'vaccination_camps',
            $newId,
            [
                'camp_title' => $validated['camp_title'],
                'animal_type' => $validated['animal_type'],
                'camp_date' => $validated['camp_date'],
            ]
        );

        Response::success('Vaccination camp created successfully.', [
            'camp' => $this->findById($newId),
        ], 201);
    }

    /**
     * PUT /api/admin/vaccination-camps/{id}
     */
    public function update(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('vaccination_camps', 'edit');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Vaccination camp not found.', 404);
        }

        $body = Validator::getJsonBody();
        $merged = array_merge($existing, $body);
        $validated = $this->validatePayload($merged);

        $sql = 'UPDATE vaccination_camps
                SET camp_title = :camp_title,
                    animal_type = :animal_type,
                    vaccine_name = :vaccine_name,
                    district_id = :district_id,
                    venue = :venue,
                    latitude = :latitude,
                    longitude = :longitude,
                    camp_date = :camp_date,
                    start_time = :start_time,
                    end_time = :end_time,
                    contact_number = :contact_number,
                    organizer = :organizer,
                    status = :status,
                    updated_by = :updated_by
                WHERE id = :id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':camp_title' => $validated['camp_title'],
            ':animal_type' => $validated['animal_type'],
            ':vaccine_name' => $validated['vaccine_name'],
            ':district_id' => $validated['district_id'],
            ':venue' => $validated['venue'],
            ':latitude' => $validated['latitude'],
            ':longitude' => $validated['longitude'],
            ':camp_date' => $validated['camp_date'],
            ':start_time' => $validated['start_time'],
            ':end_time' => $validated['end_time'],
            ':contact_number' => $validated['contact_number'],
            ':organizer' => $validated['organizer'],
            ':status' => $validated['status'],
            ':updated_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'update_record',
            'vaccination_camps',
            $id,
            ['camp_title' => $validated['camp_title'], 'status' => $validated['status']]
        );

        Response::success('Vaccination camp updated successfully.', [
            'camp' => $this->findById($id),
        ]);
    }

    /**
     * DELETE /api/admin/vaccination-camps/{id}
     */
    public function destroy(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('vaccination_camps', 'delete');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Vaccination camp not found.', 404);
        }

        $this->db->prepare('DELETE FROM vaccination_camps WHERE id = :id')->execute([':id' => $id]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'delete_record',
            'vaccination_camps',
            $id,
            ['camp_title' => $existing['camp_title']]
        );

        Response::success('Vaccination camp deleted successfully.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findById(int $id): ?array
    {
        $sql = "SELECT c.*,
                       CASE
                           WHEN c.status = 'cancelled' THEN 'cancelled'
                           WHEN c.camp_date < CURDATE() THEN 'expired'
                           ELSE c.status
                       END AS display_status,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM vaccination_camps c
                INNER JOIN districts d ON d.id = c.district_id
                WHERE c.id = :id
                LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function validatePayload(array $body): array
    {
        $campTitle = isset($body['camp_title']) ? Validator::sanitizeString((string) $body['camp_title'], 200) : '';
        $animalType = isset($body['animal_type']) ? Validator::sanitizeString((string) $body['animal_type'], 100) : '';
        $vaccineName = isset($body['vaccine_name']) ? Validator::sanitizeString((string) $body['vaccine_name'], 160) : '';
        $districtId = isset($body['district_id']) ? (int) $body['district_id'] : 0;
        $venue = isset($body['venue']) ? Validator::sanitizeString((string) $body['venue'], 1000) : '';
        $latitude = ($body['latitude'] ?? '') !== '' ? $body['latitude'] : null;
        $longitude = ($body['longitude'] ?? '') !== '' ? $body['longitude'] : null;
        $campDate = isset($body['camp_date']) ? trim((string) $body['camp_date']) : '';
        $startTime = isset($body['start_time']) ? trim((string) $body['start_time']) : '';
        $endTime = isset($body['end_time']) ? trim((string) $body['end_time']) : '';
        $contactNumber = isset($body['contact_number']) ? trim((string) $body['contact_number']) : '';
        $organizer = isset($body['organizer']) ? Validator::sanitizeString((string) $body['organizer'], 160) : '';
        $status = isset($body['status']) ? strtolower(trim((string) $body['status'])) : 'published';

        $errors = [];

        if ($campTitle === '') {
            $errors['camp_title'] = 'Camp title is required.';
        }
        if ($animalType === '') {
            $errors['animal_type'] = 'Animal type (e.g., Goat, Cow, Cattle) is required.';
        }
        if ($vaccineName === '') {
            $errors['vaccine_name'] = 'Vaccine or service name is required.';
        }
        if ($districtId <= 0) {
            $errors['district_id'] = 'District is required.';
        }
        if ($venue === '') {
            $errors['venue'] = 'Camp venue is required.';
        }
        if ($latitude !== null && !Validator::validateLatitude($latitude)) {
            $errors['latitude'] = 'Invalid latitude.';
        }
        if ($longitude !== null && !Validator::validateLongitude($longitude)) {
            $errors['longitude'] = 'Invalid longitude.';
        }
        if (!Validator::validateDate($campDate)) {
            $errors['camp_date'] = 'Valid camp date (YYYY-MM-DD) is required.';
        }
        if (!Validator::validateTime($startTime)) {
            $errors['start_time'] = 'Valid start time (HH:MM) is required.';
        }
        if (!Validator::validateTime($endTime)) {
            $errors['end_time'] = 'Valid end time (HH:MM) is required.';
        }
        if ($contactNumber === '' || !Validator::validatePhone($contactNumber)) {
            $errors['contact_number'] = 'A valid contact number is required.';
        }
        if ($organizer === '') {
            $errors['organizer'] = 'Organizer name is required.';
        }
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            $errors['status'] = 'Status must be published, cancelled, or draft.';
        }

        if ($errors !== []) {
            Response::error('Please fix the vaccination camp validation errors.', 422, $errors);
        }

        return [
            'camp_title' => $campTitle,
            'animal_type' => $animalType,
            'vaccine_name' => $vaccineName,
            'district_id' => $districtId,
            'venue' => $venue,
            'latitude' => $latitude !== null ? round((float) $latitude, 7) : null,
            'longitude' => $longitude !== null ? round((float) $longitude, 7) : null,
            'camp_date' => $campDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'contact_number' => $contactNumber,
            'organizer' => $organizer,
            'status' => $status,
        ];
    }
}
