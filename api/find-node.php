<?php
header('Content-Type: text/plain; charset=utf-8');

$baseDir = __DIR__ . '/orbis_v2-master';
$needle = '50242'; // Lutetia

$files = scandir($baseDir);

foreach ($files as $file) {
    if ($file === '.' || $file === '..') {
        continue;
    }

    $path = $baseDir . '/' . $file;

    if (!is_file($path)) {
        continue;
    }

    $content = file_get_contents($path);

    if ($content !== false && strpos($content, $needle) !== false) {
        echo "Trouvé dans : " . $file . " (" . filesize($path) . " bytes)\n";
    }
}