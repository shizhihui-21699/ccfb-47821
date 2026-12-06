<?php
/**
 * JSON 文件持久化,flock 保证并发写安全。
 * 状态结构:
 * {
 *   terrain: {...},
 *   controls: [{id, name, kind: start|control|finish, x, y, cell:[cx,cy]}],
 *   result:   {generatedAt, categories: {...}, warnings: [...]},
 *   updatedAt
 * }
 */
final class Store
{
    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? Config::stateFile();
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    public function load(): array
    {
        if (!is_file($this->file)) {
            return ['terrain' => null, 'controls' => [], 'result' => null, 'updatedAt' => null];
        }
        $raw = file_get_contents($this->file);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('状态文件损坏,无法解析 JSON');
        }
        return array_merge(
            ['terrain' => null, 'controls' => [], 'result' => null, 'updatedAt' => null],
            $data
        );
    }

    public function save(array $data): void
    {
        $data['updatedAt'] = date('c');
        $tmp = $this->file . '.tmp';
        $fp = fopen($tmp, 'w');
        if (!$fp) {
            throw new RuntimeException('无法写入状态文件: ' . $tmp);
        }
        try {
            flock($fp, LOCK_EX);
            fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            fflush($fp);
            rename($tmp, $this->file);
            flock($fp, LOCK_UN);
        } finally {
            fclose($fp);
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** 在锁内执行"读-改-写" */
    public function mutate(callable $fn): array
    {
        $fp = fopen($this->file . '.lock', 'c');
        if (!$fp) {
            throw new RuntimeException('无法获取状态锁');
        }
        try {
            flock($fp, LOCK_EX);
            $state = $this->load();
            $state = $fn($state);
            $this->save($state);
            return $state;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
