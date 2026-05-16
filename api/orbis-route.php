<?php
declare(strict_types=1);

/*
  À garder pendant les tests.
  Quand tout fonctionne, vous pourrez mettre display_errors à 0.
*/
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

ini_set('memory_limit', '512M');

header('Content-Type: application/json; charset=utf-8');

/*
  Structure actuelle :

  travels_rpAi/
    api/
      orbis-route.php
      orbis_v2-master/
        sites_extended.csv
        base_routes.geojson
*/
$BASE_DIR = __DIR__ . '/orbis_v2-master';

$SITES_FILE = $BASE_DIR . '/sites_extended.csv';
$ROUTES_FILES = array(
    $BASE_DIR . '/base_routes.geojson',
    $BASE_DIR . '/new_routes.geojson',
);
$ALIASES_FILE = $BASE_DIR . '/aliases.csv';

$CUSTOM_SITES_FILE = $BASE_DIR . '/custom_sites.csv';
$CUSTOM_EDGES_FILE = $BASE_DIR . '/custom_edges.csv';
$CUSTOM_ALIASES_FILE = $BASE_DIR . '/custom_aliases.csv';

function fail(string $message, int $status = 400, array $extra = array()): void {
    http_response_code($status);

    echo json_encode(array_merge(array(
        'error' => $message
    ), $extra), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

    exit;
}


function readCsvAssociative(string $file): array {
    if (!file_exists($file)) {
        fail('Fichier CSV introuvable : ' . $file, 500);
    }

    $content = file_get_contents($file);

    if ($content === false) {
        fail('Impossible de lire le fichier CSV : ' . $file, 500);
    }

    /*
      Les CSV d’ORBIS peuvent utiliser \r comme retour ligne.
      On normalise tout en \n.
    */
    $content = str_replace(array("\r\n", "\r"), "\n", $content);

    $lines = explode("\n", $content);
    $lines = array_values(array_filter($lines, function ($line) {
        return trim($line) !== '';
    }));

    if (count($lines) < 2) {
        fail('CSV vide ou invalide : ' . $file, 500);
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

function readAliases(string $file): array {
    if (!file_exists($file)) {
        return array();
    }

    $content = file_get_contents($file);

    if ($content === false) {
        return array();
    }

    $content = str_replace(array("\r\n", "\r"), "\n", $content);

    $lines = explode("\n", $content);
    $lines = array_values(array_filter($lines, function ($line) {
        return trim($line) !== '';
    }));

    if (count($lines) < 2) {
        return array();
    }

    $headers = str_getcsv($lines[0]);
    $aliases = array();

    for ($i = 1; $i < count($lines); $i++) {
        $data = str_getcsv($lines[$i]);

        if (count($data) < 2) {
            continue;
        }

        $row = array();

        foreach ($headers as $index => $header) {
            $row[$header] = $data[$index] ?? '';
        }

        if (!empty($row['orbis_label'])) {
            $label = $row['orbis_label'];

            $aliases[$label] = array(
                'fr' => $row['fr'] ?? $label,
                'en' => $row['en'] ?? $label,
                'de' => $row['de'] ?? $label,
                'es' => $row['es'] ?? $label,
                'it' => $row['it'] ?? $label
            );
        }
    }

    return $aliases;
}


function readJson(string $file): array {
    if (!file_exists($file)) {
        fail('Fichier JSON introuvable : ' . $file, 500);
    }

    $content = file_get_contents($file);

    if ($content === false) {
        fail('Impossible de lire le fichier JSON : ' . $file, 500);
    }

    $json = json_decode($content, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        fail('JSON invalide : ' . json_last_error_msg(), 500);
    }

    if (!is_array($json)) {
        fail('Le JSON lu n’est pas un objet ou un tableau.', 500);
    }

    return $json;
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


function findSite(array $sites, string $name, array $aliases = array()): array {
    $needle = normalizeName($name);
    $suggestions = array();

    foreach ($sites as $site) {
        $label = (string)($site['label'] ?? '');
        $normalizedLabel = normalizeName($label);

        /*
          1. Recherche directe dans le nom ORBIS :
          Londinium, Roma, Alexandria, etc.
        */
        if ($normalizedLabel === $needle) {
            return $site;
        }

        /*
          2. Recherche dans aliases.csv :
          fr, en, de, es, it
        */
        if (isset($aliases[$label])) {
            foreach ($aliases[$label] as $lang => $translatedName) {
                $translatedName = (string)$translatedName;

                if ($translatedName === '') {
                    continue;
                }

                $normalizedTranslated = normalizeName($translatedName);

                if ($normalizedTranslated === $needle) {
                    return $site;
                }

                /*
                  Gestion des noms du type :
                  "Ostie / Portus"
                  "Nicomedia / Izmit"
                  "Hippo Regius / Annaba"
                */
                $parts = preg_split('/\s*\/\s*/', $translatedName);

                if (is_array($parts)) {
                    foreach ($parts as $part) {
                        if (normalizeName($part) === $needle) {
                            return $site;
                        }
                    }
                }
            }
        }

        /*
          Suggestions approximatives.
        */
        if (
            $needle !== ''
            && (
                strpos($normalizedLabel, $needle) !== false
                || strpos($needle, $normalizedLabel) !== false
            )
        ) {
            $suggestions[] = array(
                'id' => $site['id'] ?? null,
                'label' => $label,
                'province' => $site['province'] ?? null,
                'modern' => $site['modern'] ?? null
            );
        }
    }

    fail('Ville introuvable : ' . $name, 404, array(
        'suggestions' => array_slice($suggestions, 0, 20)
    ));
}


function sitesById(array $sites): array {
    $map = array();

    foreach ($sites as $site) {
        if (!isset($site['id'])) {
            continue;
        }

        $map[(string)$site['id']] = $site;
    }

    return $map;
}


function getWeight(array $props, string $criterion, string $mode): float {
    /*
      Format base_routes.geojson :

      gid = id du segment
      sid = source id
      tid = target id
      t   = type, ex : road
      e   = valeur de coût/durée ORBIS
      s   = valeur de durée/vitesse ORBIS

      Pour une première version :
      - fastest  : s si disponible, sinon e
      - cheapest : e si disponible, sinon s
      - shortest : s, car base_routes.geojson ne fournit pas de longueur réelle en km
    */
    if (isset($props['sid']) && isset($props['tid'])) {
        $e = isset($props['e']) ? (float)$props['e'] : INF;
        $s = isset($props['s']) ? (float)$props['s'] : INF;

        if ($criterion === 'cheapest') {
            return is_finite($e) ? $e : $s;
        }

        if ($criterion === 'shortest') {
            return is_finite($s) ? $s : $e;
        }

        // fastest
        return is_finite($s) ? $s : $e;
    }

    /*
      Compatibilité avec query2.json, si vous le réutilisez plus tard.
    */
    if (isset($props['source']) && isset($props['target'])) {
        if ($criterion === 'fastest') {
            return isset($props['segmentduration']) ? (float)$props['segmentduration'] : INF;
        }

        if ($criterion === 'shortest') {
            return isset($props['segmentlength']) ? (float)$props['segmentlength'] : INF;
        }

        if ($criterion === 'cheapest') {
            if ($mode === 'foot') {
                $expenseKey = 'segmentexpense_w';
            } elseif ($mode === 'cart') {
                $expenseKey = 'segmentexpense_c';
            } else {
                $expenseKey = 'segmentexpense_d';
            }

            return isset($props[$expenseKey]) ? (float)$props[$expenseKey] : INF;
        }
    }

    return INF;
}


function getDurationDays(array $props, string $mode): float {
    /*
      Pour base_routes.geojson, on utilise s comme approximation de durée.
    */
    if (isset($props['sid']) && isset($props['tid'])) {
        if (isset($props['s'])) {
            return (float)$props['s'];
        }

        if (isset($props['e'])) {
            return (float)$props['e'];
        }

        return 0.0;
    }

    /*
      Pour query2.json.
    */
    if (isset($props['segmentduration'])) {
        return (float)$props['segmentduration'];
    }

    return 0.0;
}


function getRouteType(array $props): string {
    if (isset($props['t'])) {
        return (string)$props['t'];
    }

    if (isset($props['segment_type'])) {
        return (string)$props['segment_type'];
    }

    return '';
}


function getSourceTarget(array $props): ?array {
    /*
      base_routes.geojson
    */
    if (isset($props['sid']) && isset($props['tid'])) {
        return array(
            'source' => (string)$props['sid'],
            'target' => (string)$props['tid']
        );
    }

    /*
      query2.json
    */
    if (isset($props['source']) && isset($props['target'])) {
        return array(
            'source' => (string)$props['source'],
            'target' => (string)$props['target']
        );
    }

    return null;
}


function shouldAddReverseEdge(string $type): bool {
    /*
      base_routes.geojson encode souvent les routes dans un seul sens.
      Pour pouvoir faire Roma → Lutetia, on rend les routes terrestres bidirectionnelles.
    */
    $bidirectionalTypes = array(
        'road',
        'coastal',
        'ferry',
        'overseas',
        'transferc',
        'transfero',
        'transferf',
        'transferr'
    );

    return in_array($type, $bidirectionalTypes, true);
}


function buildGraph(array $geojson, string $criterion, string $mode): array {
    if (($geojson['type'] ?? '') !== 'FeatureCollection') {
        fail('Le fichier de routes n’est pas un GeoJSON FeatureCollection.', 500, array(
            'type_found' => $geojson['type'] ?? null
        ));
    }

    if (!isset($geojson['features']) || !is_array($geojson['features'])) {
        fail('Aucune propriété features trouvée dans le fichier de routes.', 500);
    }

    $graph = array();
    $edgeCount = 0;

    foreach ($geojson['features'] as $feature) {
        if (!is_array($feature)) {
            continue;
        }

        $props = $feature['properties'] ?? array();
        $sourceTarget = getSourceTarget($props);

        if ($sourceTarget === null) {
            continue;
        }

        $source = $sourceTarget['source'];
        $target = $sourceTarget['target'];

        $type = getRouteType($props);
        $weight = getWeight($props, $criterion, $mode);

        if (!is_finite($weight)) {
            continue;
        }

        $duration = getDurationDays($props, $mode);

        $segmentId = null;
        if (isset($props['gid'])) {
            $segmentId = $props['gid'];
        } elseif (isset($props['segment_id'])) {
            $segmentId = $props['segment_id'];
        }

        $edge = array(
            'source' => $source,
            'target' => $target,
            'weight' => $weight,
            'duration_days' => $duration,
            'length_km' => isset($props['segmentlength']) ? (float)$props['segmentlength'] : null,
            'type' => $type,
            'segment_id' => $segmentId,
            'expense_w' => isset($props['segmentexpense_w']) ? (float)$props['segmentexpense_w'] : null,
            'expense_d' => isset($props['segmentexpense_d']) ? (float)$props['segmentexpense_d'] : null,
            'expense_c' => isset($props['segmentexpense_c']) ? (float)$props['segmentexpense_c'] : null,
            'raw_properties' => $props,
            'geometry' => $feature['geometry'] ?? null
        );

        if (!isset($graph[$source])) {
            $graph[$source] = array();
        }

        $graph[$source][] = $edge;
        $edgeCount++;

        if (shouldAddReverseEdge($type)) {
            $reverse = $edge;
            $reverse['source'] = $target;
            $reverse['target'] = $source;

            if (
                isset($reverse['geometry']['coordinates'])
                && is_array($reverse['geometry']['coordinates'])
            ) {
                $reverse['geometry']['coordinates'] = array_reverse($reverse['geometry']['coordinates']);
            }

            if (!isset($graph[$target])) {
                $graph[$target] = array();
            }

            $graph[$target][] = $reverse;
            $edgeCount++;
        }
    }

    return array(
        'graph' => $graph,
        'edge_count' => $edgeCount
    );
}


function dijkstra(array $graph, string $start, string $end): array {
    $dist = array($start => 0.0);
    $previous = array();
    $visited = array();

    while (true) {
        $current = null;
        $currentDist = INF;

        foreach ($dist as $node => $distance) {
            if (!isset($visited[$node]) && $distance < $currentDist) {
                $current = $node;
                $currentDist = $distance;
            }
        }

        if ($current === null) {
            break;
        }

        if ($current === $end) {
            break;
        }

        $visited[$current] = true;

        if (!isset($graph[$current])) {
            continue;
        }

        foreach ($graph[$current] as $edge) {
            $next = $edge['target'];
            $newDistance = $currentDist + $edge['weight'];

            if (!isset($dist[$next]) || $newDistance < $dist[$next]) {
                $dist[$next] = $newDistance;
                $previous[$next] = array(
                    'node' => $current,
                    'edge' => $edge
                );
            }
        }
    }

    if (!isset($dist[$end])) {
        return array(
            'found' => false,
            'total_weight' => null,
            'edges' => array()
        );
    }

    $path = array();
    $current = $end;

    while (isset($previous[$current])) {
        array_unshift($path, $previous[$current]['edge']);
        $current = $previous[$current]['node'];
    }

    return array(
        'found' => true,
        'total_weight' => $dist[$end],
        'edges' => $path
    );
}


function translatedNodeName(string $nodeId, array $sitesById, array $aliases, string $lang): ?string {
    if (!isset($sitesById[$nodeId]['label'])) {
        return null;
    }

    $latinLabel = $sitesById[$nodeId]['label'];

    if (
        isset($aliases[$latinLabel])
        && isset($aliases[$latinLabel][$lang])
        && $aliases[$latinLabel][$lang] !== ''
    ) {
        return $aliases[$latinLabel][$lang];
    }

    return $latinLabel;
}

function latinNodeName(string $nodeId, array $sitesById): ?string {
    if (isset($sitesById[$nodeId]['label'])) {
        return $sitesById[$nodeId]['label'];
    }

    return null;
}


function buildSteps(array $edges, array $sitesById, array $aliases, string $lang): array {
    $steps = array();

    foreach ($edges as $edge) {
        $steps[] = array(
            'from_id' => $edge['source'],
            'to_id' => $edge['target'],

            'from' => translatedNodeName($edge['source'], $sitesById, $aliases, $lang),
            'to' => translatedNodeName($edge['target'], $sitesById, $aliases, $lang),

            'from_latin' => latinNodeName($edge['source'], $sitesById),
            'to_latin' => latinNodeName($edge['target'], $sitesById),

            'transport' => $edge['type'],
            'segment_id' => $edge['segment_id'],
            'distance_km' => $edge['length_km'],
            'duration_days' => $edge['duration_days'],
            'weight' => $edge['weight'],
            'raw_properties' => $edge['raw_properties']
        );
    }

    return $steps;
}

function addCustomEdgesToGraph(array &$graph, int &$edgeCount, string $file): void {
    if (!file_exists($file)) {
        return;
    }

    $edges = readCsvAssociative($file);

    foreach ($edges as $row) {
        if (!isset($row['from_id'], $row['to_id'])) {
            continue;
        }

        $from = (string)$row['from_id'];
        $to = (string)$row['to_id'];
        $duration = isset($row['duration_days']) ? (float)$row['duration_days'] : 1.0;
        $distance = isset($row['distance_km']) && $row['distance_km'] !== ''
            ? (float)$row['distance_km']
            : null;

        $edge = array(
            'source' => $from,
            'target' => $to,
            'weight' => $duration,
            'duration_days' => $duration,
            'length_km' => $distance,
            'type' => $row['type'] ?? 'custom',
            'segment_id' => 'custom',
            'expense_w' => null,
            'expense_d' => null,
            'expense_c' => null,
            'raw_properties' => array(
                'generated' => true,
                'type' => 'custom_edge',
                'note' => $row['note'] ?? ''
            ),
            'geometry' => null
        );

        if (!isset($graph[$from])) {
            $graph[$from] = array();
        }

        $graph[$from][] = $edge;

        $reverse = $edge;
        $reverse['source'] = $to;
        $reverse['target'] = $from;

        if (!isset($graph[$to])) {
            $graph[$to] = array();
        }

        $graph[$to][] = $reverse;

        $edgeCount += 2;
    }
}


/*
  Paramètres GET
*/
$from = trim($_GET['from'] ?? '');
$to = trim($_GET['to'] ?? '');
$month = (int)($_GET['month'] ?? 0);
$mode = trim($_GET['mode'] ?? 'horse');
$criterion = trim($_GET['criterion'] ?? 'fastest');

if ($from === '' || $to === '') {
    fail('Paramètres obligatoires : from et to.');
}

if ($month < 1 || $month > 12) {
    fail('Le paramètre month doit être compris entre 1 et 12.');
}

if (!in_array($mode, array('foot', 'horse', 'cart'), true)) {
    fail('Mode invalide. Utilisez foot, horse ou cart.');
}

if (!in_array($criterion, array('fastest', 'shortest', 'cheapest'), true)) {
    fail('Critère invalide. Utilisez fastest, shortest ou cheapest.');
}


/*
  Chargement des données
*/
$aliases = readAliases($ALIASES_FILE);
$customAliases = readAliases($CUSTOM_ALIASES_FILE);
$aliases = array_merge($aliases, $customAliases);
$sites = array_merge(
    readCsvAssociative($SITES_FILE),
    readCsvAssociative($CUSTOM_SITES_FILE)
);
$sitesById = sitesById($sites);


$lang = $_GET['lang'] ?? 'fr';

if (!in_array($lang, array('fr', 'en', 'de', 'es', 'it'), true)) {
    $lang = 'fr';
}

$startSite = findSite($sites, $from, $aliases);
$endSite = findSite($sites, $to, $aliases);

$startId = (string)$startSite['id'];
$endId = (string)$endSite['id'];

$graph = array();
$edgeCount = 0;
$loadedRouteFiles = array();

foreach ($ROUTES_FILES as $routeFile) {
    $routes = readJson($routeFile);
    $graphInfo = buildGraph($routes, $criterion, $mode);

    foreach ($graphInfo['graph'] as $nodeId => $edges) {
        if (!isset($graph[$nodeId])) {
            $graph[$nodeId] = array();
        }

        foreach ($edges as $edge) {
            $graph[$nodeId][] = $edge;
        }
    }

    $edgeCount += $graphInfo['edge_count'];
    $loadedRouteFiles[] = basename($routeFile);
}
foreach ($sites as $site) {
    if (!isset($site['id'])) {
        continue;
    }

    $siteId = (string)$site['id'];

    $technicalNodes = array(
        '1' . $siteId,
        '2' . $siteId,
        '3' . $siteId,
        '4' . $siteId
    );

    foreach ($technicalNodes as $technicalId) {
        if (!isset($graph[$technicalId])) {
            continue;
        }

        if (!isset($graph[$siteId])) {
            $graph[$siteId] = array();
        }

        $graph[$siteId][] = array(
            'source' => $siteId,
            'target' => $technicalId,
            'weight' => 0.0,
            'duration_days' => 0.0,
            'length_km' => null,
            'type' => 'transfer',
            'segment_id' => null,
            'expense_w' => null,
            'expense_d' => null,
            'expense_c' => null,
            'raw_properties' => array(
                'generated' => true,
                'type' => 'site_to_technical_transfer'
            ),
            'geometry' => null
        );

        $graph[$technicalId][] = array(
            'source' => $technicalId,
            'target' => $siteId,
            'weight' => 0.0,
            'duration_days' => 0.0,
            'length_km' => null,
            'type' => 'transfer',
            'segment_id' => null,
            'expense_w' => null,
            'expense_d' => null,
            'expense_c' => null,
            'raw_properties' => array(
                'generated' => true,
                'type' => 'technical_to_site_transfer'
            ),
            'geometry' => null
        );

        $edgeCount += 2;
    }
}

addCustomEdgesToGraph($graph, $edgeCount, $CUSTOM_EDGES_FILE);

/*
  Calcul du chemin
*/
$endCandidates = array(
    $endId,
    '1' . $endId,
    '2' . $endId,
    '3' . $endId,
    '4' . $endId
);

$bestResult = null;
$bestEndNode = null;

foreach ($endCandidates as $candidateEnd) {
    $candidateResult = dijkstra($graph, $startId, $candidateEnd);

    if ($candidateResult['found']) {
        if ($bestResult === null || $candidateResult['total_weight'] < $bestResult['total_weight']) {
            $bestResult = $candidateResult;
            $bestEndNode = $candidateEnd;
        }
    }
}

if ($bestResult !== null) {
    $result = $bestResult;
} else {
    $result = array(
        'found' => false,
        'total_weight' => null,
        'edges' => array()
    );
}

if (!$result['found']) {
    fail('Aucun itinéraire trouvé.', 404, array(
        'from' => array(
            'id' => $startId,
            'label' => $startSite['label'] ?? $from,
            'province' => $startSite['province'] ?? null,
            'modern' => $startSite['modern'] ?? null
        ),
        'to' => array(
            'id' => $endId,
            'label' => $endSite['label'] ?? $to,
            'province' => $endSite['province'] ?? null,
            'modern' => $endSite['modern'] ?? null
        ),
        'debug' => array(
            'routes_files' => $loadedRouteFiles,
            'sites_count' => count($sites),
            'graph_nodes_count' => count($graph),
            'graph_edges_count' => $edgeCount,
            'start_has_edges' => isset($graph[$startId]) ? count($graph[$startId]) : 0,
            'end_has_edges' => isset($graph[$endId]) ? count($graph[$endId]) : 0,
            'first_graph_nodes' => array_slice(array_keys($graph), 0, 20)
        )
    ));
}


/*
  Totaux
*/
$totalDuration = 0.0;
$totalWeight = 0.0;
$totalKnownDistance = 0.0;
$hasKnownDistance = false;

foreach ($result['edges'] as $edge) {
    $totalDuration += (float)$edge['duration_days'];
    $totalWeight += (float)$edge['weight'];

    if ($edge['length_km'] !== null) {
        $totalKnownDistance += (float)$edge['length_km'];
        $hasKnownDistance = true;
    }
}

$steps = buildSteps($result['edges'], $sitesById, $aliases, $lang);


/*
  Réponse JSON
*/
echo json_encode(array(
    'from' => array(
        'id' => $startId,
        'label' => translatedNodeName($startId, $sitesById, $aliases, $lang),
        'latin' => $startSite['label'] ?? $from,
        'province' => $startSite['province'] ?? null,
        'modern' => $startSite['modern'] ?? null,
        'x' => isset($startSite['x']) ? (float)$startSite['x'] : null,
        'y' => isset($startSite['y']) ? (float)$startSite['y'] : null
    ),
    'to' => array(
        'id' => $endId,
        'label' => translatedNodeName($endId, $sitesById, $aliases, $lang),
        'latin' => $endSite['label'] ?? $to,
        'province' => $endSite['province'] ?? null,
        'modern' => $endSite['modern'] ?? null,
        'x' => isset($endSite['x']) ? (float)$endSite['x'] : null,
        'y' => isset($endSite['y']) ? (float)$endSite['y'] : null
    ),
    'month' => $month,
    'mode' => $mode,
    'criterion' => $criterion,
    'lang' => $lang,
    'totals' => array(
        'duration_days' => $totalDuration,
        'distance_km' => $hasKnownDistance ? $totalKnownDistance : null,
        'weight_used_for_routing' => $result['total_weight']
    ),
    'debug' => array(
        'routes_files' => $loadedRouteFiles,
        'sites_count' => count($sites),
        'aliases_count' => count($aliases),
        'graph_nodes_count' => count($graph),
        'graph_edges_count' => $edgeCount,
        'steps_count' => count($steps),
        'note_base_routes' => 'base_routes.geojson utilise sid/tid/t/e/s. La durée est approximée avec s.',
        'note_month' => 'Le paramètre month est accepté mais pas encore utilisé avec base_routes.geojson.',
        'note_aliases' => 'Si une ville est absente de aliases.csv, le nom ORBIS original est utilisé.'
    ),
    'steps' => $steps
), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);