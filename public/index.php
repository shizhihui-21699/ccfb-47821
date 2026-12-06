<?php
/**
 * 单入口 API + 静态资源服务(配合 php -S 使用)。
 *
 * 路由:
 *   GET  /api/state                 读取完整状态(地形元信息 + 检查点 + 编排结果)
 *   POST /api/terrain/regenerate    重新生成地形 {seed?}
 *   POST /api/controls              新增检查点 {x,y,kind,name?}
 *   PUT  /api/controls/{id}         修改检查点 {name?,kind?}
 *   DELETE /api/controls/{id}       删除检查点
 *   POST /api/plan                  全量编排各组别赛道
 *   GET  /api/map/tile              地形类型栅格(供前端上色,省流量)
 */

declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    $file = __DIR__ . '/../src/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// 内置服务器对静态文件的处理
if (PHP_SAPI === 'cli-server') {
    $uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($uri === '/') {
        // 根路径返回前端页面
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/index.html');
        exit;
    }
    if (str_starts_with($uri, '/api/') === false) {
        $static = __DIR__ . $uri;
        if (is_file($static)) {
            return false; // 交给 cli-server 输出静态文件
        }
    }
}

header('Content-Type: application/json; charset=utf-8');

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return [];
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        json_out(['error' => '请求体不是合法 JSON'], 400);
    }
    return $d;
}

$store = new Store();
$method = $_SERVER['REQUEST_METHOD'];
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/';

try {
    /* ---------------- 状态读取 ---------------- */
    if ($uri === '/api/state' && $method === 'GET') {
        $state = $store->load();
        json_out([
            'terrain' => $state['terrain'],
            'controls' => $state['controls'],
            'result' => $state['result'],
            'config' => [
                'gridW' => Config::GRID_W,
                'gridH' => Config::GRID_H,
                'cell' => Config::CELL_SIZE,
                'minSpacing' => Config::MIN_SPACING,
                'climbFactor' => Config::CLIMB_FACTOR,
                'steepDownhillFactor' => Config::STEEP_DOWNHILL_FACTOR,
                'doglegAngle' => Config::DOGLEG_ANGLE,
                'bearingConflict' => Config::BEARING_CONFLICT,
                'routeChoiceMin' => Config::ROUTE_CHOICE_MIN,
                'rcRatioTarget' => Config::RC_RATIO_TARGET,
                'targetTolerance' => Config::TARGET_TOLERANCE,
                'categories' => Config::CATEGORIES,
            ],
            'updatedAt' => $state['updatedAt'],
        ]);
    }

    /* ---------------- 地形重新生成 ---------------- */
    if ($uri === '/api/terrain/regenerate' && $method === 'POST') {
        $body = json_body();
        $seed = isset($body['seed']) ? (int)$body['seed'] : random_int(1, 999999);
        $terrain = Terrain::generate(Config::GRID_W, Config::GRID_H, $seed);
        $state = $store->mutate(function (array $s) use ($terrain): array {
            $s['terrain'] = $terrain->toArray();
            $s['controls'] = [];   // 地形变了,旧点作废
            $s['result'] = null;
            return $s;
        });
        json_out(['ok' => true, 'seed' => $seed, 'terrain' => $state['terrain']]);
    }

    /* ---------------- 地形栅格(类型数组) ---------------- */
    if ($uri === '/api/map/tile' && $method === 'GET') {
        $state = $store->load();
        if (!$state['terrain']) {
            json_out(['error' => '尚未生成地形'], 404);
        }
        json_out([
            'w' => $state['terrain']['w'],
            'h' => $state['terrain']['h'],
            'cell' => $state['terrain']['cell'],
            'type' => $state['terrain']['type'],
            'elev' => $state['terrain']['elev'],
        ]);
    }

    /* ---------------- 新增检查点 ---------------- */
    if ($uri === '/api/controls' && $method === 'POST') {
        $body = json_body();
        if (!isset($body['x'], $body['y'])) {
            json_out(['error' => '缺少 x/y 坐标'], 400);
        }
        $kind = in_array($body['kind'] ?? 'control', ['start', 'control', 'finish'], true)
            ? $body['kind'] : 'control';

        $state = $store->load();
        if (!$state['terrain']) {
            json_out(['error' => '请先生成地形'], 400);
        }
        $terrain = Terrain::fromArray($state['terrain']);
        $wx = (float)$body['x'];
        $wy = (float)$body['y'];
        [$cx, $cy] = $terrain->worldToCell($wx, $wy);

        if (!$terrain->passable($cx, $cy)) {
            json_out(['error' => '该位置为水域等不可通行地形,无法放置检查点'], 422);
        }

        // 起终点唯一性
        if ($kind !== 'control') {
            foreach ($state['controls'] as $c) {
                if ($c['kind'] === $kind) {
                    json_out(['error' => ($kind === 'start' ? '起点' : '终点') . '已存在,请先删除旧点'], 422);
                }
            }
        }

        // 最小间距校验(含起终点之间)
        $minGap = Config::MIN_SPACING;
        foreach ($state['controls'] as $c) {
            $gap = hypot($c['x'] - $wx, $c['y'] - $wy);
            if ($gap < $minGap) {
                json_out([
                    'error' => sprintf('与检查点 %s 间距 %.0fm,小于最小间距 %.0fm', $c['name'], $gap, $minGap),
                ], 422);
            }
        }

        $id = $kind === 'control'
            ? 'C' . (count(array_filter($state['controls'], fn($c) => $c['kind'] === 'control')) + 1)
            : ($kind === 'start' ? 'S' : 'F');
        // 防止删除后重号
        $existing = array_flip(array_map(fn($c) => $c['id'], $state['controls']));
        if (isset($existing[$id])) {
            $n = 2;
            while (isset($existing[$id . $n])) $n++;
            $id = $id . $n;
        }

        $ctrl = [
            'id' => $id,
            'name' => $body['name'] ?? ($kind === 'start' ? '起点' : ($kind === 'finish' ? '终点' : $id)),
            'kind' => $kind,
            'x' => round($wx, 1),
            'y' => round($wy, 1),
            'cell' => [$cx, $cy],
        ];

        $state = $store->mutate(function (array $s) use ($ctrl): array {
            $s['controls'][] = $ctrl;
            $s['result'] = null; // 点位变化,旧赛道失效
            return $s;
        });
        json_out(['ok' => true, 'control' => $ctrl, 'controls' => $state['controls']]);
    }

    /* ---------------- 修改 / 删除检查点 ---------------- */
    if (preg_match('#^/api/controls/([A-Za-z0-9]+)$#', $uri, $m)) {
        $cid = $m[1];
        if ($method === 'PUT') {
            $body = json_body();
            $state = $store->mutate(function (array $s) use ($cid, $body): array {
                foreach ($s['controls'] as &$c) {
                    if ($c['id'] === $cid) {
                        if (isset($body['name']) && is_string($body['name'])) {
                            $c['name'] = mb_substr($body['name'], 0, 20);
                        }
                        if (isset($body['kind']) && in_array($body['kind'], ['start', 'control', 'finish'], true)) {
                            $c['kind'] = $body['kind'];
                        }
                    }
                }
                unset($c);
                $s['result'] = null;
                return $s;
            });
            json_out(['ok' => true, 'controls' => $state['controls']]);
        }
        if ($method === 'DELETE') {
            $state = $store->mutate(function (array $s) use ($cid): array {
                $s['controls'] = array_values(array_filter($s['controls'], fn($c) => $c['id'] !== $cid));
                $s['result'] = null;
                return $s;
            });
            json_out(['ok' => true, 'controls' => $state['controls']]);
        }
    }

    /* ---------------- 全量编排 ---------------- */
    if ($uri === '/api/plan' && $method === 'POST') {
        $state = $store->load();
        if (!$state['terrain']) {
            json_out(['error' => '请先生成地形'], 400);
        }
        $kinds = array_count_values(array_column($state['controls'], 'kind'));
        if (($kinds['start'] ?? 0) < 1 || ($kinds['finish'] ?? 0) < 1) {
            json_out(['error' => '需要先设置起点和终点'], 422);
        }
        if (($kinds['control'] ?? 0) < max(array_column(Config::CATEGORIES, 'ctrls'))) {
            json_out([
                'error' => sprintf(
                    '普通检查点不足:精英组需要 %d 个,当前 %d 个',
                    max(array_column(Config::CATEGORIES, 'ctrls')),
                    $kinds['control'] ?? 0
                ),
            ], 422);
        }

        @set_time_limit(180);
        $terrain = Terrain::fromArray($state['terrain']);
        $planner = new Planner($terrain, $state['controls']);
        $result = $planner->planAll();

        $state = $store->mutate(function (array $s) use ($result): array {
            $s['result'] = $result;
            return $s;
        });
        json_out(['ok' => true, 'result' => $state['result']]);
    }

    json_out(['error' => '接口不存在: ' . $method . ' ' . $uri], 404);
} catch (Throwable $e) {
    json_out(['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()], 500);
}
