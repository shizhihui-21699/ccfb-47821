<?php
/**
 * 全局配置:地形参数、爬高折算系数、各组别目标与规则参数。
 */
final class Config
{
    /* ---------- 地形网格 ---------- */
    public const GRID_W = 160;          // 横向格数
    public const GRID_H = 120;          // 纵向格数
    public const CELL_SIZE = 20.0;      // 每格实地距离(米)

    /* ---------- 地形可跑性系数(乘到水平距离上) ---------- */
    public const RUN_FACTOR = [
        'open'    => 1.00, // 开阔地
        'forest'  => 1.20, // 普通林地
        'thicket' => 1.80, // 密林/灌丛
        'marsh'   => 2.50, // 沼泽
        'road'    => 0.85, // 路网
        'water'   => 0.0,  // 水域(不可通行)
    ];

    /* ---------- 爬高折算(Naismith 思想) ----------
     * 等效距离 = 水平距离 × 可跑系数
     *           + 上升量 × CLIMB_FACTOR
     *           + 陡坡下降量 × STEEP_DOWNHILL_FACTOR   (仅当坡度 > DOWNHILL_SLOPE 时)
     * 8 即每爬高 1 米相当于平跑 8 米,对应爬坡约 12.5% 的附加时间,经典经验值。
     */
    public const CLIMB_FACTOR = 8.0;
    public const STEEP_DOWNHILL_FACTOR = 2.0;
    public const DOWNHILL_SLOPE = 0.25; // 25% 以上的下降才计减速

    /* ---------- 赛道规则 ---------- */
    public const MIN_SPACING = 150.0;          // 检查点之间最小间距(米)
    /* 回头腿:进点方位与出点方位的夹角。两方位几乎相反(接近 180°)才是原路折返,
     * 即"进来的路又出去"。夹角 >= 150° 判为回头腿。 */
    public const DOGLEG_ANGLE = 150.0;
    public const BEARING_CONFLICT = 30.0;      // 不同组别共用点进入方向错开阈值(度)
    public const ROUTE_CHOICE_MIN = 350.0;     // 腿长超过该值才要求存在路线选择(米)
    public const RC_RATIO_TARGET = 0.45;       // 长腿中"有多条可比路线"的目标占比
    public const RC_COST_GAP = 0.12;           // 备选路线与最优路线成本差 12% 以内才算可比
    public const RC_GEO_SEP = 60.0;            // 备选路线与最优路线几何分离阈值(米)
    public const RC_MAX = 3;                   // 每条腿最多保留的备选路线数

    /* ---------- 组别 ----------
     * speed: 预计获胜者的平跑速度(米/分钟,等效距离口径)
     * target: 预计获胜用时(分钟)
     * ctrls: 检查点数量目标(不含起终点)
     */
    public const CATEGORIES = [
        'elite' => ['name' => '精英组', 'speed' => 250.0, 'target' => 35.0, 'ctrls' => 14],
        'long'  => ['name' => '成年组', 'speed' => 220.0, 'target' => 30.0, 'ctrls' => 11],
        'mid'   => ['name' => '中级组', 'speed' => 190.0, 'target' => 25.0, 'ctrls' => 9],
        'short' => ['name' => '入门组', 'speed' => 160.0, 'target' => 20.0, 'ctrls' => 7],
        'youth' => ['name' => '青少年组', 'speed' => 150.0, 'target' => 15.0, 'ctrls' => 5],
    ];

    public const TARGET_TOLERANCE = 0.12; // 获胜用时允许 ±12%(离散检查点的分辨率极限)

    /* ---------- 模拟退火 ---------- */
    public const SA_ITERATIONS = 6000;

    /* ---------- 存储 ---------- */
    public static function stateFile(): string
    {
        return dirname(__DIR__) . '/data/state.json';
    }
}
