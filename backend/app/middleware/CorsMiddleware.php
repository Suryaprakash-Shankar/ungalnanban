<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Config\Config;

/**
 * Environment-driven CORS middleware.
 */
final class CorsMiddleware
{
    public static function handle(): void
    {
        if (headers_sent()) {
            return;
        }

        /** @var array<int, string> $allowedOrigins */
        $allowedOrigins = Config::get('cors', 'allowed_origins', ['*']);
        $allowedMethods = (string) Config::get('cors', 'allowed_methods', 'GET,POST,PUT,PATCH,DELETE,OPTIONS');
        $allowedHeaders = (string) Config::get('cors', 'allowed_headers', 'Content-Type,Authorization,X-Requested-With,Accept-Language');

        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

        if (in_array('*', $allowedOrigins, true)) {
            header('Access-Control-Allow-Origin: *');
        } elseif ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
        }

        header('Access-Control-Allow-Methods: ' . $allowedMethods);
        header('Access-Control-Allow-Headers: ' . $allowedHeaders);
        header('Access-Control-Max-Age: 86400');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }
}
