<?php
/**
 * 合成地形:确定性值噪声生成高程,叠加河流、池塘、路网、沼泽、密林。
 * 数据以两个等长数组保存:elev(高程,米)与 type(地形类型 id)。
 */
final class Terrain
{
    public const OPEN = 0;
    public const FOREST = 1;
    public const THICKET = 2;
    public const MARSH = 3;
    public const ROAD = 4;
    public const WATER = 5;

    public const TYPE_NAMES = ['open', 'forest', 'thicket', 'marsh', 'road', 'water'];

    public function __construct(
        public readonly int $w,
        public readonly int $h,
        public readonly array $elev,   // int[],单位米
        public readonly array $type,   // int[],见上方常量
        public readonly int $seed
    ) {}

    /* ---------------- 坐标换算 ---------------- */

    public function idx(int $x, int $y): int
    {
        return $y * $this->w + $x;
    }

    public function inBounds(int $x, int $y): bool
    {
        return $x >= 0 && $y >= 0 && $x < $this->w && $y < $this->h;
    }

    /** 格心 -> 实地坐标(米,左上角原点) */
    public function cellToWorld(int $x, int $y): array
    {
        return [
            ($x + 0.5) * Config::CELL_SIZE,
            ($y + 0.5) * Config::CELL_SIZE,
        ];
    }

    /** 实地坐标 -> 最近格子 */
    public function worldToCell(float $wx, float $wy): array
    {
        $x = (int) floor($wx / Config::CELL_SIZE);
        $y = (int) floor($wy / Config::CELL_SIZE);
        $x = max(0, min($this->w - 1, $x));
        $y = max(0, min($this->h - 1, $y));
        return [$x, $y];
    }

    public function elevAt(int $x, int $y): int
    {
        return $this->elev[$this->idx($x, $y)];
    }

    public function typeAt(int $x, int $y): int
    {
        return $this->idx($x, $y) < count($this->type) ? $this->type[$this->idx($x, $y)] : self::WATER;
    }

    public function passable(int $x, int $y): bool
    {
        return $this->typeAt($x, $y) !== self::WATER;
    }

    /** 从目标格向外 BFS 扩散,返回最近的可通行格;自身可通行时直接返回 */
    public function nearestPassableCell(int $x, int $y): array
    {
        if ($this->inBounds($x, $y) && $this->passable($x, $y)) {
            return [$x, $y];
        }
        for ($r = 1; $r < max($this->w, $this->h); $r++) {
            for ($dy = -$r; $dy <= $r; $dy++) {
                for ($dx = -$r; $dx <= $r; $dx++) {
                    if (max(abs($dx), abs($dy)) !== $r) continue;
                    $nx = $x + $dx;
                    $ny = $y + $dy;
                    if ($this->inBounds($nx, $ny) && $this->passable($nx, $ny)) {
                        return [$nx, $ny];
                    }
                }
            }
        }
        return [$x, $y];
    }

    public function runFactor(int $x, int $y): float
    {
        return Config::RUN_FACTOR[self::TYPE_NAMES[$this->typeAt($x, $y)]] ?? 1.2;
    }

    /* ---------------- 地形生成 ---------------- */

    public static function generate(int $w, int $h, int $seed): self
    {
        $rng = new Rng($seed);

        // --- 1. 多倍频值噪声高程 ---
        $noise = new ValueNoise($seed);
        $elev = array_fill(0, $w * $h, 0);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $nx = $x / $w;
                $ny = $y / $h;
                $base = $noise->fbm($nx * 3.0, $ny * 3.0, 4);          // 0..1 起伏
                $ridge = 1.0 - abs(2.0 * $noise->fbm($nx * 1.6 + 5.2, $ny * 1.6 + 1.3, 3) - 1.0);
                $e = 35.0 + 95.0 * $base + 35.0 * $ridge;
                $elev[$y * $w + $x] = (int) round($e);
            }
        }

        $type = array_fill(0, $w * $h, self::FOREST);
        $nearWater = array_fill(0, $w * $h, false);

        // --- 2. 河流(从一边蜿蜒到另一边的随机游走) ---
        $startEdge = $rng->int(0, 3);
        [$rx, $ry] = self::edgePoint($rng, $w, $h, $startEdge);
        $steps = 0;
        $maxSteps = $w * $h;
        while ($steps++ < $maxSteps) {
            self::stamp($type, $nearWater, $w, $h, $rx, $ry);
            // 朝离开起始边的方向偏置
            $dirs = self::biasedDirs($rng, $startEdge);
            [$dx, $dy] = $dirs[$rng->int(0, count($dirs) - 1)];
            $nx = $rx + $dx;
            $ny = $ry + $dy;
            if ($nx < 0 || $ny < 0 || $nx >= $w || $ny >= $h) {
                break; // 到达对侧边界
            }
            $rx = $nx;
            $ry = $ny;
        }

        // --- 3. 池塘(2 个) ---
        for ($p = 0; $p < 2; $p++) {
            $cx = $rng->int((int)($w * 0.15), (int)($w * 0.85));
            $cy = $rng->int((int)($h * 0.15), (int)($h * 0.85));
            $r = $rng->int(4, 8);
            for ($y = $cy - $r - 1; $y <= $cy + $r + 1; $y++) {
                for ($x = $cx - $r - 1; $x <= $cx + $r + 1; $x++) {
                    if ($x < 0 || $y < 0 || $x >= $w || $y >= $h) continue;
                    $d = sqrt((($x - $cx) ** 2) + (($y - $cy) ** 2)) + $rng->float(-0.7, 0.7);
                    if ($d <= $r) {
                        $type[$y * $w + $x] = self::WATER;
                    } elseif ($d <= $r + 1.5) {
                        $nearWater[$y * $w + $x] = true;
                    }
                }
            }
        }

        // --- 4. 路网(3 条折线主干道 + 2 条支路),水域不铺路 ---
        $roadCells = [];
        $roads = 3 + 2;
        for ($r = 0; $r < $roads; $r++) {
            $points = [];
            $pts = 3 + $rng->int(0, 2);
            for ($i = 0; $i < $pts; $i++) {
                $points[] = [$rng->int(4, $w - 5), $rng->int(4, $h - 5)];
            }
            if ($r >= 3) {
                // 支路:从已有路网的某点出发
                $points[0] = $roadCells ? $roadCells[$rng->int(0, count($roadCells) - 1)] : $points[0];
            }
            for ($i = 0; $i < count($points) - 1; $i++) {
                foreach (self::lineCells($points[$i][0], $points[$i][1], $points[$i + 1][0], $points[$i + 1][1]) as [$lx, $ly]) {
                    if ($lx < 0 || $ly < 0 || $lx >= $w || $ly >= $h) continue;
                    $id = $ly * $w + $lx;
                    if ($type[$id] !== self::WATER) {
                        $type[$id] = self::ROAD;
                        $roadCells[] = [$lx, $ly];
                    }
                }
            }
        }

        // --- 5. 沼泽(临水低地)与密林(独立噪声阈值) ---
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $id = $y * $w + $x;
                if ($type[$id] === self::WATER || $type[$id] === self::ROAD) continue;
                $wet = $noise->fbm($x / 22.0 + 11.1, $y / 22.0 + 4.7, 3);
                $dense = $noise->fbm($x / 17.0 + 33.3, $y / 17.0 + 21.9, 3);
                if ($nearWater[$id] && $elev[$id] < 75 && $wet > 0.42) {
                    $type[$id] = self::MARSH;
                } elseif ($dense > 0.62) {
                    $type[$id] = self::THICKET;
                } elseif ($dense < 0.30) {
                    $type[$id] = self::OPEN;
                } else {
                    $type[$id] = self::FOREST;
                }
            }
        }

        return new self($w, $h, $elev, $type, $seed);
    }

    private static function stamp(array &$type, array &$nearWater, int $w, int $h, int $x, int $y): void
    {
        for ($dy = -1; $dy <= 1; $dy++) {
            for ($dx = -1; $dx <= 1; $dx++) {
                $nx = $x + $dx;
                $ny = $y + $dy;
                if ($nx < 0 || $ny < 0 || $nx >= $w || $ny >= $h) continue;
                $id = $ny * $w + $nx;
                if (max(abs($dx), abs($dy)) === 0) {
                    $type[$id] = self::WATER;
                } elseif ($type[$id] !== self::WATER) {
                    $nearWater[$id] = true;
                }
            }
        }
    }

    private static function edgePoint(Rng $rng, int $w, int $h, int $edge): array
    {
        return match ($edge) {
            0 => [$rng->int(0, $w - 1), 0],
            1 => [$w - 1, $rng->int(0, $h - 1)],
            2 => [$rng->int(0, $w - 1), $h - 1],
            default => [0, $rng->int(0, $h - 1)],
        };
    }

    /** 方向集合:整体朝起始边的反方向走,保留少量随机转向 */
    private static function biasedDirs(Rng $rng, int $startEdge): array
    {
        $opp = match ($startEdge) {
            0 => [[1, 1], [0, 1], [-1, 1]],
            1 => [[-1, 0], [-1, 1], [-1, -1]],
            2 => [[0, -1], [1, -1], [-1, -1]],
            default => [[1, 0], [1, 1], [1, -1]],
        };
        $jitter = [[1, 0], [-1, 0], [0, 1], [0, -1]];
        return array_merge($opp, [$jitter[$rng->int(0, 3)]], [$jitter[$rng->int(0, 3)]]);
    }

    /** Bresenham 折线栅格化 */
    public static function lineCells(int $x0, int $y0, int $x1, int $y1): array
    {
        $cells = [];
        $dx = abs($x1 - $x0);
        $dy = -abs($y1 - $y0);
        $sx = $x0 < $x1 ? 1 : -1;
        $sy = $y0 < $y1 ? 1 : -1;
        $err = $dx + $dy;
        $x = $x0;
        $y = $y0;
        while (true) {
            $cells[] = [$x, $y];
            if ($x === $x1 && $y === $y1) break;
            $e2 = 2 * $err;
            if ($e2 >= $dy) { $err += $dy; $x += $sx; }
            if ($e2 <= $dx) { $err += $dx; $y += $sy; }
        }
        return $cells;
    }

    public function toArray(): array
    {
        return [
            'w' => $this->w,
            'h' => $this->h,
            'seed' => $this->seed,
            'elev' => $this->elev,
            'type' => $this->type,
            'cell' => Config::CELL_SIZE,
        ];
    }

    public static function fromArray(array $d): self
    {
        return new self((int)$d['w'], (int)$d['h'], $d['elev'], $d['type'], (int)($d['seed'] ?? 0));
    }
}
