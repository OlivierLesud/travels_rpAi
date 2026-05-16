<?php
declare(strict_types=1);

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');

$BASE_DIR = __DIR__ . '/orbis_v2-master';

$SITES_FILE = $BASE_DIR . '/sites_extended.csv';
$CUSTOM_SITES_FILE = $BASE_DIR . '/custom_sites.csv';
$CUSTOM_EDGES_FILE = $BASE_DIR . '/custom_edges.csv';
$CUSTOM_ALIASES_FILE = $BASE_DIR . '/custom_aliases.csv';

function fail(string $message, int $status = 400, array $extra = array()): void {
    http_response_code($status);
    echo json_encode(array_merge(array('error' => $message), $extra), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function normalizeName(string $value): string {
    $value = trim($value);
    $value = mb_strtolower($value, 'UTF-8');

    $converted = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    if ($converted !== false) {
        $value = $converted;
    }

    $value = preg_replace('/[^a-z0-9]+/', '', $value);

    return $value ?? '';
}

function readCsvAssociative(string $file): array {
    if (!file_exists($file)) {
        return array();
    }

    $content = file_get_contents($file);

    if ($content === false || trim($content) === '') {
        return array();
    }

    $content = str_replace(array("\r\n", "\r"), "\n", $content);
    $lines = array_values(array_filter(explode("\n", $content), function ($line) {
        return trim($line) !== '';
    }));

    if (count($lines) < 2) {
        return array();
    }

    $headers = str_getcsv($lines[0]);
    $rows = array();

    for ($i = 1; $i < count($lines); $i++) {
        $data = str_getcsv($lines[$i]);

        if (count($data) < 2) {
            continue;
        }

        $row = array();

        foreach ($headers as $index => $header) {
            $row[$header] = $data[$index] ?? '';
        }

        $rows[] = $row;
    }

    return $rows;
}

function ensureCsvFile(string $file, array $headers): void {
    if (file_exists($file) && filesize($file) > 0) {
        return;
    }

    $handle = fopen($file, 'w');

    if (!$handle) {
        fail('Impossible de créer : ' . $file, 500);
    }

    fputcsv($handle, $headers);
    fclose($handle);
}

function appendCsvRow(string $file, array $row): void {
    $handle = fopen($file, 'a');

    if (!$handle) {
        fail('Impossible d’ouvrir en écriture : ' . $file, 500);
    }

    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        fail('Impossible de verrouiller : ' . $file, 500);
    }

    fputcsv($handle, $row);

    flock($handle, LOCK_UN);
    fclose($handle);
}

function haversineKm(float $lon1, float $lat1, float $lon2, float $lat2): float {
    $earthRadiusKm = 6371.0;

    $lat1Rad = deg2rad($lat1);
    $lat2Rad = deg2rad($lat2);
    $deltaLat = deg2rad($lat2 - $lat1);
    $deltaLon = deg2rad($lon2 - $lon1);

    $a = sin($deltaLat / 2) * sin($deltaLat / 2)
        + cos($lat1Rad) * cos($lat2Rad)
        * sin($deltaLon / 2) * sin($deltaLon / 2);

    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

    return $earthRadiusKm * $c;
}

function nextCustomId(array $customSites): int {
    $max = 60000;

    foreach ($customSites as $site) {
        if (isset($site['id']) && is_numeric($site['id'])) {
            $max = max($max, (int)$site['id']);
        }
    }

    return $max + 1;
}

function findDuplicateByLabel(array $sites, string $label): ?array {
    $needle = normalizeName($label);

    foreach ($sites as $site) {
        $siteLabel = (string)($site['label'] ?? '');

        if (normalizeName($siteLabel) === $needle) {
            return $site;
        }
    }

    return null;
}

function findNearestSites(array $sites, float $lon, float $lat, int $limit): array {
    $candidates = array();

    foreach ($sites as $site) {
        if (!isset($site['id'], $site['label'], $site['x'], $site['y'])) {
            continue;
        }

        $label = trim((string)$site['label']);

        if ($label === '' || normalizeName($label) === 'x') {
            continue;
        }

        if (!is_numeric($site['x']) || !is_numeric($site['y'])) {
            continue;
        }

        $siteLon = (float)$site['x'];
        $siteLat = (float)$site['y'];

        $distance = haversineKm($lon, $lat, $siteLon, $siteLat);

        $candidates[] = array(
            'id' => (string)$site['id'],
            'label' => $label,
            'province' => $site['province'] ?? null,
            'modern' => $site['modern'] ?? null,
            'x' => $siteLon,
            'y' => $siteLat,
            'distance_km' => $distance
        );
    }

    usort($candidates, function ($a, $b) {
        return $a['distance_km'] <=> $b['distance_km'];
    });

    return array_slice($candidates, 0, $limit);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Méthode POST obligatoire.', 405);
}

$payload = json_decode(file_get_contents('php://input'), true);

if (!is_array($payload)) {
    fail('JSON POST invalide.');
}

$cityName = trim((string)($payload['city_name'] ?? ''));
$latinName = trim((string)($payload['latin_name'] ?? ''));
$province = trim((string)($payload['province'] ?? ''));
$modernCountry = trim((string)($payload['modern_country'] ?? ''));
$lat = isset($payload['lat']) ? (float)$payload['lat'] : null;
$lon = isset($payload['lon']) ? (float)$payload['lon'] : null;
$rank = isset($payload['rank']) ? (int)$payload['rank'] : 70;
$connections = isset($payload['connections']) ? (int)$payload['connections'] : 3;
$kmPerDay = isset($payload['km_per_day']) ? (float)$payload['km_per_day'] : 40.0;
$aliases = is_array($payload['aliases'] ?? null) ? $payload['aliases'] : array();

if ($latinName === '') {
    fail('Nom antique / ORBIS manquant.');
}

if ($cityName === '') {
    $cityName = $latinName;
}

if ($lat === null || $lon === null || !is_finite($lat) || !is_finite($lon)) {
    fail('Latitude / longitude invalides.');
}

if ($connections < 1) {
    $connections = 1;
}

if ($connections > 8) {
    $connections = 8;
}

if ($kmPerDay <= 0) {
    $kmPerDay = 40.0;
}

ensureCsvFile($CUSTOM_SITES_FILE, array(
    'id', 'label', 'rank', 'x', 'y', 'cost', 'target', 'province', 'modern', 'custom'
));

ensureCsvFile($CUSTOM_EDGES_FILE, array(
    'from_id', 'to_id', 'type', 'duration_days', 'distance_km', 'note'
));

ensureCsvFile($CUSTOM_ALIASES_FILE, array(
    'orbis_label', 'fr', 'en', 'de', 'es', 'it'
));

$originalSites = readCsvAssociative($SITES_FILE);
$customSites = readCsvAssociative($CUSTOM_SITES_FILE);

$allSites = array_merge($originalSites, $customSites);

$duplicate = findDuplicateByLabel($allSites, $latinName);

if ($duplicate !== null) {
    fail('Cette ville existe déjà dans ORBIS/custom_sites.', 409, array(
        'existing' => $duplicate
    ));
}

$newId = nextCustomId($customSites);

$nearestSites = findNearestSites($originalSites, $lon, $lat, $connections);

if (count($nearestSites) === 0) {
    fail('Aucune ville ORBIS proche trouvée pour créer les connexions.', 500);
}

appendCsvRow($CUSTOM_SITES_FILE, array(
    $newId,
    $latinName,
    $rank,
    $lon,
    $lat,
    0,
    0,
    $province,
    $modernCountry,
    1
));

$aliasFr = trim((string)($aliases['fr'] ?? $cityName));
$aliasEn = trim((string)($aliases['en'] ?? $cityName));
$aliasDe = trim((string)($aliases['de'] ?? $cityName));
$aliasEs = trim((string)($aliases['es'] ?? $cityName));
$aliasIt = trim((string)($aliases['it'] ?? $cityName));

appendCsvRow($CUSTOM_ALIASES_FILE, array(
    $latinName,
    $aliasFr !== '' ? $aliasFr : $cityName,
    $aliasEn !== '' ? $aliasEn : $cityName,
    $aliasDe !== '' ? $aliasDe : $cityName,
    $aliasEs !== '' ? $aliasEs : $cityName,
    $aliasIt !== '' ? $aliasIt : $cityName
));

$createdEdges = array();

foreach ($nearestSites as $near) {
    $distanceKm = (float)$near['distance_km'];
    $durationDays = $distanceKm / $kmPerDay;

    appendCsvRow($CUSTOM_EDGES_FILE, array(
        $newId,
        $near['id'],
        'road',
        round($durationDays, 3),
        round($distanceKm, 2),
        'auto-nearest'
    ));

    $createdEdges[] = array(
        'from_id' => (string)$newId,
        'to_id' => $near['id'],
        'to_label' => $near['label'],
        'distance_km' => round($distanceKm, 2),
        'duration_days' => round($durationDays, 3)
    );
}

echo json_encode(array(
    'ok' => true,
    'created_site' => array(
        'id' => (string)$newId,
        'label' => $latinName,
        'fr' => $aliasFr,
        'en' => $aliasEn,
        'de' => $aliasDe,
        'es' => $aliasEs,
        'it' => $aliasIt,
        'lat' => $lat,
        'lon' => $lon,
        'province' => $province,
        'modern' => $modernCountry
    ),
    'created_edges' => $createdEdges,
    'files_updated' => array(
        basename($CUSTOM_SITES_FILE),
        basename($CUSTOM_EDGES_FILE),
        basename($CUSTOM_ALIASES_FILE)
    )
), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);