<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\Response;
use App\Services\Validator;
use App\Services\WeatherService;
use Throwable;

/**
 * WeatherController serves real weather forecast and rain/lightning alerts via GET /api/weather.
 */
final class WeatherController
{
    /**
     * GET /api/weather?district_id=3
     * or GET /api/weather?latitude=13.0827&longitude=80.2707
     */
    public function show(): never
    {
        $districtId = null;
        if (!empty($_GET['district_id']) && is_numeric($_GET['district_id'])) {
            $districtId = max(1, (int) $_GET['district_id']);
        }

        $latitude = null;
        $longitude = null;
        if (isset($_GET['latitude'], $_GET['longitude']) && $_GET['latitude'] !== '' && $_GET['longitude'] !== '') {
            if (!Validator::validateLatitude($_GET['latitude']) || !Validator::validateLongitude($_GET['longitude'])) {
                Response::error('Invalid latitude or longitude coordinates.', 422);
            }
            $latitude = (float) $_GET['latitude'];
            $longitude = (float) $_GET['longitude'];
        }

        // Simulate failure test parameter for automated testing of error display
        if (!empty($_GET['simulate_error'])) {
            Response::error('வானிலை சேவை தற்போது கிடைக்கவில்லை. (Weather provider unavailable.)', 503);
        }

        try {
            $service = new WeatherService();
            $data = $service->fetchWeather($districtId, $latitude, $longitude);
            Response::success('Weather and forecast retrieved.', $data);
        } catch (Throwable $e) {
            Response::error(
                'வானிலை தகவலைப் பெற முடியவில்லை. சற்று கழித்து மீண்டும் முயற்சிக்கவும். (Unable to retrieve live weather from provider: ' . $e->getMessage() . ')',
                503
            );
        }
    }
}
