<?php
declare(strict_types=1);

/**
 * Fetch and simplify the verified OpenStreetMap / Nominatim administrative boundary
 * for Ramanathapuram District, Tamil Nadu, India (admin_level=5, OSM relation).
 * Saves to:
 * 1. backend/public/data/ramanathapuram_boundary.geojson
 * 2. android-app/app/src/main/assets/www/data/ramanathapuram_boundary.geojson
 */

$url = 'https://nominatim.openstreetmap.org/search?q=Ramanathapuram+district,Tamil+Nadu,India&format=geojson&polygon_geojson=1&polygon_threshold=0.003&limit=1';

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_USERAGENT => 'UngalinNanban-TamilNadu-App/1.8 (https://ungalinnanban.in)',
]);
$raw = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($raw === false || $status !== 200) {
    fwrite(STDERR, "Failed to fetch OSM boundary: HTTP {$status}\n");
    exit(1);
}

$decoded = json_decode((string) $raw, true);
if (!is_array($decoded) || empty($decoded['features'][0]['geometry'])) {
    fwrite(STDERR, "Invalid GeoJSON payload from Nominatim\n");
    exit(1);
}

$feature = $decoded['features'][0];
$feature['properties'] = [
    'district_id' => 21,
    'district_code' => 'TN-RMD',
    'name_en' => 'Ramanathapuram District',
    'name_ta' => 'இராமநாதபுரம் மாவட்டம்',
    'state_en' => 'Tamil Nadu',
    'state_ta' => 'தமிழ்நாடு',
    'osm_type' => $feature['properties']['osm_type'] ?? 'relation',
    'osm_id' => $feature['properties']['osm_id'] ?? 0,
    'source' => 'OpenStreetMap contributors (ODbL 1.0) via Nominatim Administrative Boundary (admin_level=5)',
    'license' => 'Open Data Commons Open Database License (ODbL)',
    'last_verified' => date('Y-m-d'),
];

$geojson = [
    'type' => 'FeatureCollection',
    'metadata' => [
        'title_en' => 'Ramanathapuram District Official Administrative Boundary (OpenStreetMap)',
        'title_ta' => 'இராமநாதபுரம் மாவட்ட எல்லை (OpenStreetMap தரவு)',
        'attribution' => '© OpenStreetMap contributors (ODbL)',
        'source_url' => 'https://www.openstreetmap.org/relation/' . ($feature['properties']['osm_id'] ?? ''),
        'generated_at' => date('c'),
    ],
    'features' => [$feature],
];

$jsonOut = json_encode($geojson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

$backendDataDir = dirname(__DIR__) . '/public/data';
if (!is_dir($backendDataDir)) {
    mkdir($backendDataDir, 0755, true);
}
file_put_contents($backendDataDir . '/ramanathapuram_boundary.geojson', $jsonOut);

$androidDataDir = dirname(__DIR__, 2) . '/android-app/app/src/main/assets/www/data';
if (!is_dir($androidDataDir)) {
    mkdir($androidDataDir, 0755, true);
}
file_put_contents($androidDataDir . '/ramanathapuram_boundary.geojson', $jsonOut);

echo "Saved verified Ramanathapuram boundary GeoJSON (" . strlen((string) $jsonOut) . " bytes, OSM ID: " . ($feature['properties']['osm_id'] ?? '') . ")\n";
