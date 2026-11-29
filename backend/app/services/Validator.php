<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Input validation and sanitization helper for API requests.
 */
final class Validator
{
    public static function sanitizeString(?string $value, int $maxLength = 255): string
    {
        if ($value === null) {
            return '';
        }
        $cleaned = trim(strip_tags($value));
        if (mb_strlen($cleaned, 'UTF-8') > $maxLength) {
            $cleaned = mb_substr($cleaned, 0, $maxLength, 'UTF-8');
        }
        return $cleaned;
    }

    public static function validateEmail(string $email): bool
    {
        return filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function validatePhone(string $phone): bool
    {
        // Supports standard 10-digit Indian numbers, landlines, and emergency/toll-free numbers
        return (bool) preg_match('/^(\+91[\-\s]?)?[0-9\-\s]{3,16}$/', trim($phone));
    }

    public static function validateLatitude(mixed $lat): bool
    {
        if ($lat === null || $lat === '' || !is_numeric($lat)) {
            return false;
        }
        $val = (float) $lat;
        return is_finite($val) && $val >= -90.0 && $val <= 90.0;
    }

    public static function validateLongitude(mixed $lng): bool
    {
        if ($lng === null || $lng === '' || !is_numeric($lng)) {
            return false;
        }
        $val = (float) $lng;
        return is_finite($val) && $val >= -180.0 && $val <= 180.0;
    }

    public static function validateDate(?string $date): bool
    {
        if ($date === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($date))) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', trim($date)));
        return checkdate($m, $d, $y);
    }

    public static function validateTime(?string $time): bool
    {
        if ($time === null) {
            return false;
        }
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', trim($time));
    }

    public static function validateUrl(?string $url): bool
    {
        if ($url === null || trim($url) === '') {
            return false;
        }
        $trimmed = trim($url);
        if (!str_starts_with($trimmed, 'http://') && !str_starts_with($trimmed, 'https://')) {
            return false;
        }
        return filter_var($trimmed, FILTER_VALIDATE_URL) !== false;
    }

    public static function validateStrongPassword(string $password): bool
    {
        if (strlen($password) < 8) {
            return false;
        }
        return (bool) (
            preg_match('/[A-Z]/', $password)
            && preg_match('/[a-z]/', $password)
            && preg_match('/[0-9]/', $password)
        );
    }

    /**
     * @return array{page: int, limit: int, offset: int}
     */
    public static function getPaginationParams(int $defaultLimit = 15, int $maxLimit = 100): array
    {
        $page = isset($_GET['page']) && is_numeric($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
        $limit = isset($_GET['limit']) && is_numeric($_GET['limit'])
            ? min($maxLimit, max(1, (int) $_GET['limit']))
            : $defaultLimit;
        $offset = ($page - 1) * $limit;

        return [
            'page' => $page,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<int, string> $requiredFields
     * @return array<string, string>
     */
    public static function requireFields(array $input, array $requiredFields): array
    {
        $errors = [];
        foreach ($requiredFields as $field) {
            if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
                $errors[$field] = sprintf('The %s field is required.', $field);
            }
        }
        return $errors;
    }

    /**
     * Safely decode JSON request body.
     *
     * @return array<string, mixed>
     */
    public static function getJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            Response::error('Invalid JSON request payload.', 400);
        }

        return $decoded;
    }
}
