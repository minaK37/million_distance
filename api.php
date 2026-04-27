<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$dataDir = __DIR__ . DIRECTORY_SEPARATOR . 'data';
$charactersPath = $dataDir . DIRECTORY_SEPARATOR . 'characters.json';
$relationsDir = $dataDir . DIRECTORY_SEPARATOR . 'relations';

function readJsonFile(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function badRequest(string $message): void
{
    http_response_code(400);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function idCmp($a, $b): int
{
    return (int) $a <=> (int) $b;
}

function buildAllTags(array $relations): array
{
    $set = [];
    foreach ($relations as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tag = isset($row['tag']) ? trim((string) $row['tag']) : '';
        if ($tag !== '') {
            $set[$tag] = true;
        }
    }
    $tags = array_keys($set);
    sort($tags, SORT_NATURAL | SORT_FLAG_CASE);
    return $tags;
}

function loadRelationsFromDir(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }

    $files = glob($dir . DIRECTORY_SEPARATOR . '*.json');
    if ($files === false) {
        return [];
    }
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);

    $out = [];
    $seen = [];

    foreach ($files as $file) {
        $rows = readJsonFile($file);
        if (!is_array($rows)) {
            continue;
        }

        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['members'], $row['value'])) {
                continue;
            }

            $members = array_values(array_map('strval', (array) $row['members']));
            $tag = trim((string) ($row['tag'] ?? ''));
            $description = trim((string) ($row['description'] ?? ''));
            $sig = implode(',', $members) . '|' . $tag . '|' . $description;

            // Duplicate members+tag+description: keep first loaded record and ignore later ones.
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;

            $row['members'] = $members;
            $out[] = $row;
        }
    }

    return $out;
}

function normalizeRuntimeRelations(array $input, array $charactersById): array
{
    $out = [];

    foreach ($input as $idx => $row) {
        if (!is_array($row) || !isset($row['members'], $row['value'])) {
            continue;
        }

        $members = array_values(array_unique(array_map('strval', (array) $row['members'])));
        if (count($members) < 2 || count($members) > 10) {
            continue;
        }

        $valid = true;
        foreach ($members as $id) {
            if (!isset($charactersById[$id])) {
                $valid = false;
                break;
            }
        }
        if (!$valid) {
            continue;
        }

        $value = (float) $row['value'];
        if ($value <= 0.0 || $value > 100.0) {
            continue;
        }

        $tag = trim((string) ($row['tag'] ?? ''));
        if ($tag === '' || mb_strlen($tag) > 32) {
            continue;
        }

        $description = trim((string) ($row['description'] ?? ''));
        if (mb_strlen($description) > 400) {
            continue;
        }

        $relationId = trim((string) ($row['relation_id'] ?? ''));
        if ($relationId === '') {
            $relationId = 'local_' . substr(sha1((string) $idx . json_encode($row)), 0, 12);
        }

        $out[] = [
            'relation_id' => $relationId,
            'members' => $members,
            'value' => $value,
            'description' => $description,
            'tag' => $tag,
            'source' => 'local',
            'createdAt' => isset($row['createdAt']) ? (string) $row['createdAt'] : null,
        ];
    }

    return $out;
}

function computeMap(array $charactersById, array $allRelations, string $originId, bool $tagsFilterEnabled, array $activeTags): array
{
    $availableTags = buildAllTags($allRelations);
    $tagSet = array_fill_keys($availableTags, true);

    $active = [];
    foreach ($activeTags as $tag) {
        $t = trim((string) $tag);
        if ($t !== '' && isset($tagSet[$t])) {
            $active[$t] = true;
        }
    }

    $pairScores = [];
    $pairDetails = [];
    $usedRelationCount = 0;

    foreach ($allRelations as $relation) {
        if (!is_array($relation) || !isset($relation['members'], $relation['value'])) {
            continue;
        }

        $tag = isset($relation['tag']) ? trim((string) $relation['tag']) : '';
        if ($tagsFilterEnabled && !isset($active[$tag])) {
            continue;
        }

        $members = array_values(array_unique(array_map('strval', (array) $relation['members'])));
        $value = (float) $relation['value'];
        $description = isset($relation['description']) ? (string) $relation['description'] : '';

        $validMembers = [];
        foreach ($members as $memberId) {
            if (isset($charactersById[$memberId])) {
                $validMembers[] = $memberId;
            }
        }

        $count = count($validMembers);
        if ($count < 2) {
            continue;
        }

        $usedRelationCount++;
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $a = $validMembers[$i];
                $b = $validMembers[$j];

                $pairScores[$a][$b] = ($pairScores[$a][$b] ?? 0.0) + $value;
                $pairScores[$b][$a] = ($pairScores[$b][$a] ?? 0.0) + $value;

                $detail = [
                    'members' => $validMembers,
                    'value' => $value,
                    'description' => $description,
                    'tag' => $tag,
                    'source' => isset($relation['source']) ? (string) $relation['source'] : 'base',
                    'relationId' => isset($relation['relation_id']) ? (string) $relation['relation_id'] : null,
                    'createdAt' => isset($relation['createdAt']) ? (string) $relation['createdAt'] : null,
                ];
                $pairDetails[$a][$b][] = $detail;
                $pairDetails[$b][$a][] = $detail;
            }
        }
    }

    $originCategory = $charactersById[$originId]['category'];
    $orderedCategories = ['pr', 'fa', 'an', 'as'];
    $originIndex = array_search($originCategory, $orderedCategories, true);
    if ($originIndex !== false && $originIndex !== 0) {
        $tmp = $orderedCategories[0];
        $orderedCategories[0] = $orderedCategories[$originIndex];
        $orderedCategories[$originIndex] = $tmp;
    }

    $quadrantSigns = [
        $orderedCategories[0] => [1, 1],
        $orderedCategories[1] => [1, -1],
        $orderedCategories[2] => [-1, 1],
        $orderedCategories[3] => [-1, -1],
    ];

    $targets = [];
    $maxScore = 0.0;
    foreach ($charactersById as $id => $char) {
        if ((string) $id === $originId) {
            continue;
        }

        $score = $pairScores[$originId][$id] ?? 0.0;
        if ($score > $maxScore) {
            $maxScore = $score;
        }

        $targets[] = [
            'id' => $id,
            'name' => $char['name'],
            'nameSimple' => $char['nameSimple'],
            'category' => $char['category'],
            'image' => $char['image'],
            'score' => $score,
            'details' => $pairDetails[$originId][$id] ?? [],
        ];
    }

    $minRadius = 80.0;
    $maxRadius = 400.0;

    foreach ($targets as &$target) {
        $signs = $quadrantSigns[$target['category']] ?? [1, 1];
        if ($maxScore <= 0.0) {
            $radius = $maxRadius;
        } else {
            $ratio = $target['score'] / $maxScore;
            $radius = $minRadius + (1.0 - $ratio) * ($maxRadius - $minRadius);
        }
        $target['radius'] = round($radius, 4);
        $target['signX'] = $signs[0];
        $target['signY'] = $signs[1];
    }
    unset($target);

    $baseAngles = [
        '1,1'   => 45.0,
        '1,-1'  => -45.0,
        '-1,1'  => 135.0,
        '-1,-1' => -135.0,
    ];

    $points = [];

    // Group all targets by quadrant for bowling-pin layout.
    $quadrantMap = [];
    foreach ($targets as $target) {
        $signKey = $target['signX'] . ',' . $target['signY'];
        $quadrantMap[$signKey][] = $target;
    }

    // Bowling-pin fan layout:
    // Rank 0 (highest score) → base angle.
    // Rank k is placed in triangular row r = floor((-1+sqrt(1+8k))/2),
    // position p = k - r*(r+1)/2 within that row.
    // Angle offset = (-r + 2*p) * step.
    //
    // Example with step=12°:
    //   row 0:                    0°          (1 pin)
    //   row 1:             -12°       +12°    (2 pins)
    //   row 2:       -24°       0°       +24° (3 pins)
    //   row 3: -36° -12°    +12°    +36°      (4 pins)
    //
    // Step is adaptive: capped at 12°, but shrinks so the last row stays
    // within ±maxSpread of the base angle.
    $maxSpread = 40.0; // degrees

    foreach ($quadrantMap as $signKey => $items) {
        $baseAngle = $baseAngles[$signKey] ?? 45.0;
        $n = count($items);

        // Sort: highest score first (innermost), then ID ascending for determinism.
        usort($items, static fn(array $a, array $b): int =>
            ($b['score'] <=> $a['score']) ?: idCmp($a['id'], $b['id'])
        );

        // Row of the last rank determines the step size.
        $lastRow = $n > 1
            ? (int) floor((-1.0 + sqrt(1.0 + 8.0 * ($n - 1))) / 2.0)
            : 0;
        $step = $lastRow > 0 ? min(12.0, $maxSpread / $lastRow) : 0.0;

        for ($k = 0; $k < $n; $k++) {
            // Triangular row for rank k.
            $row      = (int) floor((-1.0 + sqrt(1.0 + 8.0 * $k)) / 2.0);
            $posInRow = $k - (int) ($row * ($row + 1) / 2);

            $offset                = (-$row + 2 * $posInRow) * $step;
            $items[$k]['angleDeg'] = $baseAngle + $offset;
        }

        // Force-directed relaxation: only runs when circles still overlap after pin layout.
        // Repulsion scales with radius so far circles spread wider angularly.
        // Hard boundary clamp keeps each point within its quadrant (±45° from base).
        $minCenterDist  = 46.0; // px: diameter 40 + 6px gap
        $minRadius      = 80.0; // innermost guide circle radius
        $damping        = 0.4;
        $iterations     = 200;
        $quadrantLimit  = 44.5; // hard clamp: stay within ±44.5° of base (just inside axis)

        for ($iter = 0; $iter < $iterations; $iter++) {
            $forces     = array_fill(0, $n, 0.0);
            $anyOverlap = false;

            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $ri = (float) $items[$i]['radius'];
                    $rj = (float) $items[$j]['radius'];
                    $ai = deg2rad((float) $items[$i]['angleDeg']);
                    $aj = deg2rad((float) $items[$j]['angleDeg']);

                    $dx   = $ri * cos($ai) - $rj * cos($aj);
                    $dy   = $ri * sin($ai) - $rj * sin($aj);
                    $dist = sqrt($dx * $dx + $dy * $dy);

                    if ($dist < $minCenterDist && $dist > 0.01) {
                        $anyOverlap = true;
                        $overlap    = $minCenterDist - $dist;
                        $avgR       = ($ri + $rj) / 2.0;

                        // 半径が大きいほど角度の反発力を強くする。
                        // 基本: rad2deg(overlap/avgR) → 遠い円ほど弱くなるので
                        // avgR/minRadius を掛けて距離に比例させる。
                        $radiusScale = $avgR / $minRadius;
                        $forceDeg    = rad2deg($overlap / $avgR) * $radiusScale * $damping;

                        $aDiff = (float) $items[$i]['angleDeg'] - (float) $items[$j]['angleDeg'];
                        if ($aDiff >= 0.0) {
                            $forces[$i] += $forceDeg;
                            $forces[$j] -= $forceDeg;
                        } else {
                            $forces[$i] -= $forceDeg;
                            $forces[$j] += $forceDeg;
                        }
                    }
                }
            }

            if (!$anyOverlap) {
                break; // 重なりが解消されたら早期終了
            }

            // 弱いセンタリング力（基準角へ引き戻す）。
            // 遠い円は反発が強い分、引力も少し強めて発散を防ぐ。
            for ($i = 0; $i < $n; $i++) {
                $r           = (float) $items[$i]['radius'];
                $radiusScale = $r / $minRadius;
                $deviation   = (float) $items[$i]['angleDeg'] - $baseAngle;
                $forces[$i] -= $deviation * 0.008 * $radiusScale;
            }

            for ($i = 0; $i < $n; $i++) {
                $items[$i]['angleDeg'] = (float) $items[$i]['angleDeg'] + $forces[$i];
            }

            // ハードクランプ: 象限境界（軸）をまたがせない。
            for ($i = 0; $i < $n; $i++) {
                $deviation = (float) $items[$i]['angleDeg'] - $baseAngle;
                if ($deviation > $quadrantLimit) {
                    $items[$i]['angleDeg'] = $baseAngle + $quadrantLimit;
                } elseif ($deviation < -$quadrantLimit) {
                    $items[$i]['angleDeg'] = $baseAngle - $quadrantLimit;
                }
            }
        }

        // Build points (baseAngle retained for final cross-quadrant pass).
        foreach ($items as $item) {
            $angleDeg = (float) $item['angleDeg'];
            $angleRad = deg2rad($angleDeg);
            $x = $item['radius'] * cos($angleRad);
            $y = $item['radius'] * sin($angleRad);

            $points[] = [
                'id'         => $item['id'],
                'name'       => $item['name'],
                'nameSimple' => $item['nameSimple'],
                'category'   => $item['category'],
                'image'      => $item['image'],
                'score'      => round((float) $item['score'], 4),
                'radius'     => $item['radius'],
                'x'          => round($x, 4),
                'y'          => round($y, 4),
                'angleDeg'   => round($angleDeg, 4),
                'details'    => $item['details'],
                '_baseAngle' => $baseAngle, // temporary; removed before response
            ];
        }
    }

    // ── Final cross-quadrant overlap cleanup (up to 3 passes, up to 200 iterations each) ──
    // Checks all pairs regardless of quadrant and pushes them apart.
    // Each point is clamped to its own quadrant boundary after every step.
    // Outer loop exits early if no overlap is found at the start of a pass.
    for ($pass = 0; $pass < 2; $pass++) {
        $m              = count($points);
        $minCenterDist  = 46.0;
        $minRadiusRef   = 80.0;
        $damping        = 0.4;
        $quadrantLimit  = 44.5;

        // パス開始前に重なりがなければ以降のパスも不要。
        $hasOverlapBeforePass = false;
        for ($i = 0; $i < $m && !$hasOverlapBeforePass; $i++) {
            for ($j = $i + 1; $j < $m && !$hasOverlapBeforePass; $j++) {
                $ri = (float) $points[$i]['radius'];
                $rj = (float) $points[$j]['radius'];
                $ai = deg2rad((float) $points[$i]['angleDeg']);
                $aj = deg2rad((float) $points[$j]['angleDeg']);
                $dx = $ri * cos($ai) - $rj * cos($aj);
                $dy = $ri * sin($ai) - $rj * sin($aj);
                if (sqrt($dx * $dx + $dy * $dy) < $minCenterDist) {
                    $hasOverlapBeforePass = true;
                }
            }
        }
        if (!$hasOverlapBeforePass) {
            break;
        }

        for ($iter = 0; $iter < 200; $iter++) {
            $forces     = array_fill(0, $m, 0.0);
            $anyOverlap = false;

            for ($i = 0; $i < $m; $i++) {
                for ($j = $i + 1; $j < $m; $j++) {
                    $ri = (float) $points[$i]['radius'];
                    $rj = (float) $points[$j]['radius'];
                    $ai = deg2rad((float) $points[$i]['angleDeg']);
                    $aj = deg2rad((float) $points[$j]['angleDeg']);

                    $dx   = $ri * cos($ai) - $rj * cos($aj);
                    $dy   = $ri * sin($ai) - $rj * sin($aj);
                    $dist = sqrt($dx * $dx + $dy * $dy);

                    if ($dist < $minCenterDist && $dist > 0.01) {
                        $anyOverlap  = true;
                        $overlap     = $minCenterDist - $dist;
                        $avgR        = ($ri + $rj) / 2.0;
                        $radiusScale = $avgR / $minRadiusRef;
                        $forceDeg    = rad2deg($overlap / $avgR) * $radiusScale * $damping;

                        $aDiff = (float) $points[$i]['angleDeg'] - (float) $points[$j]['angleDeg'];
                        if ($aDiff >= 0.0) {
                            $forces[$i] += $forceDeg;
                            $forces[$j] -= $forceDeg;
                        } else {
                            $forces[$i] -= $forceDeg;
                            $forces[$j] += $forceDeg;
                        }
                    }
                }
            }

            if (!$anyOverlap) {
                break;
            }

            for ($i = 0; $i < $m; $i++) {
                $r           = (float) $points[$i]['radius'];
                $radiusScale = $r / $minRadiusRef;
                $deviation   = (float) $points[$i]['angleDeg'] - (float) $points[$i]['_baseAngle'];
                $forces[$i] -= $deviation * 0.008 * $radiusScale;
            }

            for ($i = 0; $i < $m; $i++) {
                $points[$i]['angleDeg'] = (float) $points[$i]['angleDeg'] + $forces[$i];

                // 象限クランプ
                $deviation = (float) $points[$i]['angleDeg'] - (float) $points[$i]['_baseAngle'];
                if ($deviation > $quadrantLimit) {
                    $points[$i]['angleDeg'] = (float) $points[$i]['_baseAngle'] + $quadrantLimit;
                } elseif ($deviation < -$quadrantLimit) {
                    $points[$i]['angleDeg'] = (float) $points[$i]['_baseAngle'] - $quadrantLimit;
                }
            }
        }

    }

    // x/y を最終角度で再計算し、一時フィールドを削除。
    foreach ($points as &$pt) {
        $rad     = deg2rad((float) $pt['angleDeg']);
        $pt['x'] = round((float) $pt['radius'] * cos($rad), 4);
        $pt['y'] = round((float) $pt['radius'] * sin($rad), 4);
        unset($pt['_baseAngle']);
    }
    unset($pt);

    usort($points, static fn(array $a, array $b): int => idCmp($a['id'], $b['id']));

    $charactersSorted = array_values($charactersById);
    usort($charactersSorted, static fn(array $a, array $b): int => idCmp($a['id'], $b['id']));

    $responseActiveTags = array_keys($active);
    sort($responseActiveTags, SORT_NATURAL | SORT_FLAG_CASE);

    return [
        'origin' => $charactersById[$originId],
        'maxScore' => round($maxScore, 4),
        'characters' => $charactersSorted,
        'points' => $points,
        'categoryOrderFromOrigin' => $orderedCategories,
        'availableTags' => $availableTags,
        'activeTags' => $responseActiveTags,
        'tagsFilterEnabled' => $tagsFilterEnabled,
        'usedRelationCount' => $usedRelationCount,
    ];
}

if (!is_file($charactersPath) || !is_dir($relationsDir)) {
    http_response_code(500);
    echo json_encode(['error' => 'Data files are missing.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$characters = readJsonFile($charactersPath);
$baseRelations = loadRelationsFromDir($relationsDir);

$charactersById = [];
foreach ($characters as $char) {
    if (!is_array($char) || !isset($char['id'], $char['name'], $char['category'], $char['name_simple'])) {
        continue;
    }

    $id = (string) $char['id'];
    $charactersById[$id] = [
        'id' => $id,
        'name' => (string) $char['name'],
        'nameSimple' => (string) $char['name_simple'],
        'category' => strtolower((string) $char['category']),
        'image' => isset($char['image']) ? (string) $char['image'] : '',
    ];
}

if (empty($charactersById)) {
    http_response_code(500);
    echo json_encode(['error' => 'No valid characters found.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = isset($_GET['action']) ? (string) $_GET['action'] : 'map';
$requestMethod = isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';

if ($requestMethod === 'GET' && $action === 'characters') {
    $chars = array_values($charactersById);
    usort($chars, static fn(array $a, array $b): int => idCmp($a['id'], $b['id']));
    echo json_encode(['characters' => $chars], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

if ($requestMethod === 'POST' && $action === 'map_runtime') {
    $rawBody = file_get_contents('php://input');
    if ($rawBody === false || trim($rawBody) === '') {
        badRequest('Request body is empty.');
    }

    $payload = json_decode($rawBody, true);
    if (!is_array($payload)) {
        badRequest('Request body must be valid JSON.');
    }

    $originId = isset($payload['origin']) ? (string) $payload['origin'] : array_key_first($charactersById);
    if (empty($originId)||(int)$originId<=0){
        $originId = '1';
    }
    if (!isset($charactersById[$originId])) {
        badRequest('Invalid origin character id.');
    }

    $extraRaw = isset($payload['extraRelations']) && is_array($payload['extraRelations']) ? $payload['extraRelations'] : [];
    $extraRelations = normalizeRuntimeRelations($extraRaw, $charactersById);

    $tagsProvided = isset($payload['tagsProvided']) ? (bool) $payload['tagsProvided'] : false;
    $activeTags = [];
    if (isset($payload['tags']) && is_array($payload['tags'])) {
        $activeTags = array_map('strval', $payload['tags']);
    }

    $allRelations = array_merge($baseRelations, $extraRelations);
    $response = computeMap($charactersById, $allRelations, $originId, $tagsProvided, $activeTags);
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

if ($action !== 'map') {
    badRequest('Unknown action.');
}

$originId = isset($_GET['origin']) ? (string) $_GET['origin'] : array_key_first($charactersById);
if (!isset($charactersById[$originId])) {
    badRequest('Invalid origin character id.');
}

$tagsParamProvided = array_key_exists('tags', $_GET);
$activeTags = [];
if ($tagsParamProvided) {
    $tagsRaw = (string) $_GET['tags'];
    if ($tagsRaw !== '') {
        $activeTags = array_filter(array_map('trim', explode(',', $tagsRaw)), static fn(string $s): bool => $s !== '');
    }
}

$response = computeMap($charactersById, $baseRelations, $originId, $tagsParamProvided, $activeTags);
echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
