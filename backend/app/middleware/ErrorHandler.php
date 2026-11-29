<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Config\Config;
use App\Services\Response;
use ErrorException;
use Throwable;

/**
 * Centralized Exception and Error Handler ensuring consistent JSON error responses.
 */
final class ErrorHandler
{
    public static function register(): void
    {
        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleException']);
    }

    public static function handleError(int $severity, string $message, string $file, int $line): bool
    {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }

    public static function handleException(Throwable $exception): never
    {
        $isDebug = (bool) Config::get('app', 'debug', false);
        $code = (int) $exception->getCode();
        $statusCode = ($code >= 400 && $code <= 599) ? $code : 500;

        $errors = [];
        if ($isDebug) {
            $errors = [
                'exception' => get_class($exception),
                'detail' => $exception->getMessage(),
            ];
        }

        $message = $statusCode === 503
            ? $exception->getMessage()
            : ($isDebug ? $exception->getMessage() : 'An unexpected server error occurred.');

        Response::error($message, $statusCode, $errors);
    }
}
