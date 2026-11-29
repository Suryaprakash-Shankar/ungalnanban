<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\District;
use App\Services\Response;
use App\Services\Validator;

/**
 * Controller for GET /api/districts.
 */
final class DistrictController
{
    public function index(): never
    {
        $region = null;
        if (isset($_GET['region']) && is_string($_GET['region']) && trim($_GET['region']) !== '') {
            $region = Validator::sanitizeString($_GET['region'], 50);
            $allowedRegions = ['North', 'South', 'Central', 'West'];
            if (!in_array($region, $allowedRegions, true)) {
                Response::error('Invalid region filter. Allowed values: North, South, Central, West.', 422);
            }
        }

        $model = new District();
        $districts = $model->getAll($region);

        Response::success(
            'Tamil Nadu districts retrieved successfully',
            [
                'count' => count($districts),
                'districts' => $districts,
            ],
            200
        );
    }
}
