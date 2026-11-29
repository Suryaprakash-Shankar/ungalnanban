<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Middleware\AuthMiddleware;
use App\Services\AuditLogger;
use App\Services\Response;
use App\Services\Validator;
use PDO;

/**
 * MarketplaceController implements the Phase 6 user-facing Livestock Marketplace:
 * - GET /api/marketplace/listings (Approved listings only)
 * - POST /api/marketplace/listings (Authenticated users; saved as 'pending' awaiting admin approval; secure image validation)
 * - GET /api/marketplace/my-listings (Authenticated seller's own listings & moderation status)
 * - PUT /api/marketplace/listings/{id} (Edit seller's own pending or correction_requested listing)
 * - POST /api/marketplace/listings/{id}/sold (Mark seller's own approved listing as sold or deactivate)
 */
final class MarketplaceController
{
    public const ALLOWED_ANIMALS = ['goat', 'cow', 'other'];
    public const MAX_PHOTOS_PER_LISTING = 4;
    public const MAX_PHOTO_SIZE_BYTES = 2 * 1024 * 1024; // 2 MB per photo
    private const ALLOWED_MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /api/marketplace/listings
     * Public listing screen: strictly returns `approval_status = 'approved'` listings only.
     * Never exposes pending, rejected, sold, or inactive listings to the public feed.
     */
    public function index(): never
    {
        $pagination = Validator::getPaginationParams(20, 100);

        $where = ["l.approval_status = 'approved'"];
        $params = [];

        if (!empty($_GET['search']) && is_string($_GET['search'])) {
            $s = '%' . trim($_GET['search']) . '%';
            $where[] = '(l.title LIKE :s1 OR l.description LIKE :s2 OR l.breed LIKE :s3 OR l.location_address LIKE :s4 OR d.name_en LIKE :s5 OR d.name_ta LIKE :s6)';
            $params[':s1'] = $s;
            $params[':s2'] = $s;
            $params[':s3'] = $s;
            $params[':s4'] = $s;
            $params[':s5'] = $s;
            $params[':s6'] = $s;
        }

        if (!empty($_GET['animal_type']) && is_string($_GET['animal_type']) && in_array($_GET['animal_type'], self::ALLOWED_ANIMALS, true)) {
            $where[] = 'l.animal_type = :animal_type';
            $params[':animal_type'] = $_GET['animal_type'];
        }

        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $where[] = 'l.district_id = :district_id';
            $params[':district_id'] = (int) $_GET['district_id'];
        }

        if (isset($_GET['min_price']) && is_numeric($_GET['min_price']) && (float) $_GET['min_price'] >= 0) {
            $where[] = 'l.price >= :min_price';
            $params[':min_price'] = (float) $_GET['min_price'];
        }

        if (isset($_GET['max_price']) && is_numeric($_GET['max_price']) && (float) $_GET['max_price'] > 0) {
            $where[] = 'l.price <= :max_price';
            $params[':max_price'] = (float) $_GET['max_price'];
        }

        $sort = isset($_GET['sort']) && is_string($_GET['sort']) ? $_GET['sort'] : 'latest';
        $orderBy = match ($sort) {
            'price_asc' => 'l.price ASC, l.id DESC',
            'price_desc' => 'l.price DESC, l.id DESC',
            default => 'l.created_at DESC, l.id DESC',
        };

        $whereClause = 'WHERE ' . implode(' AND ', $where);

        $countStmt = $this->db->prepare("SELECT COUNT(*) FROM marketplace_listings l INNER JOIN districts d ON d.id = l.district_id {$whereClause}");
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $sql = "SELECT l.id,
                       l.title,
                       l.animal_type,
                       l.breed,
                       l.age_months,
                       l.price,
                       l.description,
                       l.seller_name,
                       l.seller_phone,
                       l.district_id,
                       l.location_address,
                       l.approval_status,
                       l.created_at,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM marketplace_listings l
                INNER JOIN districts d ON d.id = l.district_id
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

        $items = $stmt->fetchAll();
        foreach ($items as &$item) {
            $item['images'] = $this->getImagesForListing((int) $item['id']);
        }
        unset($item);

        Response::success('Approved marketplace listings retrieved.', [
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
     * GET /api/marketplace/my-listings
     * Returns authenticated user's own listings with approval status and moderation feedback.
     */
    public function myListings(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $sql = 'SELECT l.id,
                       l.title,
                       l.animal_type,
                       l.breed,
                       l.age_months,
                       l.price,
                       l.description,
                       l.seller_user_id,
                       l.seller_name,
                       l.seller_phone,
                       l.district_id,
                       l.location_address,
                       l.approval_status,
                       l.rejection_reason,
                       l.reviewed_at,
                       l.created_at,
                       l.updated_at,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM marketplace_listings l
                INNER JOIN districts d ON d.id = l.district_id
                WHERE l.seller_user_id = :uid
                ORDER BY l.id DESC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute([':uid' => $userId]);
        $items = $stmt->fetchAll();

        foreach ($items as &$item) {
            $item['images'] = $this->getImagesForListing((int) $item['id']);
        }
        unset($item);

        Response::success('Your marketplace listings retrieved.', [
            'items' => $items,
        ]);
    }

    /**
     * POST /api/marketplace/listings
     * Creates a new listing owned by the authenticated user.
     * Always saved in `pending` state awaiting admin verification.
     */
    public function store(): never
    {
        $auth = AuthMiddleware::requireAuth();
        $user = $auth['user'];
        $userId = (int) $user['id'];

        $body = Validator::getJsonBody();
        $validated = $this->validateListingPayload($body, $user);
        $savedImagePaths = $this->validateAndSavePhotos($body['photos'] ?? []);

        $sql = "INSERT INTO marketplace_listings (
                    title,
                    animal_type,
                    breed,
                    age_months,
                    price,
                    description,
                    seller_user_id,
                    seller_name,
                    seller_phone,
                    district_id,
                    location_address,
                    approval_status
                ) VALUES (
                    :title,
                    :animal_type,
                    :breed,
                    :age_months,
                    :price,
                    :description,
                    :seller_user_id,
                    :seller_name,
                    :seller_phone,
                    :district_id,
                    :location_address,
                    'pending'
                )";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':title' => $validated['title'],
            ':animal_type' => $validated['animal_type'],
            ':breed' => $validated['breed'],
            ':age_months' => $validated['age_months'],
            ':price' => $validated['price'],
            ':description' => $validated['description'],
            ':seller_user_id' => $userId,
            ':seller_name' => $validated['seller_name'],
            ':seller_phone' => $validated['seller_phone'],
            ':district_id' => $validated['district_id'],
            ':location_address' => $validated['location_address'],
        ]);

        $listingId = (int) $this->db->lastInsertId();

        if ($savedImagePaths !== []) {
            $imgStmt = $this->db->prepare(
                'INSERT INTO marketplace_listing_images (listing_id, image_url, sort_order) VALUES (:lid, :url, :ord)'
            );
            foreach ($savedImagePaths as $idx => $imgUrl) {
                $imgStmt->execute([
                    ':lid' => $listingId,
                    ':url' => $imgUrl,
                    ':ord' => $idx,
                ]);
            }
        }

        AuditLogger::logUserAction($userId, 'create_marketplace_listing', 'marketplace_listings', (string) $listingId, [
            'title' => $validated['title'],
            'animal_type' => $validated['animal_type'],
            'price' => $validated['price'],
            'approval_status' => 'pending',
        ]);

        Response::success(
            'உங்கள் விளம்பரம் நிர்வாகி சரிபார்ப்பிற்காக அனுப்பப்பட்டுள்ளது. (Your listing has been submitted for admin verification.)',
            [
                'listing' => $this->findByIdForSeller($listingId, $userId),
                'pending_message_ta' => 'உங்கள் விளம்பரம் நிர்வாகி சரிபார்ப்பிற்காக அனுப்பப்பட்டுள்ளது.',
                'pending_message_en' => 'Your listing has been submitted for admin approval and will be published once verified.',
            ],
            201
        );
    }

    /**
     * PUT /api/marketplace/listings/{id}
     * Allows the authenticated seller to edit their own pending or correction_requested listing,
     * or deactivate their listing. Sellers cannot approve their own listings or edit another user's listing.
     */
    public function update(int $id): never
    {
        $auth = AuthMiddleware::requireAuth();
        $user = $auth['user'];
        $userId = (int) $user['id'];

        $existing = $this->findRawById($id);
        if ($existing === null) {
            Response::error('Marketplace listing not found.', 404);
        }

        if ((int) ($existing['seller_user_id'] ?? 0) !== $userId) {
            Response::error('Forbidden: You can only modify your own marketplace listings.', 403);
        }

        $body = Validator::getJsonBody();

        // Check if seller is deactivating their listing
        if (isset($body['action']) && $body['action'] === 'deactivate') {
            $stmt = $this->db->prepare("UPDATE marketplace_listings SET approval_status = 'inactive' WHERE id = :id AND seller_user_id = :uid");
            $stmt->execute([':id' => $id, ':uid' => $userId]);
            Response::success('உங்கள் விளம்பரம் செயலிழக்கப்பட்டது. (Listing deactivated.)', [
                'listing' => $this->findByIdForSeller($id, $userId),
            ]);
        }

        if (!in_array((string) $existing['approval_status'], ['pending', 'correction_requested'], true)) {
            Response::error('Only pending or correction-requested listings can be edited.', 422);
        }

        $merged = array_merge($existing, $body);
        $validated = $this->validateListingPayload($merged, $user);

        // Sellers can NEVER set approval_status to approved; edits keep/reset status to pending
        $sql = "UPDATE marketplace_listings
                SET title = :title,
                    animal_type = :animal_type,
                    breed = :breed,
                    age_months = :age_months,
                    price = :price,
                    description = :description,
                    seller_phone = :seller_phone,
                    district_id = :district_id,
                    location_address = :location_address,
                    approval_status = 'pending'
                WHERE id = :id AND seller_user_id = :uid";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':title' => $validated['title'],
            ':animal_type' => $validated['animal_type'],
            ':breed' => $validated['breed'],
            ':age_months' => $validated['age_months'],
            ':price' => $validated['price'],
            ':description' => $validated['description'],
            ':seller_phone' => $validated['seller_phone'],
            ':district_id' => $validated['district_id'],
            ':location_address' => $validated['location_address'],
            ':id' => $id,
            ':uid' => $userId,
        ]);

        if (!empty($body['photos']) && is_array($body['photos'])) {
            $savedImagePaths = $this->validateAndSavePhotos($body['photos']);
            if ($savedImagePaths !== []) {
                $this->db->prepare('DELETE FROM marketplace_listing_images WHERE listing_id = :lid')->execute([':lid' => $id]);
                $imgStmt = $this->db->prepare(
                    'INSERT INTO marketplace_listing_images (listing_id, image_url, sort_order) VALUES (:lid, :url, :ord)'
                );
                foreach ($savedImagePaths as $idx => $imgUrl) {
                    $imgStmt->execute([
                        ':lid' => $id,
                        ':url' => $imgUrl,
                        ':ord' => $idx,
                    ]);
                }
            }
        }

        Response::success(
            'உங்கள் விளம்பரம் புதுப்பிக்கப்பட்டு நிர்வாகி சரிபார்ப்பிற்காக அனுப்பப்பட்டுள்ளது. (Listing updated and queued for admin verification.)',
            [
                'listing' => $this->findByIdForSeller($id, $userId),
            ]
        );
    }

    /**
     * POST /api/marketplace/listings/{id}/sold
     * Allows the seller to mark their approved listing as sold (or deactivate it).
     */
    public function markSold(int $id): never
    {
        $auth = AuthMiddleware::requireAuth();
        $userId = (int) $auth['user']['id'];

        $existing = $this->findRawById($id);
        if ($existing === null) {
            Response::error('Marketplace listing not found.', 404);
        }

        if ((int) ($existing['seller_user_id'] ?? 0) !== $userId) {
            Response::error('Forbidden: You can only update your own marketplace listings.', 403);
        }

        $body = Validator::getJsonBody();
        $newStatus = (isset($body['status']) && $body['status'] === 'inactive') ? 'inactive' : 'sold';

        if ($newStatus === 'sold' && (string) $existing['approval_status'] !== 'approved') {
            Response::error('Only approved listings can be marked as sold.', 422);
        }

        $stmt = $this->db->prepare('UPDATE marketplace_listings SET approval_status = :st WHERE id = :id AND seller_user_id = :uid');
        $stmt->execute([
            ':st' => $newStatus,
            ':id' => $id,
            ':uid' => $userId,
        ]);

        AuditLogger::logUserAction($userId, 'mark_listing_' . $newStatus, 'marketplace_listings', (string) $id, [
            'status' => $newStatus,
        ]);

        Response::success(
            $newStatus === 'sold'
                ? 'உங்கள் கால்நடை விற்பனை செய்யப்பட்டதாகப் பதிவு செய்யப்பட்டது. (Listing marked as sold.)'
                : 'உங்கள் விளம்பரம் செயலிழக்கப்பட்டது. (Listing deactivated.)',
            [
                'listing' => $this->findByIdForSeller($id, $userId),
            ]
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function validateListingPayload(array $body, array $user): array
    {
        $animalType = isset($body['animal_type']) ? strtolower(trim((string) $body['animal_type'])) : '';
        $title = isset($body['title']) ? Validator::sanitizeString((string) $body['title'], 180) : '';
        $description = isset($body['description']) ? Validator::sanitizeString((string) $body['description'], 2000) : '';
        $breed = isset($body['breed']) ? Validator::sanitizeString((string) $body['breed'], 120) : null;
        $ageMonths = isset($body['age_months']) && $body['age_months'] !== '' && is_numeric($body['age_months'])
            ? max(0, min(300, (int) $body['age_months']))
            : null;
        $price = $body['price'] ?? null;
        $districtId = isset($body['district_id']) && is_numeric($body['district_id'])
            ? (int) $body['district_id']
            : (int) ($user['district_id'] ?? 0);
        $locationAddress = isset($body['location_address']) ? Validator::sanitizeString((string) $body['location_address'], 255) : '';
        $contactPhone = isset($body['contact_number'])
            ? trim((string) $body['contact_number'])
            : (isset($body['seller_phone']) ? trim((string) $body['seller_phone']) : (string) ($user['mobile_number'] ?? ''));

        $errors = [];

        if (!in_array($animalType, self::ALLOWED_ANIMALS, true)) {
            $errors['animal_type'] = 'Animal type must be goat, cow, or other.';
        }
        if (mb_strlen($title, 'UTF-8') < 3) {
            $errors['title'] = 'Listing title (minimum 3 characters) is required.';
        }
        if (mb_strlen($description, 'UTF-8') < 5) {
            $errors['description'] = 'Please enter a clear description of the animal.';
        }
        if ($price === null || !is_numeric($price) || (float) $price <= 0 || (float) $price > 5000000) {
            $errors['price'] = 'Please enter a valid positive price in INR.';
        }
        if ($districtId <= 0) {
            $errors['district_id'] = 'District is required.';
        }
        if ($locationAddress === '') {
            $errors['location_address'] = 'Village, town, or address description is required.';
        }
        if ($contactPhone === '' || !Validator::validatePhone($contactPhone)) {
            $errors['contact_number'] = 'A valid 10-digit contact phone number is required.';
        }

        if ($errors !== []) {
            Response::error('Please fix the marketplace listing validation errors.', 422, $errors);
        }

        return [
            'animal_type' => $animalType,
            'title' => $title,
            'description' => $description,
            'breed' => ($breed !== null && $breed !== '') ? $breed : null,
            'age_months' => $ageMonths,
            'price' => round((float) $price, 2),
            'district_id' => $districtId,
            'location_address' => $locationAddress,
            'seller_name' => (string) ($user['full_name'] ?? 'Verified Farmer'),
            'seller_phone' => $contactPhone,
        ];
    }

    /**
     * Server-side image validation & storage.
     * - Never trusts file extensions or client MIME claims alone.
     * - Inspects raw image binary bytes with `finfo` and `getimagesizefromstring`.
     * - Restricts to JPEG, PNG, and WEBP up to 2 MB per image, max 4 photos.
     * - Stores with randomized non-executable filenames under `public/uploads/marketplace/`.
     *
     * @param mixed $photosInput
     * @return array<int, string>
     */
    private function validateAndSavePhotos(mixed $photosInput): array
    {
        if (!is_array($photosInput) || $photosInput === []) {
            return [];
        }

        if (count($photosInput) > self::MAX_PHOTOS_PER_LISTING) {
            Response::error('Maximum ' . self::MAX_PHOTOS_PER_LISTING . ' photos are allowed per listing.', 422, [
                'photos' => 'Maximum ' . self::MAX_PHOTOS_PER_LISTING . ' photos allowed.',
            ]);
        }

        $uploadDir = dirname(__DIR__, 2) . '/public/uploads/marketplace';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        // Write a protective .htaccess inside uploadDir to prevent script execution on Apache
        $htaccessPath = $uploadDir . '/.htaccess';
        if (!is_file($htaccessPath)) {
            @file_put_contents($htaccessPath, "Options -Indexes -ExecCGI\nRemoveHandler .php .phtml .phar\nphp_flag engine off\n");
        }

        $savedUrls = [];
        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        foreach ($photosInput as $idx => $rawPhoto) {
            if (!is_string($rawPhoto) || trim($rawPhoto) === '') {
                continue;
            }

            $trimmed = trim($rawPhoto);

            // Expect base64 data URI (`data:image/jpeg;base64,...`) or raw base64 payload
            $base64Data = $trimmed;
            if (preg_match('/^data:image\/[a-zA-Z0-9.+-]+;base64,(.+)$/s', $trimmed, $matches)) {
                $base64Data = $matches[1];
            }

            $binary = base64_decode($base64Data, true);
            if ($binary === false || $binary === '') {
                Response::error('Invalid image encoding for photo #' . ($idx + 1) . '.', 422, [
                    'photos' => 'Invalid base64 image payload.',
                ]);
            }

            if (strlen($binary) > self::MAX_PHOTO_SIZE_BYTES) {
                Response::error('Photo #' . ($idx + 1) . ' exceeds the 2 MB maximum size limit.', 422, [
                    'photos' => 'Each photo must be under 2 MB.',
                ]);
            }

            // 1. Inspect actual binary MIME type via finfo
            $detectedMime = (string) $finfo->buffer($binary);
            if (!isset(self::ALLOWED_MIME_TYPES[$detectedMime])) {
                Response::error('Unsupported or unsafe file type (' . $detectedMime . '). Only JPEG, PNG, and WEBP images are allowed.', 422, [
                    'photos' => 'Only valid JPEG, PNG, or WEBP images are accepted.',
                ]);
            }

            // 2. Verify actual image dimensions via getimagesizefromstring
            $imgInfo = @getimagesizefromstring($binary);
            if ($imgInfo === false || ($imgInfo[0] ?? 0) < 10 || ($imgInfo[1] ?? 0) < 10) {
                Response::error('Corrupted or invalid image dimensions in photo #' . ($idx + 1) . '.', 422, [
                    'photos' => 'Uploaded file is not a valid image.',
                ]);
            }

            // 3. Reject any payload containing embedded PHP tags
            if (stripos($binary, '<?php') !== false || stripos($binary, '<?=') !== false) {
                Response::error('Malicious content detected in uploaded image.', 422);
            }

            $ext = self::ALLOWED_MIME_TYPES[$detectedMime];
            $safeFileName = 'livestock_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
            $fullPath = $uploadDir . '/' . $safeFileName;

            if (file_put_contents($fullPath, $binary) === false) {
                Response::error('Failed to store uploaded photo on server.', 500);
            }

            $savedUrls[] = '/uploads/marketplace/' . $safeFileName;
        }

        return $savedUrls;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findRawById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM marketplace_listings WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByIdForSeller(int $id, int $sellerUserId): ?array
    {
        $sql = 'SELECT l.*,
                       d.name_en AS district_name_en,
                       d.name_ta AS district_name_ta
                FROM marketplace_listings l
                INNER JOIN districts d ON d.id = l.district_id
                WHERE l.id = :id AND l.seller_user_id = :uid
                LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id, ':uid' => $sellerUserId]);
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
