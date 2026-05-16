<?php
header('Content-Type: text/plain; charset=utf-8');

$baseDir = __DIR__ . '/orbis_v2-master';
$file = $baseDir . '/base_routes.geojson';

echo "FILE: " . $file . "\n";
echo "EXISTS: " . (file_exists($file) ? "YES" : "NO") . "\n";
echo "SIZE: " . (file_exists($file) ? filesize($file) : 0) . " bytes\n\n";

$content = file_get_contents($file);
$data = json_decode($content, true);

echo "JSON error: " . json_last_error_msg() . "\n\n";

if (!is_array($data)) {
    echo "JSON non lisible.\n";
    exit;
}

echo "Top-level keys:\n";
print_r(array_keys($data));

echo "\nType:\n";
print_r($data['type'] ?? null);

echo "\nFeatures count:\n";
echo isset($data['features']) && is_array($data['features']) ? count($data['features']) : "NO FEATURES";
echo "\n\n";

echo "--- First 10 feature properties ---\n";

if (isset($data['features']) && is_array($data['features'])) {
    for ($i = 0; $i < min(10, count($data['features'])); $i++) {
        echo "\nFEATURE $i\n";
        print_r($data['features'][$i]['properties'] ?? null);
    }
}

echo "\n--- Search source/target Roma/Lutetia ids ---\n";

$ids = array('50327', '50242');

foreach ($ids as $id) {
    echo "\nID $id\n";
    $found = 0;

    foreach ($data['features'] as $feature) {
        $props = $feature['properties'] ?? array();

        $values = array_map('strval', $props);

        if (in_array($id, $values, true)) {
            $found++;

            if ($found <= 10) {
                print_r($props);
            }
        }
    }

    echo "Total occurrences in properties: " . $found . "\n";
}