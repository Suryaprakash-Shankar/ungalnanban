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
 * AdminMarketplaceController handles moderation and management of Livestock Marketplace Listings.
 */
final class AdminMarketplaceController
{
    public const ALLOWED_ANIMALS = ['goat', 'cow', 'other'];
    public const ALLOWED_STATUSES = ['pending', 'approved', 'rejected', 'inactive', 'correction_requested'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/admin/marketplace/listings
     */
    public function index(): never
    {
        AdminAuthMiddleware::requirePermission('marketplace', 'view');
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(l.title LIKE :s1 OR l.seller_name LIKE :s2 OR l.seller_phone LIKE :s3 OR l.breed LIKE :s4)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'l.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (!empty($_GET['approval_status']) && is_string($_GET['approval_status']) && in_array($_GET['approval_status'], self::ALLOWED_STATUSES, true)) {
            $where[] = 'l.approval_status = :approval_status';
            $params[':approval_status'] = $_GET['approval_status'];
        }

        if (!empty($_GET['animal_type']) && is_string($_GET['animal_type']) && in_array($_GET['animal_type'], self::ALLOWED_ANIMALS, true)) {
            $where[] = 'l.animal_type = :animal_type';
            $params[':animal_type'] = $_GET['animal_type'];
        }

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM marketplace_listings l {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT l.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta,
                       ra.full_name AS reviewed_by_name
                FROM marketplace_listings l
                INNER JOIN districts d ON d.id = l.district_id
                LEFT JOIN admin_users ra ON ra.id = l.reviewed_by
                {$whereClause}
                ORDER BY FIELD(l.approval_status, 'pending', 'correction_requested', 'approved', 'rejected', 'inactive'), l.id DESC
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        $items = $stmt->fetchAll();
        foreach ($items as &$item) {
            $item['images'] = $this->getImagesForListing((int) $item['id']);
        }
        unset($item);

        Response::success('Marketplace listings retrieved.', [
            'items' => $items,
            'pagination' => [
                'page' => $pagination['page'],
                'limit' => $pagination['limit'],
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $pagination['limit'])),
            ],
        ]);
    }

    /**
     * GET /api/admin/marketplace/listings/{id}
     */
    public function show(int $id): never
    {
        AdminAuthMiddleware::requirePermission('marketplace', 'view');
        $listing = $this->findById($id);
        if ($listing === null) {
            Response::error('Marketplace listing not found.', 404);
        }
        Response::success('Marketplace listing retrieved.', ['listing' => $listing]);
    }

    /**
     * POST /api/admin/marketplace/listings
     * Creates a listing in `pending` state requiring moderation approval before publication.
     */
    public function store(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('marketplace', 'create');
        $body = Validator::getJsonBody();

        $title = isset($body['title']) ? Validator::sanitizeString((string) $body['title'], 180) : '';
        $animalType = isset($body['animal_type']) ? strtolower(trim((string) $body['animal_type'])) : 'goat';
        $breed = isset($body['breed']) ? Validator::sanitizeString((string) $body['breed'], 120) : null;
        $ageMonths = isset($body['age_months']) && is_numeric($body['age_months']) ? max(0, (int) $body['age_months']) : null;
        $price = $body['price'] ?? null;
        $description = isset($body['description']) ? Validator::sanitizeString((string) $body['description'], 2000) : null;
        $sellerName = isset($body['seller_name']) ? Validator::sanitizeString((string) $body['seller_name'], 120) : '';
        $sellerPhone = isset($body['seller_phone']) ? trim((string) $body['seller_phone']) : '';
        $districtId = isset($body['district_id']) ? (int) $body['district_id'] : 0;

        $errors = [];
        if ($title === '') {
            $errors['title'] = 'Listing title is required.';
        }
        if (!in_array($animalType, self::ALLOWED_ANIMALS, true)) {
            $errors['animal_type'] = 'Animal type must be goat, cow, or other.';
        }
        if ($price === null || !is_numeric($price) || (float) $price <= 0) {
            $errors['price'] = 'Valid positive price is required.';
        }
        if ($sellerName === '') {
            $errors['seller_name'] = 'Seller name is required.';
        }
        if ($sellerPhone === '' || !Validator::validatePhone($sellerPhone)) {
            $errors['seller_phone'] = 'Valid seller phone number is required.';
        }
        if ($districtId <= 0) {
            $errors['district_id'] = 'District is required.';
        }

        if ($errors !== []) {
            Response::error('Please fix the marketplace listing validation errors.', 422, $errors);
        }

        $sql = "INSERT INTO marketplace_listings (
                    title,
                    animal_type,
                    breed,
                    age_months,
                    price,
                    description,
                    seller_name,
                    seller_phone,
                    district_id,
                    approval_status
                ) VALUES (
                    :title,
                    :animal_type,
                    :breed,
                    :age_months,
                    :price,
                    :description,
                    :seller_name,
                    :seller_phone,
                    :district_id,
                    'pending'
                )";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':title' => $title,
            ':animal_type' => $animalType,
            ':breed' => $breed !== '' ? $breed : null,
            ':age_months' => $ageMonths,
            ':price' => round((float) $price, 2),
            ':description' => $description !== '' ? $description : null,
            ':seller_name' => $sellerName,
            ':seller_phone' => $sellerPhone,
            ':district_id' => $districtId,
        ]);

        $listingId = (int) $this->db->lastInsertId();

        if (!empty($body['image_urls']) && is_array($body['image_urls'])) {
            $imgStmt = $this->db->prepare(
                'INSERT INTO marketplace_listing_images (listing_id, image_url, sort_order) VALUES (:lid, :url, :ord)'
            );
            $order = 0;
            foreach ($body['image_urls'] as $imgUrl) {
                if (is_string($imgUrl) && trim($imgUrl) !== '') {
                    $imgStmt->execute([
                        ':lid' => $listingId,
                        ':url' => trim($imgUrl),
                        ':ord' => $order++,
                    ]);
                }
            }
        }

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'create_record',
            'marketplace',
            $listingId,
            ['title' => $title, 'animal_type' => $animalType, 'approval_status' => 'pending']
        );

        Response::success('Marketplace listing created in pending state awaiting moderation.', [
            'listing' => $this->findById($listingId),
        ], 201);
    }

    /**
     * POST /api/admin/marketplace/listings/{id}/approve
     */
    public function approve(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('marketplace', 'edit');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Marketplace listing not found.', 404);
        }

        $sql = "UPDATE marketplace_listings
                SET approval_status = 'approved',
                    rejection_reason = NULL,
                    reviewed_by = :reviewed_by,
                    reviewed_at = NOW()
                WHERE id = :id";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':reviewed_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'approve_listing',
            'marketplace',
            $id,
            ['title' => $existing['title'], 'previous_status' => $existing['approval_status']]
        );

        Response::success('Marketplace listing approved.', [
            'listing' => $this->findById($id),
        ]);
    }

    /**
     * POST /api/admin/marketplace/listings/{id}/reject
     * Supports rejecting, requesting corrections, or marking inactive with a recorded reason.
     */
    public function reject(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('marketplace', 'edit');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Marketplace listing not found.', 404);
        }

        $body = Validator::getJsonBody();
        $reason = isset($body['reason']) ? Validator::sanitizeString((string) $body['reason'], 1000) : '';
        $targetStatus = isset($body['status']) && in_array($body['status'], ['rejected', 'correction_requested', 'inactive'], true)
            ? (string) $body['status']
            : 'rejected';

        if ($reason === '') {
            Response::error('A reason for rejection or correction is required.', 422, [
                'reason' => 'Please enter the reason for rejection or required corrections.',
            ]);
        }

        $sql = 'UPDATE marketplace_listings
                SET approval_status = :status,
                    rejection_reason = :reason,
                    reviewed_by = :reviewed_by,
                    reviewed_at = NOW()
                WHERE id = :id';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':status' => $targetStatus,
            ':reason' => $reason,
            ':reviewed_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'reject_listing',
            'marketplace',
            $id,
            ['title' => $existing['title'], 'status' => $targetStatus, 'reason' => $reason]
        );

        Response::success('Marketplace listing moderation status updated.', [
            'listing' => $this->findById($id),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findById(int $id): ?array
    {
        $sql = 'SELECT l.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta,
                       ra.full_name AS reviewed_by_name
                FROM marketplace_listings l
                INNER JOIN districts d ON d.id = l.district_id
                LEFT JOIN admin_users ra ON ra.id = l.reviewed_by
                WHERE l.id = :id
                LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $row['images'] = $this->getImagesForListing($id);
        return $row;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getImagesForListing(int $listingId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, image_url, sort_order FROM marketplace_listing_images WHERE listing_id = :lid ORDER BY sort_order ASC, id ASC'
        );
        $stmt->execute([':lid' => $listingId]);
        return $stmt->fetchAll();
    }
}
