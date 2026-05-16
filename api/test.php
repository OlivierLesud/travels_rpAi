<?php
header('Content-Type: text/plain; charset=utf-8');

echo "PHP version: " . PHP_VERSION . "\n";
echo "__DIR__: " . __DIR__ . "\n";
echo "dirname(__DIR__): " . dirname(__DIR__) . "\n\n";

/*
  Votre dossier orbis_v2-master est ici :
  travels_rpAi/api/orbis_v2-master/

  Comme test.php est dans :
  travels_rpAi/api/test.php

  On utilise donc __DIR__.
*/
$baseDir = __DIR__ . '/orbis_v2-master';

echo "BASE_DIR: " . $baseDir . "\n";
echo "BASE_DIR exists: " . (is_dir($baseDir) ? 'YES' : 'NO') . "\n\n";

$sitesFile = $baseDir . '/sites_extended.csv';
$sitesSimpleFile = $baseDir . '/sites.csv';
$routesFile = $baseDir . '/query2.json';

echo "sites_extended.csv exists: " . (file_exists($sitesFile) ? 'YES' : 'NO') . "\n";
echo "sites.csv exists: " . (file_exists($sitesSimpleFile) ? 'YES' : 'NO') . "\n";
echo "query2.json exists: " . (file_exists($routesFile) ? 'YES' : 'NO') . "\n\n";

if (file_exists($sitesFile)) {
    echo "sites_extended.csv size: " . filesize($sitesFile) . " bytes\n";
}

if (file_exists($sitesSimpleFile)) {
    echo "sites.csv size: " . filesize($sitesSimpleFile) . " bytes\n";
}

if (file_exists($routesFile)) {
    echo "query2.json size: " . filesize($routesFile) . " bytes\n";
}

echo "\nMemory limit: " . ini_get('memory_limit') . "\n";
echo "Max execution time: " . ini_get('max_execution_time') . " seconds\n";

echo "\n--- Test lecture sites_extended.csv ---\n";

if (file_exists($sitesFile)) {
    $lines = file($sitesFile);

    if ($lines === false) {
        echo "Impossible de lire sites_extended.csv\n";
    } else {
        echo "Nombre de lignes lues : " . count($lines) . "\n";
        echo "Premières lignes :\n";
        echo implode("", array_slice($lines, 0, 5));
    }
} else {
    echo "sites_extended.csv introuvable\n";
}

echo "\n--- Test lecture query2.json ---\n";

if (file_exists($routesFile)) {
    $jsonStart = file_get_contents($routesFile, false, null, 0, 500);

    if ($jsonStart === false) {
        echo "Impossible de lire query2.json\n";
    } else {
        echo "Début du fichier query2.json :\n";
        echo $jsonStart . "\n";
    }
} else {
    echo "query2.json introuvable\n";
}