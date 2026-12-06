<?php
/**
 * 地形上的路径规划。
 *
 * 边成本(等效距离,米):
 *   cost = 水平长度 × 起终点可跑系数均值
 *        + 上升量 × CLIMB_FACTOR
 *        + 陡坡下降量 × STEEP_DOWNHILL_FACTOR
 *
 * 每个检查点跑一次 Dijkstra,距离与前驱用打包二进制保存以控制内存
 * (19200 节点 × 多源,PHP 数组形式会占用数百 MB)。
 *
 * 多路线:利用源点/终点两棵最短路树,对每个中间格 v 拼接
 * src→v→dst,按"路径中部经由位置"聚类,得到几何分离且成本可比的备选。
 */
final class Router
{
    private array $adj = [];      // idx => [ [to, cost, climb, steepDown, geo], ... ]
    private int $n;

    public function __construct(private readonly Terrain $terrain)
    {
        $this->n = $terrain->w * $terrain->h;
        $this->buildGraph();
    }

    private function buildGraph(): void
    {
        $w = $this->terrain->w;
        $h = $this->terrain->h;
        $cell = Config::CELL_SIZE;
        $neighbors = [[1, 0], [-1, 0], [0, 1], [0, -1], [1, 1], [1, -1], [-1, 1], [-1, -1]];

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $u = $y * $w + $x;
                if (!$this->terrain->passable($x, $y)) {
                    $this->adj[$u] = [];
                    continue;
                }
                $edges = [];
                $eu = $this->terrain->elevAt($x, $y);
                $fu = $this->terrain->runFactor($x, $y);
                foreach ($neighbors as [$dx, $dy]) {
                    $nx = $x + $dx;
                    $ny = $y + $dy;
                    if (!$this->terrain->inBounds($nx, $ny) || !$this->terrain->passable($nx, $ny)) {
                        continue;
                    }
                    $geo = $cell * (($dx !== 0 && $dy !== 0) ? M_SQRT2 : 1.0);
                    $ev = $this->terrain->elevAt($nx, $ny);
                    $fv = $this->terrain->runFactor($nx, $ny);
                    $dh = $ev - $eu;
                    $climb = max(0.0, (float)$dh);
                    $slope = -$dh / $geo;
                    $steep = ($dh < 0 && $slope > Config::DOWNHILL_SLOPE) ? -$dh : 0.0;
                    $cost = $geo * ($fu + $fv) * 0.5
                        + $climb * Config::CLIMB_FACTOR
                        + $steep * Config::STEEP_DOWNHILL_FACTOR;
                    $edges[] = [$ny * $w + $nx, $cost, $climb, $steep, $geo];
                }
                $this->adj[$u] = $edges;
            }
        }
    }

    /** 找离给定格子最近的可通行格(BFS 扩散) */
    public function nearestPassable(int $x, int $y): ?array
    {
        if ($this->terrain->inBounds($x, $y) && $this->terrain->passable($x, $y)) {
            return [$x, $y];
        }
        $w = $this->terrain->w;
        $h = $this->terrain->h;
        for ($r = 1; $r < max($w, $h); $r++) {
            for ($dy = -$r; $dy <= $r; $dy++) {
                for ($dx = -$r; $dx <= $r; $dx++) {
                    if (max(abs($dx), abs($dy)) !== $r) continue;
                    $nx = $x + $dx;
                    $ny = $y + $dy;
                    if ($this->terrain->inBounds($nx, $ny) && $this->terrain->passable($nx, $ny)) {
                        return [$nx, $ny];
                    }
                }
            }
        }
        return null;
    }

    /**
     * 单源 Dijkstra。
     * 返回 ['dist' => 打包 float 串, 'prev' => 打包 int32 串]
     */
    public function singleSource(int $source): array
    {
        $INF = 1e18;
        $dist = array_fill(0, $this->n, $INF);
        $prev = array_fill(0, $this->n, -1);
        $dist[$source] = 0.0;

        // 简单二叉堆:[cost, node],SplPriorityQueue 是大顶堆,成本取负
        $heap = new SplPriorityQueue();
        $heap->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
        $heap->insert($source, 0.0);

        while (!$heap->isEmpty()) {
            $top = $heap->extract();
            $u = $top['data'];
            $du = -$top['priority'];
            if ($du > $dist[$u] + 1e-6) {
                continue; // 过期条目(惰性删除)
            }
            foreach ($this->adj[$u] as [$v, $cost]) {
                $nd = $du + $cost;
                if ($nd < $dist[$v]) {
                    $dist[$v] = $nd;
                    $prev[$v] = $u;
                    $heap->insert($v, -$nd);
                }
            }
        }

        $packedDist = '';
        $packedPrev = '';
        for ($i = 0; $i < $this->n; $i++) {
            $packedDist .= pack('g', $dist[$i] >= $INF / 2 ? -1.0 : (float)$dist[$i]);
            $packedPrev .= pack('l', $prev[$i]);
        }
        return ['dist' => $packedDist, 'prev' => $packedPrev];
    }

    /**
     * 读取打包距离。
     * unpack() 第三参数是"从 0 开始的字节偏移",元素 idx 位于 idx*4。
     */
    public static function unpackDist(string $packed, int $idx): float
    {
        if ($idx < 0 || $idx * 4 + 4 > strlen($packed)) {
            return INF;
        }
        $v = unpack('g', $packed, $idx * 4)[1];
        return $v < 0 ? INF : $v;
    }

    public static function unpackPrev(string $packed, int $idx): int
    {
        if ($idx < 0 || $idx * 4 + 4 > strlen($packed)) {
            return -1;
        }
        return unpack('l', $packed, $idx * 4)[1];
    }

    /** 沿前驱树回溯出格子序列(含两端)。$cur 既是节点 id 也是数组下标 */
    public function tracePath(string $prevPacked, int $source, int $target): array
    {
        if ($source === $target) return [$source];
        $path = [];
        $cur = $target;
        $guard = 0;
        while ($cur >= 0 && $guard++ <= $this->n) {
            $path[] = $cur;
            if ($cur === $source) {
                return array_reverse($path);
            }
            $next = Router::unpackPrev($prevPacked, $cur);
            if ($next < 0) {
                return []; // 链中断,不可达
            }
            $cur = $next;
        }
        return []; // 保护上限,防止异常环
    }

    /**
     * 两点之间的完整分析:最优路径 + 几何分离的备选路线 + 实测几何长度/累计爬高。
     *
     * @return array|null {cost, geo, climb, path, alternatives:[{cost,geo,climb,path,via:[x,y]}], hasChoice}
     */
    public function analyzeLeg(int $srcCell, int $dstCell, array $srcTree, array $dstTree): ?array
    {
        $bestCost = self::unpackDist($srcTree['dist'], $dstCell);
        if (is_infinite($bestCost)) {
            return null;
        }
        $bestPath = $this->tracePath($srcTree['prev'], $srcCell, $dstCell);
        if (!$bestPath) {
            return null;
        }

        // 备选:经由点聚类
        $w = $this->terrain->w;
        $sepCells = (int) round(Config::RC_GEO_SEP / Config::CELL_SIZE);
        $midFraction = 0.35;                 // 取路径中段 35%~65% 的格做聚类
        $clusterStep = max(2, (int)($sepCells / 2));
        $maxCost = $bestCost * (1.0 + Config::RC_COST_GAP);

        $ds = $srcTree['dist'];
        $dd = $dstTree['dist'];
        $ps = $srcTree['prev'];
        $pd = $dstTree['prev'];

        $clusters = []; // [cx, cy, bestViaCost, vx, vy]
        for ($v = 0; $v < $this->n; $v++) {
            $c1 = self::unpackDist($ds, $v);
            $c2 = self::unpackDist($dd, $v);
            if (is_infinite($c1) || is_infinite($c2)) continue;
            $vc = $c1 + $c2;
            if ($vc > $maxCost || $vc <= $bestCost * 1.01) continue;
            $vx = $v % $w;
            $vy = intdiv($v, $w);

            $matched = -1;
            foreach ($clusters as $ci => $c) {
                if (abs($c[0] - $vx) <= $sepCells && abs($c[1] - $vy) <= $sepCells) {
                    $matched = $ci;
                    break;
                }
            }
            if ($matched >= 0) {
                if ($vc < $clusters[$matched][2]) {
                    $clusters[$matched] = [$clusters[$matched][0], $clusters[$matched][1], $vc, $vx, $vy];
                }
            } else {
                $clusters[] = [$vx, $vy, $vc, $vx, $vy];
            }
        }

        // 聚类网格稀疏化:按簇中心取代表,控制总数
        $grid = [];
        foreach ($clusters as $c) {
            $gx = intdiv($c[0], $clusterStep);
            $gy = intdiv($c[1], $clusterStep);
            $key = "$gx:$gy";
            if (!isset($grid[$key]) || $c[2] < $grid[$key][2]) {
                $grid[$key] = $c;
            }
        }
        usort($grid, fn($a, $b) => $a[2] <=> $b[2]);

        $alternatives = [];
        $used = [];
        $bestMid = $bestPath[(int) (count($bestPath) * 0.5)] ?? $bestPath[0];
        $bmx = $bestMid % $w;
        $bmy = intdiv($bestMid, $w);

        foreach ($grid as $c) {
            [, , $vc, $vx, $vy] = $c;
            // 与最优路径中段必须几何分离
            if (abs($vx - $bmx) <= $sepCells && abs($vy - $bmy) <= $sepCells) {
                continue;
            }
            $via = $vy * $w + $vx;
            $p1 = $this->tracePath($ps, $srcCell, $via);
            $p2 = $this->tracePath($pd, $dstCell, $via);
            if (!$p1 || !$p2) continue;
            $full = array_merge($p1, array_slice($p2, 1));

            // 与已入选备选再做一次分离检查
            $ok = true;
            foreach ($used as $uv) {
                if (abs(($uv % $w) - $vx) <= $sepCells && abs(intdiv($uv, $w) - $vy) <= $sepCells) {
                    $ok = false;
                    break;
                }
            }
            if (!$ok) continue;

            $stats = $this->pathStats($full);
            if ($stats === null) continue;
            $alternatives[] = [
                'cost' => round($vc, 1),
                'geo' => round($stats['geo'], 1),
                'climb' => round($stats['climb'], 1),
                'path' => $this->pathToCoords($full),
                'via' => $this->terrain->cellToWorld($vx, $vy),
            ];
            $used[] = $via;
            if (count($alternatives) >= Config::RC_MAX) break;
        }

        $bestStats = $this->pathStats($bestPath);
        $legGeo = $bestStats['geo'];

        return [
            'cost' => round($bestCost, 1),
            'geo' => round($bestStats['geo'], 1),
            'climb' => round($bestStats['climb'], 1),
            'steep' => round($bestStats['steep'], 1),
            'path' => $this->pathToCoords($bestPath),
            'alternatives' => $alternatives,
            'hasChoice' => $legGeo >= Config::ROUTE_CHOICE_MIN && count($alternatives) > 0,
        ];
    }

    /** 沿格子序列累计几何长度、爬高、陡坡下降 */
    public function pathStats(array $path): ?array
    {
        if (count($path) < 2) return null;
        $w = $this->terrain->w;
        $geo = 0.0;
        $climb = 0.0;
        $steep = 0.0;
        for ($i = 1; $i < count($path); $i++) {
            $a = $path[$i - 1];
            $b = $path[$i];
            $ax = $a % $w; $ay = intdiv($a, $w);
            $bx = $b % $w; $by = intdiv($b, $w);
            $step = Config::CELL_SIZE * (($ax !== $bx && $ay !== $by) ? M_SQRT2 : 1.0);
            $geo += $step;
            $dh = $this->terrain->elevAt($bx, $by) - $this->terrain->elevAt($ax, $ay);
            if ($dh > 0) {
                $climb += $dh;
            } elseif (-$dh / $step > Config::DOWNHILL_SLOPE) {
                $steep += -$dh;
            }
        }
        return ['geo' => $geo, 'climb' => $climb, 'steep' => $steep];
    }

    /** 格子 id 序列 -> 实地坐标点序列 [[x,y],...] */
    public function pathToCoords(array $path): array
    {
        $w = $this->terrain->w;
        $out = [];
        // 抽稀:路径较长时每隔几个点取一个,减小 JSON 体积
        $stride = max(1, (int) (count($path) / 220));
        foreach ($path as $i => $id) {
            if ($i % $stride !== 0 && $i !== count($path) - 1) continue;
            $out[] = $this->terrain->cellToWorld($id % $w, intdiv($id, $w));
        }
        return $out;
    }
}
