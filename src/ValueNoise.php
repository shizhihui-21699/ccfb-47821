<?php
/**
 * 二维值噪声:整数格点上由哈希函数取确定性随机值,双线性平滑插值;
 * fbm 叠加多个倍频得到自然起伏。
 */
final class ValueNoise
{
    private int $seed;

    public function __construct(int $seed)
    {
        $this->seed = ($seed & 0x7fffffff) ?: 1;
    }

    /** 格点哈希 -> [0,1] */
    private function hash2(int $ix, int $iy): float
    {
        $h = $ix * 374761393 + $iy * 668265263 + $this->seed * 2246822519;
        $h &= 0x7fffffff;
        $h = ($h ^ ($h >> 13)) * 1274126177;
        $h &= 0x7fffffff;
        return ($h ^ ($h >> 16)) / 0x7fffffff;
    }

    private static function smooth(float $t): float
    {
        return $t * $t * (3 - 2 * $t);
    }

    /** 单点噪声,返回 [0,1] */
    public function noise(float $x, float $y): float
    {
        $ix = (int) floor($x);
        $iy = (int) floor($y);
        $fx = self::smooth($x - $ix);
        $fy = self::smooth($y - $iy);

        $v00 = $this->hash2($ix, $iy);
        $v10 = $this->hash2($ix + 1, $iy);
        $v01 = $this->hash2($ix, $iy + 1);
        $v11 = $this->hash2($ix + 1, $iy + 1);

        $top = $v00 + ($v10 - $v00) * $fx;
        $bot = $v01 + ($v11 - $v01) * $fx;
        return $top + ($bot - $top) * $fy;
    }

    /** 分形叠加,返回 [0,1] */
    public function fbm(float $x, float $y, int $octaves): float
    {
        $sum = 0.0;
        $amp = 0.5;
        $freq = 1.0;
        $norm = 0.0;
        for ($i = 0; $i < $octaves; $i++) {
            $sum += $this->noise($x * $freq, $y * $freq) * $amp;
            $norm += $amp;
            $amp *= 0.5;
            $freq *= 2.03;
        }
        return $sum / $norm;
    }
}
