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
 * AdminMarketPriceController provides full CRUD for Market Prices (`market_prices`).
 */
final class AdminMarketPriceController
{
    public const ALLOWED_PRODUCTS = ['goat', 'cow', 'chicken', 'paddy', 'red_chilli'];
    public const ALLOWED_UNITS = ['per_kg', 'per_quintal', 'per_animal'];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/admin/market-prices
     */
    public function index(): never
    {
        AdminAuthMiddleware::requirePermission('market_prices', 'view');
        $this->listRecords(true);
    }

    /**
     * GET /api/market-prices (Public endpoint for Android app to read verified prices)
     */
    public function publicIndex(): never
    {
        $this->listRecords(false);
    }

    private function listRecords(bool $includeArchivedFilter): never
    {
        $pagination = Validator::getPaginationParams(15, 100);

        $where = [];
        $params = [];

        if (!$includeArchivedFilter || empty($_GET['include_archived'])) {
            $where[] = 'm.is_archived = 0';
        }

        if (!empty($_GET['product_name']) && is_string($_GET['product_name']) && in_array($_GET['product_name'], self::ALLOWED_PRODUCTS, true)) {
            $where[] = 'm.product_name = :product_name';
            $params[':product_name'] = $_GET['product_name'];
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'm.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (!empty($_GET['market_name']) && is_string($_GET['market_name'])) {
            $where[] = 'm.market_name LIKE :market_name';
            $params[':market_name'] = '%' . trim($_GET['market_name']) . '%';
        }

        if (!empty($_GET['price_date']) && is_string($_GET['price_date']) && Validator::validateDate($_GET['price_date'])) {
            $where[] = 'm.price_date = :price_date';
            $params[':price_date'] = trim($_GET['price_date']);
        }

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(m.product_name LIKE :s1 OR m.market_name LIKE :s2 OR d.name_en LIKE :s3 OR d.name_ta LIKE :s4)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
        }

        $sortBy = isset($_GET['sort']) && is_string($_GET['sort']) ? $_GET['sort'] : 'latest';
        $orderByClause = match ($sortBy) {
            'price_desc' => 'm.price DESC, m.price_date DESC, m.id DESC',
            'price_asc' => 'm.price ASC, m.price_date DESC, m.id DESC',
            default => 'm.price_date DESC, m.id DESC',
        };

        $whereClause = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM market_prices m INNER JOIN districts d ON d.id = m.district_id {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT m.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta,
                       ca.full_name AS created_by_name,
                       ua.full_name AS updated_by_name
                FROM market_prices m
                INNER JOIN districts d ON d.id = m.district_id
                LEFT JOIN admin_users ca ON ca.id = m.created_by
                LEFT JOIN admin_users ua ON ua.id = m.updated_by
                {$whereClause}
                ORDER BY {$orderByClause}
                LIMIT :limit OFFSET :offset";

        $stmt = $this->db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
        $stmt->execute();

        Response::success('Market prices retrieved.', [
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
     * GET /api/admin/market-prices/{id}
     */
    public function show(int $id): never
    {
        AdminAuthMiddleware::requirePermission('market_prices', 'view');
        $record = $this->findById($id);
        if ($record === null) {
            Response::error('Market price record not found.', 404);
        }
        Response::success('Market price retrieved.', ['market_price' => $record]);
    }

    /**
     * POST /api/admin/market-prices
     */
    public function store(): never
    {
        $admin = AdminAuthMiddleware::requirePermission('market_prices', 'create');
        $body = Validator::getJsonBody();
        $validated = $this->validatePayload($body);

        $sql = 'INSERT INTO market_prices (
                    product_name,
                    market_name,
                    district_id,
                    price,
                    unit,
                    currency,
                    price_date,
                    source,
                    notes,
                    is_archived,
                    created_by,
                    updated_by
                ) VALUES (
                    :product_name,
                    :market_name,
                    :district_id,
                    :price,
                    :unit,
                    :currency,
                    :price_date,
                    :source,
                    :notes,
                    0,
                    :created_by,
                    :updated_by
                )';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':product_name' => $validated['product_name'],
            ':market_name' => $validated['market_name'],
            ':district_id' => $validated['district_id'],
            ':price' => $validated['price'],
            ':unit' => $validated['unit'],
            ':currency' => $validated['currency'],
            ':price_date' => $validated['price_date'],
            ':source' => $validated['source'],
            ':notes' => $validated['notes'],
            ':created_by' => (int) $admin['id'],
            ':updated_by' => (int) $admin['id'],
        ]);

        $newId = (int) $this->db->lastInsertId();

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'create_record',
            'market_prices',
            $newId,
            [
                'product_name' => $validated['product_name'],
                'market_name' => $validated['market_name'],
                'price' => $validated['price'],
                'unit' => $validated['unit'],
                'price_date' => $validated['price_date'],
            ]
        );

        Response::success('Market price created successfully.', [
            'market_price' => $this->findById($newId),
        ], 201);
    }

    /**
     * PUT /api/admin/market-prices/{id}
     */
    public function update(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('market_prices', 'edit');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Market price record not found.', 404);
        }

        $body = Validator::getJsonBody();
        $merged = array_merge($existing, $body);
        $validated = $this->validatePayload($merged);
        $isArchived = isset($body['is_archived']) ? ((int) $body['is_archived'] === 1 ? 1 : 0) : (int) $existing['is_archived'];

        $sql = 'UPDATE market_prices
                SET product_name = :product_name,
                    market_name = :market_name,
                    district_id = :district_id,
                    price = :price,
                    unit = :unit,
                    currency = :currency,
                    price_date = :price_date,
                    source = :source,
                    notes = :notes,
                    is_archived = :is_archived,
                    updated_by = :updated_by
                WHERE id = :id';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':product_name' => $validated['product_name'],
            ':market_name' => $validated['market_name'],
            ':district_id' => $validated['district_id'],
            ':price' => $validated['price'],
            ':unit' => $validated['unit'],
            ':currency' => $validated['currency'],
            ':price_date' => $validated['price_date'],
            ':source' => $validated['source'],
            ':notes' => $validated['notes'],
            ':is_archived' => $isArchived,
            ':updated_by' => (int) $admin['id'],
            ':id' => $id,
        ]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'update_record',
            'market_prices',
            $id,
            [
                'product_name' => $validated['product_name'],
                'price' => $validated['price'],
                'is_archived' => $isArchived,
            ]
        );

        Response::success('Market price updated successfully.', [
            'market_price' => $this->findById($id),
        ]);
    }

    /**
     * DELETE /api/admin/market-prices/{id} (Archives or deletes the record)
     */
    public function destroy(int $id): never
    {
        $admin = AdminAuthMiddleware::requirePermission('market_prices', 'delete');
        $existing = $this->findById($id);
        if ($existing === null) {
            Response::error('Market price record not found.', 404);
        }

        $stmt = $this->db->prepare('UPDATE market_prices SET is_archived = 1, updated_by = :ub WHERE id = :id');
        $stmt->execute([':ub' => (int) $admin['id'], ':id' => $id]);

        AuditLogger::logAdminAction(
            (int) $admin['id'],
            'delete_record',
            'market_prices',
            $id,
            ['product_name' => $existing['product_name'], 'market_name' => $existing['market_name'], 'action' => 'archived']
        );

        Response::success('Market price record archived successfully.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findById(int $id): ?array
    {
        $sql = 'SELECT m.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM market_prices m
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
    private function validatePayload(array $body): array
    {
        $productName = isset($body['product_name']) ? strtolower(trim((string) $body['product_name'])) : '';
        $marketName = isset($body['market_name']) ? Validator::sanitizeString((string) $body['market_name'], 150) : '';
        $districtId = isset($body['district_id']) ? (int) $body['district_id'] : 0;
        $price = $body['price'] ?? null;
        $unit = isset($body['unit']) ? strtolower(trim((string) $body['unit'])) : '';
        $currency = isset($body['currency']) && trim((string) $body['currency']) !== ''
            ? strtoupper(substr(trim((string) $body['currency']), 0, 3))
            : 'INR';
        $priceDate = isset($body['price_date']) ? trim((string) $body['price_date']) : '';
        $source = isset($body['source']) ? Validator::sanitizeString((string) $body['source'], 191) : '';
        $notes = isset($body['notes']) ? Validator::sanitizeString((string) $body['notes'], 1000) : null;

        $errors = [];

        if (!in_array($productName, self::ALLOWED_PRODUCTS, true)) {
            $errors['product_name'] = 'Supported products: goat, cow, chicken, paddy, red_chilli.';
        }
        if ($marketName === '') {
            $errors['market_name'] = 'Market name is required.';
        }
        if ($districtId <= 0) {
            $errors['district_id'] = 'District is required.';
        }
        if ($price === null || !is_numeric($price) || (float) $price <= 0) {
            $errors['price'] = 'A valid positive price is required.';
        }
        if (!in_array($unit, self::ALLOWED_UNITS, true)) {
            $errors['unit'] = 'Supported units: per_kg, per_quintal, per_animal.';
        }
        if (!Validator::validateDate($priceDate)) {
            $errors['price_date'] = 'Valid price date (YYYY-MM-DD) is required.';
        }
        if ($source === '') {
            $errors['source'] = 'Official price source is required.';
        }

        if ($errors !== []) {
            Response::error('Please fix the market price validation errors.', 422, $errors);
        }

        return [
            'product_name' => $productName,
            'market_name' => $marketName,
            'district_id' => $districtId,
            'price' => round((float) $price, 2),
            'unit' => $unit,
            'currency' => $currency,
            'price_date' => $priceDate,
            'source' => $source,
            'notes' => $notes !== '' ? $notes : null,
        ];
    }
}
