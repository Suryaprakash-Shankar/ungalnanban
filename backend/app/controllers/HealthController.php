<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\Response;

/**
 * Health check controller for GET /api/health.
 */
final class HealthController
{
    public function check(): never
    {
        Response::json([
            'success' => true,
            'message' => 'Ungalin Nanban API is running',
        ], 200);
    }
}
