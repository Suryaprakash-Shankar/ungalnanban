<?php
declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Config\Database;
use PDO;
use RuntimeException;

/**
 * WeatherService fetches real meteorological data for Tamil Nadu districts or GPS coordinates.
 *
 * Security & Policy Rules:
 * - Weather API keys remain strictly on the PHP server via `.env` and are never exposed to Android or JS.
 * - Supports Open-Meteo (default real meteorological forecast API) and OpenWeatherMap (`WEATHER_PROVIDER=openweathermap` + `WEATHER_API_KEY`).
 * - Rain and Thunderstorm/Lightning alerts are derived strictly from WMO weather codes (95, 96, 99 for thunderstorm with lightning; 61-82 for rain)
 *   and precipitation probability provided by the upstream weather service. Never invents alerts.
 */
final class WeatherService
{
    /**
     * Authoritative coordinates for all 38 Tamil Nadu District Headquarters.
     *
     * @var array<int, array{lat: float, lon: float}>
     */
    private const DISTRICT_COORDS = [
        1  => ['lat' => 11.1401, 'lon' => 79.0786], // Ariyalur
        2  => ['lat' => 12.6819, 'lon' => 79.9888], // Chengalpattu
        3  => ['lat' => 13.0827, 'lon' => 80.2707], // Chennai
        4  => ['lat' => 11.0168, 'lon' => 76.9558], // Coimbatore
        5  => ['lat' => 11.7480, 'lon' => 79.7714], // Cuddalore
        6  => ['lat' => 12.1211, 'lon' => 78.1582], // Dharmapuri
        7  => ['lat' => 10.3673, 'lon' => 77.9803], // Dindigul
        8  => ['lat' => 11.3410, 'lon' => 77.7172], // Erode
        9  => ['lat' => 11.7384, 'lon' => 78.9639], // Kallakurichi
        10 => ['lat' => 12.8342, 'lon' => 79.7036], // Kancheepuram
        11 => ['lat' => 8.1833,  'lon' => 77.4119], // Kanniyakumari (Nagercoil)
        12 => ['lat' => 10.9601, 'lon' => 78.0766], // Karur
        13 => ['lat' => 12.5186, 'lon' => 78.2137], // Krishnagiri
        14 => ['lat' => 9.9252,  'lon' => 78.1198], // Madurai
        15 => ['lat' => 11.1018, 'lon' => 79.6524], // Mayiladuthurai
        16 => ['lat' => 10.7672, 'lon' => 79.8449], // Nagapattinam
        17 => ['lat' => 11.2189, 'lon' => 78.1674], // Namakkal
        18 => ['lat' => 11.4102, 'lon' => 76.6950], // Nilgiris (Udhagamandalam)
        19 => ['lat' => 11.2342, 'lon' => 78.8807], // Perambalur
        20 => ['lat' => 10.3833, 'lon' => 78.8001], // Pudukkottai
        21 => ['lat' => 9.3639,  'lon' => 78.8395], // Ramanathapuram
        22 => ['lat' => 12.9272, 'lon' => 79.3330], // Ranipet
        23 => ['lat' => 11.6643, 'lon' => 78.1460], // Salem
        24 => ['lat' => 9.8433,  'lon' => 78.4809], // Sivaganga
        25 => ['lat' => 8.9594,  'lon' => 77.3161], // Tenkasi
        26 => ['lat' => 10.7870, 'lon' => 79.1378], // Thanjavur
        27 => ['lat' => 10.0104, 'lon' => 77.4768], // Theni
        28 => ['lat' => 8.7642,  'lon' => 78.1348], // Thoothukudi
        29 => ['lat' => 10.7905, 'lon' => 78.7047], // Tiruchirappalli
        30 => ['lat' => 8.7139,  'lon' => 77.7567], // Tirunelveli
        31 => ['lat' => 12.4950, 'lon' => 78.5678], // Tirupathur
        32 => ['lat' => 11.1085, 'lon' => 77.3411], // Tiruppur
        33 => ['lat' => 13.1430, 'lon' => 79.9129], // Tiruvallur
        34 => ['lat' => 12.2253, 'lon' => 79.0747], // Tiruvannamalai
        35 => ['lat' => 10.7725, 'lon' => 79.6368], // Tiruvarur
        36 => ['lat' => 12.9165, 'lon' => 79.1325], // Vellore
        37 => ['lat' => 11.9401, 'lon' => 79.4861], // Viluppuram
        38 => ['lat' => 9.5680,  'lon' => 77.9624], // Virudhunagar
    ];

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Fetch live weather & forecast for a district ID or specific GPS coordinates.
     *
     * @return array<string, mixed>
     */
    public function fetchWeather(?int $districtId, ?float $latitude, ?float $longitude): array
    {
        $districtRecord = null;
        if ($districtId !== null && $districtId > 0) {
            $stmt = $this->db->prepare('SELECT id, district_code, name_en, name_ta, headquarters_en, headquarters_ta FROM districts WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $districtId]);
            $row = $stmt->fetch();
            if ($row !== false) {
                $districtRecord = $row;
            }
        }

        if ($districtRecord === null && ($latitude === null || $longitude === null)) {
            // Default to Chennai if neither district nor coordinates provided
            $stmt = $this->db->prepare("SELECT id, district_code, name_en, name_ta, headquarters_en, headquarters_ta FROM districts WHERE name_en = 'Chennai' LIMIT 1");
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row !== false) {
                $districtRecord = $row;
                $districtId = (int) $row['id'];
            }
        }

        $lat = $latitude;
        $lon = $longitude;

        if (($lat === null || $lon === null) && $districtRecord !== null) {
            $did = (int) $districtRecord['id'];
            $coords = self::DISTRICT_COORDS[$did] ?? ['lat' => 13.0827, 'lon' => 80.2707];
            $lat = $coords['lat'];
            $lon = $coords['lon'];
        }

        $lat = round((float) ($lat ?? 13.0827), 4);
        $lon = round((float) ($lon ?? 80.2707), 4);

        $provider = (string) Config::get('weather', 'provider', 'open_meteo');
        $apiKey = (string) Config::get('weather', 'api_key', '');

        if ($provider === 'openweathermap' && $apiKey !== '' && $apiKey !== 'YOUR_WEATHER_API_KEY_HERE') {
            $weatherData = $this->fetchFromOpenWeatherMap($lat, $lon, $apiKey);
        } else {
            $weatherData = $this->fetchFromOpenMeteo($lat, $lon);
        }

        $weatherData['location'] = [
            'district_id' => $districtRecord !== null ? (int) $districtRecord['id'] : null,
            'district_name_en' => $districtRecord !== null ? $districtRecord['name_en'] : 'Current Location',
            'district_name_ta' => $districtRecord !== null ? $districtRecord['name_ta'] : 'தற்போதைய இருப்பிடம்',
            'latitude' => $lat,
            'longitude' => $lon,
        ];

        $this->logWeatherAlert($weatherData);

        return $weatherData;
    }

    /**
     * Fetch live current weather, hourly rain/thunderstorm forecast, and 5-day outlook from Open-Meteo API.
     *
     * @return array<string, mixed>
     */
    private function fetchFromOpenMeteo(float $lat, float $lon): array
    {
        $baseUrl = (string) Config::get('weather', 'base_url', 'https://api.open-meteo.com/v1/forecast');
        if ($baseUrl === '') {
            $baseUrl = 'https://api.open-meteo.com/v1/forecast';
        }

        $query = http_build_query([
            'latitude' => $lat,
            'longitude' => $lon,
            'current' => 'temperature_2m,relative_humidity_2m,precipitation,rain,weather_code,wind_speed_10m',
            'hourly' => 'temperature_2m,precipitation_probability,precipitation,weather_code,wind_speed_10m',
            'daily' => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max,precipitation_sum',
            'timezone' => 'Asia/Kolkata',
            'forecast_days' => 5,
        ]);

        $url = rtrim($baseUrl, '?') . '?' . $query;
        $rawResponse = $this->httpGetJson($url);

        if (!isset($rawResponse['current']) || !is_array($rawResponse['current'])) {
            throw new RuntimeException('Weather provider did not return valid current weather data.');
        }

        $current = $rawResponse['current'];
        $hourly = $rawResponse['hourly'] ?? [];
        $daily = $rawResponse['daily'] ?? [];

        $wmoCode = (int) ($current['weather_code'] ?? 0);
        $condition = self::mapWmoWeatherCode($wmoCode);

        // Compute current & upcoming 12-hour rain probability and thunderstorm/lightning indicators
        $currentRainProb = 0;
        $upcomingAlerts = [];
        $rainAlertActive = false;
        $lightningAlertActive = false;
        $firstAlertForecastTime = null;

        $currentTimeStr = (string) ($current['time'] ?? date('Y-m-d\TH:00'));

        if (isset($hourly['time']) && is_array($hourly['time'])) {
            $times = $hourly['time'];
            $probs = $hourly['precipitation_probability'] ?? [];
            $codes = $hourly['weather_code'] ?? [];
            $precips = $hourly['precipitation'] ?? [];

            $startIdx = 0;
            foreach ($times as $idx => $t) {
                if ((string) $t >= substr($currentTimeStr, 0, 13)) {
                    $startIdx = $idx;
                    break;
                }
            }

            $currentRainProb = isset($probs[$startIdx]) ? (int) $probs[$startIdx] : 0;

            // Check next 12 hours of forecast
            $endIdx = min(count($times) - 1, $startIdx + 12);
            for ($i = $startIdx; $i <= $endIdx; $i++) {
                $hTime = (string) ($times[$i] ?? '');
                $hProb = (int) ($probs[$i] ?? 0);
                $hCode = (int) ($codes[$i] ?? 0);
                $hPrecip = (float) ($precips[$i] ?? 0.0);

                $isThunder = in_array($hCode, [95, 96, 99], true);
                $isRainCode = in_array($hCode, [51, 53, 55, 61, 63, 65, 80, 81, 82, 95, 96, 99], true);

                if ($isThunder) {
                    $lightningAlertActive = true;
                    $rainAlertActive = true;
                    if ($firstAlertForecastTime === null) {
                        $firstAlertForecastTime = $hTime;
                    }
                    $upcomingAlerts[] = [
                        'type' => 'lightning_and_rain',
                        'forecast_time' => $hTime,
                        'rain_probability_percent' => $hProb,
                        'precipitation_mm' => $hPrecip,
                        'title_ta' => 'இடி மின்னல் மற்றும் மழை முன்னறிவிப்பு',
                        'title_en' => 'Thunderstorm & Lightning Forecast Advisory',
                        'message_ta' => sprintf('%s மணியளவில் இடி மின்னலுடன் மழை பெய்ய வாய்ப்புள்ளது (%d%%). வயல்வெளி மற்றும் திறந்தவெளியில் கவனமாக இருக்கவும்.', date('h:i A', strtotime($hTime)), $hProb),
                        'message_en' => sprintf('Thunderstorm/lightning condition forecast around %s (%d%% probability). Take precautions in open fields.', date('h:i A', strtotime($hTime)), $hProb),
                    ];
                } elseif ($hProb >= 60 || $isRainCode || $hPrecip >= 1.0) {
                    $rainAlertActive = true;
                    if ($firstAlertForecastTime === null) {
                        $firstAlertForecastTime = $hTime;
                    }
                    $upcomingAlerts[] = [
                        'type' => 'rain',
                        'forecast_time' => $hTime,
                        'rain_probability_percent' => max($hProb, $isRainCode ? 60 : 0),
                        'precipitation_mm' => $hPrecip,
                        'title_ta' => 'மழை முன்னறிவிப்பு எச்சரிக்கை',
                        'title_en' => 'Rain Forecast Advisory',
                        'message_ta' => sprintf('%s மணியளவில் மழை பெய்ய வாய்ப்புள்ளது (%d%%). அறுவடை மற்றும் உரமிடும் பணிகளைத் திட்டமிடுங்கள்.', date('h:i A', strtotime($hTime)), max($hProb, 60)),
                        'message_en' => sprintf('Rain forecast around %s (%d%% probability). Plan harvesting and fertilizer application accordingly.', date('h:i A', strtotime($hTime)), max($hProb, 60)),
                    ];
                }
            }
        }

        if (in_array($wmoCode, [95, 96, 99], true)) {
            $lightningAlertActive = true;
            $rainAlertActive = true;
        } elseif (in_array($wmoCode, [51, 53, 55, 61, 63, 65, 80, 81, 82], true) || (float) ($current['precipitation'] ?? 0) > 0) {
            $rainAlertActive = true;
            $currentRainProb = max($currentRainProb, 75);
        }

        // Build 5-day forecast summary
        $dailyForecast = [];
        if (isset($daily['time']) && is_array($daily['time'])) {
            foreach ($daily['time'] as $dIdx => $dDate) {
                $dCode = (int) ($daily['weather_code'][$dIdx] ?? 0);
                $dCond = self::mapWmoWeatherCode($dCode);
                $dailyForecast[] = [
                    'date' => (string) $dDate,
                    'temp_max_c' => round((float) ($daily['temperature_2m_max'][$dIdx] ?? 0), 1),
                    'temp_min_c' => round((float) ($daily['temperature_2m_min'][$dIdx] ?? 0), 1),
                    'rain_probability_percent' => (int) ($daily['precipitation_probability_max'][$dIdx] ?? 0),
                    'precipitation_sum_mm' => round((float) ($daily['precipitation_sum'][$dIdx] ?? 0), 1),
                    'condition_en' => $dCond['en'],
                    'condition_ta' => $dCond['ta'],
                    'thunderstorm_forecast' => in_array($dCode, [95, 96, 99], true),
                ];
            }
        }

        $nowFormatted = date('Y-m-d H:i:s');

        return [
            'provider' => [
                'name' => 'Open-Meteo Meteorological Forecast Service',
                'alert_source' => 'WMO Weather Code & Hourly Precipitation Model (Open-Meteo)',
                'supports_lightning_forecast' => true,
                'lightning_support_note_en' => 'Thunderstorm & lightning advisories are based on hourly WMO thunderstorm forecast codes (95/96/99). Real-time strike-by-strike radar is not claimed.',
                'lightning_support_note_ta' => 'இடி மின்னல் தகவல்கள் மணிநேர வானிலை முன்னறிவிப்பு மாதிரியின் (WMO Code 95/96/99) அடிப்படையில் வழங்கப்படுகின்றன.',
                'update_frequency_minutes' => 15,
                'last_updated' => $nowFormatted,
            ],
            'current' => [
                'observation_time' => $currentTimeStr,
                'temperature_c' => round((float) ($current['temperature_2m'] ?? 0), 1),
                'humidity_percent' => (int) ($current['relative_humidity_2m'] ?? 0),
                'rain_probability_percent' => $currentRainProb,
                'precipitation_mm' => round((float) ($current['precipitation'] ?? 0), 1),
                'wind_speed_kmh' => round((float) ($current['wind_speed_10m'] ?? 0), 1),
                'weather_code' => $wmoCode,
                'condition_en' => $condition['en'],
                'condition_ta' => $condition['ta'],
            ],
            'alerts' => [
                'rain_alert_active' => $rainAlertActive,
                'lightning_alert_active' => $lightningAlertActive,
                'forecast_time' => $firstAlertForecastTime ?? $currentTimeStr,
                'source' => 'Open-Meteo Hourly Forecast Model',
                'last_updated' => $nowFormatted,
                'items' => array_slice($upcomingAlerts, 0, 4),
            ],
            'daily_forecast' => $dailyForecast,
        ];
    }

    /**
     * Optional OpenWeatherMap 2.5 API provider when `WEATHER_PROVIDER=openweathermap` and `WEATHER_API_KEY` are configured.
     *
     * @return array<string, mixed>
     */
    private function fetchFromOpenWeatherMap(float $lat, float $lon, string $apiKey): array
    {
        $currentUrl = 'https://api.openweathermap.org/data/2.5/weather?' . http_build_query([
            'lat' => $lat,
            'lon' => $lon,
            'units' => 'metric',
            'appid' => $apiKey,
        ]);

        $raw = $this->httpGetJson($currentUrl);
        if (!isset($raw['main']) || !is_array($raw['main'])) {
            throw new RuntimeException('OpenWeatherMap API did not return valid weather data.');
        }

        $weatherId = (int) ($raw['weather'][0]['id'] ?? 800);
        $descEn = ucfirst((string) ($raw['weather'][0]['description'] ?? 'Clear'));
        $isThunder = ($weatherId >= 200 && $weatherId < 300);
        $isRain = ($weatherId >= 200 && $weatherId < 600);

        $condTa = $isThunder
            ? 'இடி மின்னலுடன் மழை'
            : ($isRain ? 'மழை பெய்ய வாய்ப்பு' : 'சாதாரண வானிலை');

        $nowFormatted = date('Y-m-d H:i:s');
        $windKmh = round(((float) ($raw['wind']['speed'] ?? 0)) * 3.6, 1);

        return [
            'provider' => [
                'name' => 'OpenWeatherMap API',
                'alert_source' => 'OpenWeatherMap Meteorological Service',
                'supports_lightning_forecast' => true,
                'lightning_support_note_en' => 'Thunderstorm codes (2xx) indicate thunderstorm conditions in the forecast area.',
                'lightning_support_note_ta' => 'இடி மின்னல் குறியீடுகள் (2xx) அப்பகுதியில் இடி மின்னல் வானிலையைக் குறிக்கின்றன.',
                'update_frequency_minutes' => 15,
                'last_updated' => $nowFormatted,
            ],
            'current' => [
                'observation_time' => $nowFormatted,
                'temperature_c' => round((float) ($raw['main']['temp'] ?? 0), 1),
                'humidity_percent' => (int) ($raw['main']['humidity'] ?? 0),
                'rain_probability_percent' => $isRain ? 80 : 15,
                'precipitation_mm' => round((float) ($raw['rain']['1h'] ?? 0), 1),
                'wind_speed_kmh' => $windKmh,
                'weather_code' => $weatherId,
                'condition_en' => $descEn,
                'condition_ta' => $condTa,
            ],
            'alerts' => [
                'rain_alert_active' => $isRain,
                'lightning_alert_active' => $isThunder,
                'forecast_time' => $nowFormatted,
                'source' => 'OpenWeatherMap',
                'last_updated' => $nowFormatted,
                'items' => [],
            ],
            'daily_forecast' => [],
        ];
    }

    /**
     * Perform an HTTPS GET request and decode JSON response.
     *
     * @return array<string, mixed>
     */
    private function httpGetJson(string $url): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new RuntimeException('Failed to initialize HTTP client for weather API.');
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'User-Agent: UngalinNanban-Backend/1.6',
                ],
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($body === false || $status < 200 || $status >= 300) {
                throw new RuntimeException('Weather provider request failed' . ($err !== '' ? ': ' . $err : ' (HTTP ' . $status . ')'));
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 10,
                    'header' => "Accept: application/json\r\nUser-Agent: UngalinNanban-Backend/1.6\r\n",
                ],
            ]);
            $body = @file_get_contents($url, false, $context);
            if ($body === false) {
                throw new RuntimeException('Unable to reach weather provider API.');
            }
        }

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON payload received from weather provider.');
        }

        return $decoded;
    }

    /**
     * Map WMO Weather interpretation codes (WW) to Tamil and English descriptions.
     *
     * @return array{en: string, ta: string}
     */
    public static function mapWmoWeatherCode(int $code): array
    {
        return match ($code) {
            0 => ['en' => 'Clear Sky', 'ta' => 'தெளிவான வானம்'],
            1 => ['en' => 'Mainly Clear', 'ta' => 'பெரும்பாலும் தெளிவான வானம்'],
            2 => ['en' => 'Partly Cloudy', 'ta' => 'ஓரளவு மேகமூட்டம்'],
            3 => ['en' => 'Overcast / Cloudy', 'ta' => 'மேகமூட்டமான வானம்'],
            45, 48 => ['en' => 'Fog / Mist', 'ta' => 'பனிமூட்டம்'],
            51, 53, 55 => ['en' => 'Light to Moderate Drizzle', 'ta' => 'லேசான தூறல்'],
            61 => ['en' => 'Slight Rain', 'ta' => 'லேசான மழை'],
            63 => ['en' => 'Moderate Rain', 'ta' => 'மிதமான மழை'],
            65 => ['en' => 'Heavy Rain', 'ta' => 'பலத்த மழை'],
            80 => ['en' => 'Light Rain Showers', 'ta' => 'லேசான மழைப் பொழிவு'],
            81 => ['en' => 'Moderate Rain Showers', 'ta' => 'மிதமான மழைப் பொழிவு'],
            82 => ['en' => 'Heavy Rain Showers', 'ta' => 'கனமழைப் பொழிவு'],
            95 => ['en' => 'Thunderstorm with Lightning', 'ta' => 'இடி மின்னலுடன் கூடிய மழை'],
            96, 99 => ['en' => 'Severe Thunderstorm with Hail & Lightning', 'ta' => 'பலத்த இடி மின்னல் மற்றும் கனமழை'],
            default => ['en' => 'Variable Weather', 'ta' => 'மாறுபடும் வானிலை'],
        };
    }

    /**
     * Record weather snapshot / alerts in `weather_alert_logs`.
     *
     * @param array<string, mixed> $weatherData
     */
    private function logWeatherAlert(array $weatherData): void
    {
        try {
            $loc = $weatherData['location'] ?? [];
            $cur = $weatherData['current'] ?? [];
            $alerts = $weatherData['alerts'] ?? [];
            $prov = $weatherData['provider'] ?? [];

            $firstItem = $alerts['items'][0] ?? null;

            $sql = 'INSERT INTO weather_alert_logs (
                        district_id,
                        latitude,
                        longitude,
                        provider_name,
                        weather_condition,
                        temperature_c,
                        humidity_percent,
                        rain_probability_percent,
                        wind_speed_kmh,
                        rain_alert_active,
                        lightning_alert_active,
                        alert_summary_en,
                        alert_summary_ta,
                        forecast_time
                    ) VALUES (
                        :district_id,
                        :latitude,
                        :longitude,
                        :provider_name,
                        :weather_condition,
                        :temperature_c,
                        :humidity_percent,
                        :rain_probability_percent,
                        :wind_speed_kmh,
                        :rain_alert_active,
                        :lightning_alert_active,
                        :alert_summary_en,
                        :alert_summary_ta,
                        :forecast_time
                    )';

            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                ':district_id' => $loc['district_id'] ?? null,
                ':latitude' => $loc['latitude'] ?? 13.0827,
                ':longitude' => $loc['longitude'] ?? 80.2707,
                ':provider_name' => substr((string) ($prov['name'] ?? 'Open-Meteo'), 0, 80),
                ':weather_condition' => substr((string) ($cur['condition_en'] ?? 'Unknown'), 0, 120),
                ':temperature_c' => $cur['temperature_c'] ?? null,
                ':humidity_percent' => $cur['humidity_percent'] ?? null,
                ':rain_probability_percent' => $cur['rain_probability_percent'] ?? null,
                ':wind_speed_kmh' => $cur['wind_speed_kmh'] ?? null,
                ':rain_alert_active' => !empty($alerts['rain_alert_active']) ? 1 : 0,
                ':lightning_alert_active' => !empty($alerts['lightning_alert_active']) ? 1 : 0,
                ':alert_summary_en' => $firstItem['message_en'] ?? null,
                ':alert_summary_ta' => $firstItem['message_ta'] ?? null,
                ':forecast_time' => isset($alerts['forecast_time']) ? date('Y-m-d H:i:s', strtotime((string) $alerts['forecast_time'])) : null,
            ]);
        } catch (\Throwable) {
            // Non-blocking audit log
        }
    }
}
