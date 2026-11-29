<?php
declare(strict_types=1);

namespace App\Config;

/**
 * Central application configuration repository.
 */
final class Config
{
    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        return [
            'app' => [
                'name' => Env::get('APP_NAME', 'Ungalin Nanban API'),
                'env' => Env::get('APP_ENV', 'development'),
                'debug' => Env::getBool('APP_DEBUG', false),
                'timezone' => Env::get('APP_TIMEZONE', 'Asia/Kolkata'),
                'url' => Env::get('APP_URL', 'http://localhost:8000'),
                'version' => '1.1.0',
            ],
            'database' => [
                'host' => Env::get('DB_HOST', '127.0.0.1'),
                'port' => (int) Env::get('DB_PORT', '3306'),
                'database' => Env::get('DB_DATABASE', 'ungalin_nanban'),
                'username' => Env::get('DB_USERNAME', 'root'),
                'password' => Env::get('DB_PASSWORD', ''),
                'charset' => Env::get('DB_CHARSET', 'utf8mb4'),
            ],
            'cors' => [
                'allowed_origins' => array_filter(
                    array_map('trim', explode(',', (string) Env::get('CORS_ALLOWED_ORIGINS', '*')))
                ),
                'allowed_methods' => Env::get('CORS_ALLOWED_METHODS', 'GET,POST,PUT,PATCH,DELETE,OPTIONS'),
                'allowed_headers' => Env::get('CORS_ALLOWED_HEADERS', 'Content-Type,Authorization,X-Requested-With,Accept-Language'),
            ],
            'auth' => [
                'otp_expiry_seconds' => max(60, (int) Env::get('OTP_EXPIRY_SECONDS', '300')),
                'otp_resend_cooldown_seconds' => max(15, (int) Env::get('OTP_RESEND_COOLDOWN_SECONDS', '60')),
                'otp_max_attempts' => max(1, (int) Env::get('OTP_MAX_ATTEMPTS', '5')),
                'registration_ref_expiry_seconds' => max(120, (int) Env::get('REGISTRATION_REF_EXPIRY_SECONDS', '900')),
                'session_token_ttl_days' => max(1, (int) Env::get('SESSION_TOKEN_TTL_DAYS', '30')),
            ],
            'smtp' => [
                'host' => trim((string) Env::get('SMTP_HOST', '')),
                'port' => (int) Env::get('SMTP_PORT', '587'),
                'username' => trim((string) Env::get('SMTP_USERNAME', '')),
                'password' => (string) Env::get('SMTP_PASSWORD', ''),
                'encryption' => strtolower(trim((string) Env::get('SMTP_ENCRYPTION', 'tls'))),
                'from_email' => trim((string) Env::get('SMTP_FROM_EMAIL', 'noreply@ungalinnanban.in')),
                'from_name' => trim((string) Env::get('SMTP_FROM_NAME', 'Ungalin Nanban (உங்களின் நண்பன்)')),
            ],
            'weather' => [
                'provider' => strtolower(trim((string) Env::get('WEATHER_PROVIDER', 'open_meteo'))),
                'api_key' => trim((string) Env::get('WEATHER_API_KEY', '')),
                'base_url' => trim((string) Env::get('WEATHER_API_BASE_URL', 'https://api.open-meteo.com/v1/forecast')),
            ],
            'gemini' => [
                'api_key' => trim((string) Env::get('GEMINI_API_KEY', '')),
                'model' => trim((string) Env::get('GEMINI_MODEL', 'gemini-2.5-flash')),
                'max_message_chars' => max(100, (int) Env::get('GEMINI_MAX_MESSAGE_CHARS', '1000')),
                'max_history_turns' => max(2, (int) Env::get('GEMINI_MAX_HISTORY_TURNS', '8')),
                'rate_limit_per_minute' => max(3, (int) Env::get('GEMINI_RATE_LIMIT_PER_MINUTE', '12')),
                'rate_limit_per_hour' => max(10, (int) Env::get('GEMINI_RATE_LIMIT_PER_HOUR', '80')),
                'timeout_seconds' => max(5, (int) Env::get('GEMINI_TIMEOUT_SECONDS', '18')),
            ],
        ];
    }

    public static function get(string $section, ?string $key = null, mixed $default = null): mixed
    {
        $config = self::all();
        if (!isset($config[$section])) {
            return $default;
        }
        if ($key === null) {
            return $config[$section];
        }
        return $config[$section][$key] ?? $default;
    }
}
