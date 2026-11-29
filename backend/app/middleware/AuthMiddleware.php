<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Models\User;
use App\Models\UserSession;
use App\Services\Response;

/**
 * Bearer Token Authentication Middleware for protected REST endpoints.
 */
final class AuthMiddleware
{
    /**
     * Extract the raw bearer token from Authorization header.
     */
    public static function extractBearerToken(): ?string
    {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? null;

        if ($authHeader === null && function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            if (is_array($headers)) {
                foreach ($headers as $name => $value) {
                    if (strcasecmp((string) $name, 'Authorization') === 0) {
                        $authHeader = (string) $value;
                        break;
                    }
                }
            }
        }

        if (!is_string($authHeader) || trim($authHeader) === '') {
            return null;
        }

        if (preg_match('/^Bearer\s+([A-Fa-f0-9]{32,128})$/', trim($authHeader), $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Require an authenticated user session; aborts with 401 JSON response if unauthenticated.
     *
     * @return array{user: array<string, mixed>, raw_token: string, session_id: int}
     */
    public static function requireAuth(): array
    {
        $rawToken = self::extractBearerToken();
        if ($rawToken === null) {
            Response::error('Authentication required. Please provide a valid Bearer token.', 401);
        }

        $sessionModel = new UserSession();
        $session = $sessionModel->findActiveSessionByToken($rawToken);
        if ($session === null) {
            Response::error('Invalid, expired, or revoked authentication session. Please log in again.', 401);
        }

        $userModel = new User();
        $user = $userModel->findById($session['user_id']);
        if ($user === null) {
            Response::error('Authenticated user account not found.', 401);
        }

        return [
            'user' => $user,
            'raw_token' => $rawToken,
            'session_id' => $session['session_id'],
        ];
    }
}
