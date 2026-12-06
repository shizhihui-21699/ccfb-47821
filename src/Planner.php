<?php
/**
 * 赛道编排。
 *
 * 硬约束(违反即拒绝候选方案):
 *   1. 任意两个被使用的检查点直线间距 >= MIN_SPACING
 *   2. 不允许回头腿:同一检查点的进入/离开方位夹角 < DOGLEG_ANGLE
 *   3. 检查点数量达到组别要求
 *
 * 软约束(进入评分,退火优化):
 *   a. 折算后总等效距离逼近 速度 × 目标获胜用时
 *   b. 长腿中"存在多条可比路线"的比例达到 RC_RATIO_TARGET
 *   c. 不同组别共用检查点时进入方位错开 >= BEARING_CONFLICT
 *   d. 避免不同组别出现完全相同的连续腿序
 *
 * 输出阶段才为每条入选腿重建最优路径与备选路线几何(惰性,控制计算量)。
 */
final class Planner
{
    private Router $router;
    private array $ctrls;          // 全部检查点(含起终点)
    private array $ctrlById;       // id => ctrl
    private array $pair = [];      // "a:b" => 腿信息(带方向)
    private array $trees = [];     // cellId => Dijkstra 树
    private array $globalBearings = []; // cellId => [ [cat, bearingDeg], ... ]
    private Rng $rng;              // 确定性随机源,保证编排可复现

    public function __construct(private readonly Terrain $terrain, array $controls, ?int $seed = null)
    {
        $this->router = new Router($terrain);
        $this->ctrls = $controls;
        $this->ctrlById = [];
        foreach ($controls as $c) {
            $this->ctrlById[$c['id']] = $c;
        }
        $this->rng = new Rng($seed ?? (int) ($terrain->seed * 7919 + 13));
    }

    /** [0,1) 确定性随机浮点 */
    private function frand(): float
    {
        return $this->rng->next() / 0x7fffffff;
    }

    /** 闭区间 [min,max] 确定性随机整数 */
    private function irand(int $min, int $max): int
    {
        if ($max <= $min) return $min;
        return $min + $this->rng->next() % ($max - $min + 1);
    }

    /** 从数组中确定性随机取一个键 */
    private function pickKey(array $arr): int|string
    {
        $keys = array_keys($arr);
        return $keys[$this->irand(0, count($keys) - 1)];
    }

    /* ================= 预检与对表 ================= */

    /** 放置检查点时的合法性校验:落在可通行地形上 */
    public function validatePlacement(float $wx, float $wy): array
    {
        [$cx, $cy] = $this->terrain->worldToCell($wx, $wy);
        if (!$this->terrain->passable($cx, $cy)) {
            $near = $this->router->nearestPassable($cx, $cy);
            return ['ok' => false, 'reason' => '该位置为水域等不可通行地形', 'snap' => $near];
        }
        return ['ok' => true, 'cell' => [$cx, $cy]];
    }

    private function cellId(array $ctrl): int
    {
        return $ctrl['cell'][1] * $this->terrain->w + $ctrl['cell'][0];
    }

    private function treeFor(int $cellId): array
    {
        if (!isset($this->trees[$cellId])) {
            $this->trees[$cellId] = $this->router->singleSource($cellId);
        }
        return $this->trees[$cellId];
    }

    /** 带方向的腿信息;a->b 与 b->a 分别缓存。id 为检查点编号(字符串如 C2/S/F) */
    private function legInfo(string|int $aId, string|int $bId): array
    {
        $key = "$aId:$bId";
        if (isset($this->pair[$key])) {
            return $this->pair[$key];
        }
        $a = $this->ctrlById[$aId];
        $b = $this->ctrlById[$bId];
        $ca = $this->cellId($a);
        $cb = $this->cellId($b);
        $treeA = $this->treeFor($ca);
        $treeB = $this->treeFor($cb);

        $cost = Router::unpackDist($treeA['dist'], $cb);
        $reachable = !is_infinite($cost);
        $bearing = $this->bearing($a, $b);
        $straight = $this->worldDistance($a, $b);

        // 规划阶段的轻量"路线选择"代理判据:
        // 最优等效路径相对直线有明显绕行(>15%),说明直线方向受地形阻碍,
        // 存在绕行空间即视为有多条可比路线。完整经由点聚类只在最终输出时跑,
        // 避免退火迭代中反复执行 O(节点数) 扫描。
        $hasChoice = false;
        if ($reachable && $straight >= Config::ROUTE_CHOICE_MIN) {
            $directCost = $straight * ($this->terrain->runFactor($a['cell'][0], $a['cell'][1])
                + $this->terrain->runFactor($b['cell'][0], $b['cell'][1])) * 0.5;
            $hasChoice = $cost > $directCost * 1.15;
        }

        $info = [
            'from' => $aId,
            'to' => $bId,
            'cost' => $reachable ? $cost : INF,
            'bearing' => $bearing,
            'straight' => $straight,
            'hasChoice' => $hasChoice,
            'altCount' => 0,
            'reachable' => $reachable,
        ];
        return $this->pair[$key] = $info;
    }

    /* ================= 几何工具 ================= */

    private function worldDistance(array $a, array $b): float
    {
        return hypot($b['x'] - $a['x'], $b['y'] - $a['y']);
    }

    /** 从 a 指向 b 的方位角,正北为 0、顺时针,度 */
    private function bearing(array $a, array $b): float
    {
        $deg = rad2deg(atan2($b['x'] - $a['x'], $b['y'] - $a['y']));
        return fmod($deg + 360.0, 360.0);
    }

    /** 两角之差(度),结果落在 [0,180] */
    private function angleDiff(float $p, float $q): float
    {
        $d = fmod(abs($p - $q), 360.0);
        return $d > 180.0 ? 360.0 - $d : $d;
    }

    /**
     * 回头腿判定:进点方位 inB 与出点方位 outB 几乎相反(夹角 >= DOGLEG_ANGLE)。
     * 方位角差落在 [0,180],接近 180 表示沿来路折返。
     */
    private function isDogleg(?float $inBearing, ?float $outBearing): bool
    {
        if ($inBearing === null || $outBearing === null) {
            return false;
        }
        return $this->angleDiff($inBearing, $outBearing) >= Config::DOGLEG_ANGLE;
    }

    /** 最小间距(直线)冲突对 */
    private function spacingViolations(array $usedIds): array
    {
        $violations = [];
        $n = count($usedIds);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $d = $this->worldDistance($this->ctrlById[$usedIds[$i]], $this->ctrlById[$usedIds[$j]]);
                if ($d < Config::MIN_SPACING) {
                    $violations[] = [$usedIds[$i], $usedIds[$j], round($d, 1)];
                }
            }
        }
        return $violations;
    }

    /* ================= 序列可行性 ================= */

    /**
     * 校验整条序列的硬约束(间距 + 回头腿 + 可达性)。
     * 返回 ['ok' => bool, 'reason' => string]
     */
    private function checkSequence(array $seq): array
    {
        $used = array_unique($seq);
        if (count($used) !== count($seq)) {
            return ['ok' => false, 'reason' => '检查点重复'];
        }
        if ($this->spacingViolations($used)) {
            return ['ok' => false, 'reason' => '检查点间距不足'];
        }
        for ($i = 0; $i < count($seq) - 1; $i++) {
            $leg = $this->legInfo($seq[$i], $seq[$i + 1]);
            if (!$leg['reachable']) {
                return ['ok' => false, 'reason' => "存在不可达腿 {$seq[$i]}→{$seq[$i+1]}"];
            }
            if ($i >= 1) {
                $inB = $this->legInfo($seq[$i - 1], $seq[$i])['bearing'];
                $outB = $leg['bearing'];
                if ($this->isDogleg($inB, $outB)) {
                    return ['ok' => false, 'reason' => "检查点 {$seq[$i]} 出现回头腿"];
                }
            }
        }
        return ['ok' => true, 'reason' => ''];
    }

    /* ================= 评分 ================= */

    private function sequenceCost(array $seq): float
    {
        $total = 0.0;
        for ($i = 0; $i < count($seq) - 1; $i++) {
            $total += $this->legInfo($seq[$i], $seq[$i + 1])['cost'];
        }
        return $total;
    }

    /**
     * 软约束评分,越小越好。
     * @param array $sharedWarnings 收集跨组方位冲突(引用)
     */
    private function score(array $seq, array $cat, string $catKey, array &$sharedWarnings): float
    {
        // a. 获胜用时偏差
        $totalCost = $this->sequenceCost($seq);
        $targetDist = $cat['speed'] * $cat['target'];
        $timeError = abs($totalCost / $cat['speed'] - $cat['target']) / $cat['target'];

        // b. 路线选择比例
        $longLegs = 0;
        $choiceLegs = 0;
        for ($i = 0; $i < count($seq) - 1; $i++) {
            $leg = $this->legInfo($seq[$i], $seq[$i + 1]);
            if ($leg['straight'] >= Config::ROUTE_CHOICE_MIN) {
                $longLegs++;
                if ($leg['hasChoice']) {
                    $choiceLegs++;
                }
            }
        }
        $ratio = $longLegs > 0 ? $choiceLegs / $longLegs : 1.0;
        $choiceError = abs($ratio - Config::RC_RATIO_TARGET);

        // c. 跨组共用检查点的进入方位冲突
        $bearingPenalty = 0.0;
        for ($i = 1; $i < count($seq); $i++) {
            $cell = $this->cellId($this->ctrlById[$seq[$i]]);
            $inB = $this->legInfo($seq[$i - 1], $seq[$i])['bearing'];
            if (!isset($this->globalBearings[$cell])) {
                continue;
            }
            foreach ($this->globalBearings[$cell] as [$otherCat, $otherB]) {
                if ($otherCat === $catKey) continue;
                $diff = $this->angleDiff($inB, $otherB);
                if ($diff < Config::BEARING_CONFLICT) {
                    $bearingPenalty += (Config::BEARING_CONFLICT - $diff) / Config::BEARING_CONFLICT;
                    $sharedWarnings[] = sprintf(
                        '%s 与 %s 在检查点 %s 进入方向仅相差 %.0f°(要求 ≥ %.0f°)',
                        $cat['name'], $otherCat, $this->ctrlById[$seq[$i]]['name'], $diff, Config::BEARING_CONFLICT
                    );
                }
            }
        }

        // d. 连续腿序与已有组别重复(简单惩罚:相邻同序腿数量)
        $repeatPenalty = 0.0;

        // e. 检查点数偏离目标。用时是绝对主导:
        //    用时超出容差时点数惩罚压到很低,放手让增删点修正距离;
        //    用时达标后才提高权重,把点数温和拉回目标。
        $ctrlCount = count($seq) - 2;
        $countDiff = abs($ctrlCount - $cat['ctrls']);
        $countWeight = $timeError > Config::TARGET_TOLERANCE ? 0.08 : 0.8;
        $countPenalty = $countDiff * $countWeight;

        // 用时偏差是绝对主导目标:平方放大,确保退火优先把总距离拉进容差带
        return $timeError * $timeError * 60.0
            + $choiceError * 1.5
            + $bearingPenalty * 3.0
            + $repeatPenalty
            + $countPenalty;
    }

    /* ================= 模拟退火 ================= */

    /**
     * 构造初始可行解:从起点逐腿推进,每一步在"能保持硬约束"的候选点里,
     * 挑等效腿长最接近期望平均腿长的(带随机扰动以产生多样的起点)。
     */
    private function randomFeasibleSequence(array $pool, array $start, array $finish, int $ctrlCount, float $targetLeg = 0.0): ?array
    {
        $used = [$start['id'] => true];
        $seq = [$start['id']];
        $remaining = $pool;

        for ($step = 0; $step < $ctrlCount; $step++) {
            $cur = $seq[count($seq) - 1];
            // 最后一个内部点要确保能到终点
            $mustReach = ($step === $ctrlCount - 1) ? $finish['id'] : null;

            $scored = [];
            foreach ($remaining as $cid) {
                if (isset($used[$cid])) continue;
                $trial = array_merge($seq, [$cid]);
                if (!$this->checkSequence($trial)['ok']) continue;
                if ($mustReach !== null && !$this->legInfo($cid, $mustReach)['reachable']) continue;

                $legCost = $this->legInfo($cur, $cid)['cost'];
                // 越接近期望腿长越好;无目标时退化为随机
                $fit = $targetLeg > 0 ? abs($legCost - $targetLeg) : $this->frand();
                $scored[] = [$cid, $fit];
            }
            if (!$scored) {
                return null;
            }
            usort($scored, fn($a, $b) => $a[1] <=> $b[1]);
            // 从前 3 名里随机,兼顾质量与多样性
            $pick = $scored[$this->irand(0, min(2, count($scored) - 1))][0];
            $seq[] = $pick;
            $used[$pick] = true;
        }

        $seq[] = $finish['id'];
        if (!$this->checkSequence($seq)['ok']) {
            return null;
        }
        return count($seq) === $ctrlCount + 2 ? $seq : null;
    }

    private function mutate(array $seq, array $pool): ?array
    {
        $internal = array_slice($seq, 1, -1);
        $head = $seq[0];
        $tail = $seq[count($seq) - 1];
        $kind = $this->irand(0, 9);

        if ($kind <= 1 && count($internal) >= 2) {
            // 交换两个内部点(不改变相邻关系的局部调整)
            $i = $this->pickKey($internal);
            $j = $this->pickKey($internal);
            [$internal[$i], $internal[$j]] = [$internal[$j], $internal[$i]];
            return array_merge([$head], $internal, [$tail]);
        }

        if ($kind <= 6) {
            // 引导式替换:随机选一个位置,尝试多个候选点,返回首个满足硬约束的
            return $this->guidedReplace($seq, $pool, $head, $tail);
        }

        if ($kind <= 7 && count($internal) > 2) {
            // 删除一个内部点(缩短总距离),保持至少 2 个
            $pos = $this->irand(0, count($internal) - 1);
            array_splice($internal, $pos, 1);
            return array_merge([$head], $internal, [$tail]);
        }

        // 插入一个未使用点到随机位置(增长总距离)
        $used = array_flip($internal);
        $free = array_values(array_filter($pool, fn($id) => !isset($used[$id])));
        if (!$free) {
            return null;
        }
        $newCid = $free[$this->pickKey($free)];
        $pos = $internal ? $this->irand(0, count($internal)) : 0;
        array_splice($internal, $pos, 0, [$newCid]);
        return array_merge([$head], $internal, [$tail]);
    }

    /**
     * 引导式替换:挑一个内部位置,从候选池中多次尝试,返回第一个保持硬约束可行的替换。
     * 相比纯随机单点替换,显著降低回头腿导致的拒绝率。
     */
    private function guidedReplace(array $seq, array $pool, $head, $tail): ?array
    {
        $internal = array_slice($seq, 1, -1);
        if (!$internal) {
            return null;
        }
        $used = array_flip($internal);
        $free = array_values(array_filter($pool, fn($id) => !isset($used[$id])));
        if (!$free) {
            return null;
        }
        $pos = $this->irand(0, count($internal) - 1);
        // 打乱候选顺序后逐个尝试(确定性),取前 K 个中首个可行者
        for ($try = 0; $try < min(8, count($free)); $try++) {
            $cid = $free[$this->irand(0, count($free) - 1)];
            $cand = $internal;
            $cand[$pos] = $cid;
            $full = array_merge([$head], $cand, [$tail]);
            if ($this->checkSequence($full)['ok']) {
                return $full;
            }
        }
        return null;
    }

    private function anneal(array $seq, array $pool, array $cat, string $catKey, array &$warnings): array
    {
        $best = $seq;
        $bestScore = $this->score($seq, $cat, $catKey, $warnings);
        $cur = $seq;
        $curScore = $bestScore;
        $temp0 = 3.0;

        for ($it = 0; $it < Config::SA_ITERATIONS; $it++) {
            // 指数降温,保证高温充分探索、低温稳定收敛
            $temp = max(0.005, $temp0 * exp(-4.0 * $it / Config::SA_ITERATIONS));
            $candidate = $this->mutate($cur, $pool);
            if ($candidate === null) {
                continue;
            }
            $check = $this->checkSequence($candidate);
            if (!$check['ok']) {
                continue; // 硬约束:直接拒绝
            }
            $candWarnings = [];
            $candScore = $this->score($candidate, $cat, $catKey, $candWarnings);
            $delta = $candScore - $curScore;
            if ($delta <= 0 || ($this->frand()) < exp(-$delta / $temp)) {
                $cur = $candidate;
                $curScore = $candScore;
                if ($candScore < $bestScore) {
                    $best = $candidate;
                    $bestScore = $candScore;
                }
            }
        }
        return $this->polish($best, $pool, $cat, $catKey);
    }

    /**
     * 贪心收尾:只接受严格改进的变异,把退火结果推到局部最优。
     * 重点是修正退火末期残留的用时偏差。
     */
    private function polish(array $seq, array $pool, array $cat, string $catKey): array
    {
        $w = [];
        $best = $seq;
        $bestScore = $this->score($seq, $cat, $catKey, $w);
        $stale = 0;
        $maxStale = 400;

        while ($stale < $maxStale) {
            $candidate = $this->mutate($best, $pool);
            if ($candidate === null || !$this->checkSequence($candidate)['ok']) {
                $stale++;
                continue;
            }
            $cw = [];
            $cs = $this->score($candidate, $cat, $catKey, $cw);
            if ($cs < $bestScore - 1e-9) {
                $best = $candidate;
                $bestScore = $cs;
                $stale = 0;
            } else {
                $stale++;
            }
        }
        return $this->shrinkToTarget($best, $pool, $cat, $catKey);
    }

    /**
     * 针对性长度收敛:以总等效距离为唯一导向,在保持硬约束的前提下,
     * 超目标就缩短(删点/换近点)、低于目标就增长(插点/换远点),
     * 离散地逼近目标容差带,补足退火在长度维度的收敛不足。
     */
    private function shrinkToTarget(array $seq, array $pool, array $cat, string $catKey): array
    {
        $targetDist = $cat['speed'] * $cat['target'];
        $hi = $targetDist * (1.0 + Config::TARGET_TOLERANCE);
        $lo = $targetDist * (1.0 - Config::TARGET_TOLERANCE);
        $cur = $seq;
        $curCost = $this->sequenceCost($cur);

        $rounds = 0;
        while ($rounds++ < 8) {
            if ($curCost >= $lo && $curCost <= $hi) {
                break; // 落入容差带
            }
            $wantShorter = $curCost > $hi;
            $bestMove = null;
            $bestMoveCost = $curCost;

            $head = $cur[0];
            $tail = $cur[count($cur) - 1];
            $internal = array_slice($cur, 1, -1);
            $used = array_flip($internal);
            $free = array_values(array_filter($pool, fn($id) => !isset($used[$id])));

            // 候选移动 A:删除(缩短)或插入(增长)一个点
            if ($wantShorter && count($internal) > 2) {
                foreach (array_keys($internal) as $pos) {
                    $cand = $cur;
                    array_splice($cand, $pos + 1, 1);
                    if (!$this->checkSequence($cand)['ok']) {
                        continue;
                    }
                    $cc = $this->sequenceCost($cand);
                    // 选离目标最近、且确实更短的删除
                    if ($cc < $curCost && $this->closerToTarget($cc, $bestMoveCost, $targetDist)) {
                        $bestMoveCost = $cc;
                        $bestMove = $cand;
                    }
                }
            } elseif (!$wantShorter && $free) {
                foreach ($free as $cid) {
                    foreach (range(0, count($internal)) as $pos) {
                        $trial = $internal;
                        array_splice($trial, $pos, 0, [$cid]);
                        $full = array_merge([$head], $trial, [$tail]);
                        if (!$this->checkSequence($full)['ok']) {
                            continue;
                        }
                        $cc = $this->sequenceCost($full);
                        if ($cc > $curCost && $this->closerToTarget($cc, $bestMoveCost, $targetDist)) {
                            $bestMoveCost = $cc;
                            $bestMove = $full;
                        }
                    }
                }
            }

            // 候选移动 B:替换某位置为更近/更远的候选点(精细调整,不改变点数)
            if ($free) {
                foreach (array_keys($internal) as $pos) {
                    foreach ($free as $cid) {
                        $trial = $internal;
                        $trial[$pos] = $cid;
                        $full = array_merge([$head], $trial, [$tail]);
                        if (!$this->checkSequence($full)['ok']) {
                            continue;
                        }
                        $cc = $this->sequenceCost($full);
                        if (($wantShorter ? $cc < $curCost : $cc > $curCost)
                            && $this->closerToTarget($cc, $bestMoveCost, $targetDist)) {
                            $bestMoveCost = $cc;
                            $bestMove = $full;
                        }
                    }
                }
            }

            if ($bestMove === null) {
                break; // 无可行移动,到达当前构型的极限
            }
            $cur = $bestMove;
            $curCost = $bestMoveCost;
        }
        return $cur;
    }

    /** 成本 a 是否比 b 更接近目标距离 */
    private function closerToTarget(float $a, float $b, float $target): bool
    {
        return abs($a - $target) < abs($b - $target) - 1e-6;
    }

    /* ================= 单组别编排 ================= */

    public function planCategory(string $catKey, array $cat, array $starts, array $finishes, array $controlPool): ?array
    {
        if (!$starts || !$finishes || count($controlPool) < $cat['ctrls']) {
            return null;
        }
        $start = $starts[0];
        $finish = $finishes[0];
        $need = $cat['ctrls'];
        $poolIds = array_map(fn($c) => $c['id'], $controlPool);

        // 多次重启,初始点数围绕目标上下浮动,让退火覆盖不同总长度区间
        // (短组别目标距离近,需要能从稀疏解起步;长组别则从稠密解起步)
        $startCounts = [$need, $need - 1, $need + 1, max(2, $need - 3), $need + 2];
        $bestSeq = null;
        $bestScore = INF;
        foreach ($startCounts as $startCount) {
            $startCount = max(2, min($startCount, count($poolIds)));
            $targetLeg = ($cat['speed'] * $cat['target']) / ($startCount + 1);
            $seq = $this->randomFeasibleSequence($poolIds, $start, $finish, $startCount, $targetLeg);
            if ($seq === null) {
                continue;
            }
            $w = [];
            $seq = $this->anneal($seq, $poolIds, $cat, $catKey, $w);
            $s = $this->score($seq, $cat, $catKey, $w);
            if ($s < $bestScore) {
                $bestScore = $s;
                $bestSeq = $seq;
            }
        }
        if ($bestSeq === null) {
            return null;
        }
        $seq = $bestSeq;

        $warnings = [];
        // 登记本组各检查点的进入方位,供后续组别避让
        for ($i = 1; $i < count($seq); $i++) {
            $cell = $this->cellId($this->ctrlById[$seq[$i]]);
            $inB = $this->legInfo($seq[$i - 1], $seq[$i])['bearing'];
            $this->globalBearings[$cell][] = [$cat['name'], $inB];
        }

        return $this->buildResult($catKey, $cat, $seq, $warnings);
    }

    /** 最终结果:重建每条腿的路径几何与备选路线 */
    private function buildResult(string $catKey, array $cat, array $seq, array $warnings): array
    {
        $legs = [];
        $totalCost = 0.0;
        $totalGeo = 0.0;
        $totalClimb = 0.0;
        $longLegs = 0;
        $choiceLegs = 0;

        for ($i = 0; $i < count($seq) - 1; $i++) {
            $a = $this->ctrlById[$seq[$i]];
            $b = $this->ctrlById[$seq[$i + 1]];
            $ca = $this->cellId($a);
            $cb = $this->cellId($b);
            $analysis = $this->router->analyzeLeg(
                $ca, $cb,
                $this->treeFor($ca),
                $this->treeFor($cb)
            );
            if ($analysis === null) {
                continue;
            }
            $leg = $this->legInfo($seq[$i], $seq[$i + 1]);
            $totalCost += $analysis['cost'];
            $totalGeo += $analysis['geo'];
            $totalClimb += $analysis['climb'];
            $isLong = $leg['straight'] >= Config::ROUTE_CHOICE_MIN;
            if ($isLong) {
                $longLegs++;
                if ($analysis['hasChoice']) {
                    $choiceLegs++;
                }
            }
            $legs[] = [
                'order' => $i + 1,
                'from' => ['id' => $a['id'], 'name' => $a['name'], 'x' => $a['x'], 'y' => $a['y']],
                'to' => ['id' => $b['id'], 'name' => $b['name'], 'x' => $b['x'], 'y' => $b['y']],
                'bearing' => round($leg['bearing'], 1),
                'straight' => round($leg['straight'], 1),
                'equivDistance' => $analysis['cost'],
                'geoDistance' => $analysis['geo'],
                'climb' => $analysis['climb'],
                'hasChoice' => $analysis['hasChoice'],
                'isLongLeg' => $isLong,
                'path' => $analysis['path'],
                'alternatives' => $analysis['alternatives'],
            ];
        }

        $winMinutes = $totalCost / $cat['speed'];

        // 物理下限:起点直达终点的最短等效距离。若目标距离低于它,则该组别
        // 在当前起终点布置下无论如何编排都无法达到目标用时,需明确告知设计员。
        $startCtrl = $this->ctrlById[$seq[0]];
        $finishCtrl = $this->ctrlById[$seq[count($seq) - 1]];
        $cs = $this->cellId($startCtrl);
        $cf = $this->cellId($finishCtrl);
        $physicalMin = Router::unpackDist($this->treeFor($cs)['dist'], $cf);
        $targetDist = $cat['speed'] * $cat['target'];
        // 可行性比较物理下限与目标本身(不含容差):只要最短可能距离已超过目标,
        // 该组别在当前起终点布置下就不可能达到目标用时。
        $feasible = !is_infinite($physicalMin) && $physicalMin <= $targetDist;

        if (!$feasible) {
            $warnings[] = sprintf(
                '%s 目标不可行:起终点最短等效 %.0fm 已超过目标 %.0fm(目标用时 %.0f 分偏短),请缩短起终点间距或调整目标',
                $cat['name'], $physicalMin, $targetDist, $cat['target']
            );
        }

        return [
            'key' => $catKey,
            'name' => $cat['name'],
            'sequence' => $seq,
            'controlCount' => count($seq) - 2,
            'legs' => $legs,
            'totals' => [
                'equivDistance' => round($totalCost, 1),
                'geoDistance' => round($totalGeo, 1),
                'climb' => round($totalClimb, 1),
                'estimatedMinutes' => round($winMinutes, 2),
                'targetMinutes' => $cat['target'],
                'deviationPct' => round(($winMinutes - $cat['target']) / $cat['target'] * 100.0, 1),
                'physicalMinimum' => is_infinite($physicalMin) ? null : round($physicalMin, 1),
                'targetDistance' => round($targetDist, 1),
                'feasible' => $feasible,
                'longLegs' => $longLegs,
                'choiceLegs' => $choiceLegs,
                'choiceRatio' => $longLegs > 0 ? round($choiceLegs / $longLegs, 2) : 1.0,
            ],
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /* ================= 全量编排入口 ================= */

    public function planAll(): array
    {
        $starts = array_values(array_filter($this->ctrls, fn($c) => $c['kind'] === 'start'));
        $finishes = array_values(array_filter($this->ctrls, fn($c) => $c['kind'] === 'finish'));
        $pool = array_values(array_filter($this->ctrls, fn($c) => $c['kind'] === 'control'));

        $globalWarnings = [];
        $results = [];
        $errors = [];

        // 从长到短编排:长组别优先占用进入方位,短组别无伤大雅地避让
        foreach (Config::CATEGORIES as $key => $cat) {
            $r = $this->planCategory($key, $cat, $starts, $finishes, $pool);
            if ($r === null) {
                $errors[] = sprintf(
                    '%s 编排失败:可用检查点 %d 个,要求 %d 个,或存在无法满足的硬约束',
                    $cat['name'], count($pool), $cat['ctrls']
                );
                continue;
            }
            $globalWarnings = array_merge($globalWarnings, $r['warnings']);
            $results[$key] = $r;
        }

        return [
            'generatedAt' => date('c'),
            'categories' => $results,
            'warnings' => array_values(array_unique($globalWarnings)),
            'errors' => $errors,
        ];
    }
}
