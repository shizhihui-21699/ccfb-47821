<?php
/**
 * 确定性伪随机数(xorshift32),保证同一 seed 生成的地形完全可复现。
 */
final class Rng
{
    private int $s;

    public function __construct(int $seed)
    {
        $this->s = ($seed & 0x7fffffff) ?: 1;
    }

    /** [0, 2^31-1] 内整数 */
    public function next(): int
    {
        $x = $this->s;
        $x ^= ($x << 13) & 0xffffffff;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xffffffff;
        $this->s = $x & 0x7fffffff;
        return $this->s;
    }

    public function float(float $min = 0.0, float $max = 1.0): float
    {
        return $min + ($this->next() / 0x7fffffff) * ($max - $min);
    }

    public function int(int $min, int $max): int
    {
        if ($max <= $min) return $min;
        return $min + ($this->next() % ($max - $min + 1));
    }
}
