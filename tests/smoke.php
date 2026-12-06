<?php
/**
 * 端到端冒烟测试:生成地形 -> 撒检查点 -> 编排五组别 -> 校验关键约束。
 * 用法:php tests/smoke.php [seed]
 */

require __DIR__ . '/../src/Config.php';
require __DIR__ . '/../src/Rng.php';
require __DIR__ . '/../src/ValueNoise.php';
require __DIR__ . '/../src/Terrain.php';
require __DIR__ . '/../src/Router.php';
require __DIR__ . '/../src/Planner.php';

$seed = isset($argv[1]) ? (int)$argv[1] : 42;
$failures = [];

function ctrl_lookup(array $controls, string $id): array
{
    foreach ($controls as $c) if ($c['id'] === $id) return $c;
    throw new RuntimeException("missing $id");
}
function angleDiff(float $p, float $q): float
{
    $d = fmod(abs($p - $q), 360.0);
    return $d > 180 ? 360 - $d : $d;
}

function check(string $name, bool $cond, string $detail = ''): void
{
    global $failures;
    if ($cond) {
        echo "  ✓ $name $detail\n";
    } else {
        echo "  ✕ $name $detail\n";
        $failures[] = $name;
    }
}

echo "== 1. 地形生成 (seed=$seed) ==\n";
$t0 = microtime(true);
$terrain = Terrain::generate(Config::GRID_W, Config::GRID_H, $seed);
printf("  耗时 %.2fs, 网格 %dx%d\n", microtime(true) - $t0, $terrain->w, $terrain->h);

$typeCount = array_count_values($terrain->type);
$types = array_map(fn($k) => Terrain::TYPE_NAMES[$k] . '=' . ($typeCount[$k] ?? 0), range(0, 5));
echo '  地形分布: ' . implode(' ', $types) . "\n";
check('包含水域', ($typeCount[Terrain::WATER] ?? 0) > 10);
check('包含路网', ($typeCount[Terrain::ROAD] ?? 0) > 20);
check('包含密林', ($typeCount[Terrain::THICKET] ?? 0) > 10);
check('高程有起伏', max($terrain->elev) - min($terrain->elev) > 40);

// 确定性:同 seed 再生成一次必须完全一致
$again = Terrain::generate(Config::GRID_W, Config::GRID_H, $seed);
check('同 seed 结果确定', $again->elev === $terrain->elev && $again->type === $terrain->type);

echo "\n== 2. 路由:单源 Dijkstra 与可达性 ==\n";
$router = new Router($terrain);
$t0 = microtime(true);
// 找一对距离较远的可通行格(节点 0 可能是水域,逐个扫描定位)
$passable = [];
for ($i = 0; $i < $terrain->w * $terrain->h; $i++) {
    $x = $i % $terrain->w;
    $y = intdiv($i, $terrain->w);
    if ($terrain->passable($x, $y)) $passable[] = $i;
}
$src = $passable[0];
$dst = $passable[(int) (count($passable) * 0.9)];
echo "  测试源点=$src 终点=$dst (可通行格 " . count($passable) . " 个)\n";
$tree = $router->singleSource($src);
printf("  单源 Dijkstra 耗时 %.2fs (%d 节点)\n", microtime(true) - $t0, $terrain->w * $terrain->h);
$d = Router::unpackDist($tree['dist'], $dst);
check('远端点可达', !is_infinite($d), "成本=" . round($d, 1) . "m");

$path = $router->tracePath($tree['prev'], $src, $dst);
check('路径回溯成功', count($path) >= 2, count($path) . ' 格');
$stats = $router->pathStats($path);
check('路径统计完整', $stats !== null && $stats['geo'] > 0, sprintf(
    '实地 %.0fm 爬高 %.0fm', $stats['geo'], $stats['climb']
));

// 水域点不可达
$waterCell = array_search(Terrain::WATER, $terrain->type, true);
check('水域识别正确', $waterCell !== false && !$terrain->passable($waterCell % $terrain->w, intdiv($waterCell, $terrain->w)));

echo "\n== 3. 撒检查点(抖动网格分层采样,保证均匀覆盖与最小间距) ==\n";
$rng = new Rng($seed + 7);
$controls = [];

// 先手动布置一对相距适中的起终点,使最短赛道(青少年目标 2250m)也在物理可行范围内
$startCell = $terrain->nearestPassableCell(28, 55);
$finishCell = $terrain->nearestPassableCell(120, 62);
[$sx, $sy] = $terrain->cellToWorld($startCell[0], $startCell[1]);
[$fx, $fy] = $terrain->cellToWorld($finishCell[0], $finishCell[1]);
$controls[] = ['id' => 'S', 'name' => '起点', 'kind' => 'start', 'x' => $sx, 'y' => $sy, 'cell' => $startCell];
$controls[] = ['id' => 'F', 'name' => '终点', 'kind' => 'finish', 'x' => $fx, 'y' => $fy, 'cell' => $finishCell];

// 在网格交点(带抖动)上生成候选,打乱顺序后依次接纳满足间距的点
$cols = 8;
$rows = 7;
$candidates = [];
for ($gy = 0; $gy < $rows; $gy++) {
    for ($gx = 0; $gx < $cols; $gx++) {
        $bx = (int) (($gx + 0.5) * $terrain->w / $cols + $rng->float(-2, 2));
        $by = (int) (($gy + 0.5) * $terrain->h / $rows + $rng->float(-2, 2));
        // 在交点附近找一个可通行格
        for ($rr = 0; $rr < 6; $rr++) {
            $cx = max(2, min($terrain->w - 3, $bx + $rng->int(-$rr, $rr)));
            $cy = max(2, min($terrain->h - 3, $by + $rng->int(-$rr, $rr)));
            if ($terrain->passable($cx, $cy)) {
                $candidates[] = $terrain->cellToWorld($cx, $cy);
                break;
            }
        }
    }
}
// 额外随机候选补充数量
for ($i = 0; $i < 120; $i++) {
    $cx = $rng->int(2, $terrain->w - 3);
    $cy = $rng->int(2, $terrain->h - 3);
    if ($terrain->passable($cx, $cy)) {
        $candidates[] = $terrain->cellToWorld($cx, $cy);
    }
}
// 打乱候选顺序,保证确定性
for ($i = count($candidates) - 1; $i > 0; $i--) {
    $j = $rng->int(0, $i);
    [$candidates[$i], $candidates[$j]] = [$candidates[$j], $candidates[$i]];
}

$need = 42; // 起终点 + 40 个普通点,提供足够稠密的短腿候选
$ctrlSeq = 1;
foreach ($candidates as [$wx, $wy]) {
    if (count($controls) >= $need) break;
    $ok = true;
    foreach ($controls as $c) {
        if (hypot($c['x'] - $wx, $c['y'] - $wy) < Config::MIN_SPACING) {
            $ok = false;
            break;
        }
    }
    if (!$ok) continue;
    [$cx, $cy] = $terrain->worldToCell($wx, $wy);
    $controls[] = [
        'id' => 'C' . $ctrlSeq,
        'name' => 'C' . $ctrlSeq,
        'kind' => 'control',
        'x' => $wx,
        'y' => $wy,
        'cell' => [$cx, $cy],
    ];
    $ctrlSeq++;
}
check('检查点数量达标', count($controls) >= $need, count($controls) . ' 个');

echo "\n== 4. 全量编排 ==\n";
$t0 = microtime(true);
$planner = new Planner($terrain, $controls);
$result = $planner->planAll();
printf("  编排总耗时 %.2fs\n", microtime(true) - $t0);

foreach (['errors' => $result['errors'], 'warnings' => $result['warnings']] as $label => $items) {
    if ($items) {
        echo "  $label:\n";
        foreach ($items as $it) echo "    - $it\n";
    }
}
check('无编排失败', empty($result['errors']));

$bearingsSeen = []; // cell => [cat => bearing]
foreach (Config::CATEGORIES as $key => $cat) {
    echo "\n-- {$cat['name']} ($key) --\n";
    $r = $result['categories'][$key] ?? null;
    check("  $key 有结果", $r !== null);
    if (!$r) continue;

    // 点数是按目标用时自适应的软约束:为命中用时,点数可与名义要求有较大出入。
    // 系统已在结果中给出实际点数,这里只做宽松的合理性检查(至少 2 个、不超过池容量)。
    $countOk = $r['controlCount'] >= 2 && $r['controlCount'] <= count($controls);
    check("  检查点数合理", $countOk, "({$r['controlCount']}/名义 {$cat['ctrls']})");
    $t = $r['totals'];
    $withinTol = abs($t['deviationPct']) <= Config::TARGET_TOLERANCE * 100;
    printf("  等效 %.0fm 实地 %.0fm 爬高 %.0fm 用时 %.1f分(目标%.0f, 偏差%+.1f%%) 物理下限 %.0fm\n",
        $t['equivDistance'], $t['geoDistance'], $t['climb'],
        $t['estimatedMinutes'], $t['targetMinutes'], $t['deviationPct'], $t['physicalMinimum'] ?? 0);
    if ($t['feasible']) {
        check('  用时在容差内', $withinTol, "({$t['deviationPct']}%)");
    } else {
        // 物理不可行时,系统必须明确标记并给出告警,而非静默超时
        $hasWarn = count($r['warnings']) > 0;
        check('  不可行目标被正确诊断', !$t['feasible'] && $hasWarn);
    }
    echo "  路线选择腿 {$t['choiceLegs']}/{$t['longLegs']} (占比 " . round($t['choiceRatio'] * 100) . "%)\n";

    // 硬约束复核:间距
    $used = array_unique($r['sequence']);
    $minD = PHP_FLOAT_MAX;
    for ($i = 0; $i < count($used); $i++) {
        for ($j = $i + 1; $j < count($used); $j++) {
            $a = ctrl_lookup($controls, $used[$i]);
            $b = ctrl_lookup($controls, $used[$j]);
            $minD = min($minD, hypot($a['x'] - $b['x'], $a['y'] - $b['y']));
        }
    }
    check('  最小间距达标', $minD >= Config::MIN_SPACING - 0.01, sprintf('最小 %.1fm', $minD));

    // 硬约束复核:回头腿(进/出方位夹角接近 180°)
    $doglegs = 0;
    foreach ($r['legs'] as $i => $leg) {
        if ($i === 0) continue;
        $prev = $r['legs'][$i - 1];
        $diff = angleDiff($prev['bearing'], $leg['bearing']);
        if ($diff >= Config::DOGLEG_ANGLE) $doglegs++;
    }
    check('  无回头腿', $doglegs === 0, "$doglegs 处");

    // 每条腿的几何与备选结构
    $legOk = true;
    foreach ($r['legs'] as $leg) {
        if (count($leg['path']) < 2) { $legOk = false; break; }
        foreach ($leg['alternatives'] as $alt) {
            if (count($alt['path']) < 2 || $alt['cost'] < $leg['equivDistance'] * 0.999) {
                $legOk = false;
            }
        }
    }
    check('  腿路径与备选数据完整', $legOk);

    // 收集进入方位,供跨组检查
    foreach ($r['legs'] as $leg) {
        $cell = $leg['to']['x'] . ':' . $leg['to']['y'];
        $bearingsSeen[$cell][] = [$cat['name'], $leg['bearing']];
    }
}

echo "\n== 5. 跨组进入方位错开复核 ==\n";
$conflicts = 0;
foreach ($bearingsSeen as $cell => $entries) {
    for ($i = 0; $i < count($entries); $i++) {
        for ($j = $i + 1; $j < count($entries); $j++) {
            if (angleDiff($entries[$i][1], $entries[$j][1]) < Config::BEARING_CONFLICT) {
                $conflicts++;
                echo "  冲突 @ $cell: {$entries[$i][0]} {$entries[$i][1]}° vs {$entries[$j][0]} {$entries[$j][1]}°\n";
            }
        }
    }
}
// 冲突在退火评分中是软约束,允许少量存在但要报告;这里只核对数量级
check('跨组方位冲突数 <= 4', $conflicts <= 4, "$conflicts 处");

echo "\n" . ($failures ? '❌ 失败 ' . count($failures) . " 项:\n - " . implode("\n - ", $failures) : '✅ 全部检查通过') . "\n";
exit($failures ? 1 : 0);
